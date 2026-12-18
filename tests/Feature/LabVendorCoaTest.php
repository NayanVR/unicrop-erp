<?php

use App\Models\LabTest;
use App\Services\LabTesting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * A supplier's certificate is a claim about goods they are selling us. Our own
 * bench is a finding. Keeping them apart, and setting them side by side, is
 * the whole point of this part of the module.
 *
 * Fixtures come from LabBatchTest — same company, same spec of assay 68–72
 * (critical) and pH 5–7.
 */

/** Record a certificate through the endpoint, keyed by parameter name. */
function postCoa(array $readings, array $extra = [], $user = null, $batch = null): array
{
    $user ??= batchUser('admin');
    $material = $batch ? null : labMaterialFor();

    if (! $batch) {
        specFor($material);
        $batch = batchOf($material);
    }

    $payload = ['readings' => []];

    foreach ($readings as $name => $value) {
        $payload['readings'][$name] = ['value_number' => $value];
    }

    test()->actingAs($user)->post("/lab/batches/{$batch->id}/vendor-coa", array_merge($payload, $extra));

    return ['user' => $user, 'batch' => $batch->fresh(), 'material' => $material];
}

test("a supplier's certificate is kept as theirs, not as our finding", function () {
    $out = postCoa(['Assay' => 70, 'pH' => 6], ['lab_name' => 'Shah Chemicals QC']);

    $coa = LabTest::withoutGlobalScopes()->latest('id')->first();

    expect($coa->origin)->toBe(LabTest::VENDOR_COA);
    expect($coa->isVendorClaim())->toBeTrue();
    expect($coa->lab_name)->toBe('Shah Chemicals QC');
    expect($coa->lab_sample_id)->toBeNull();
    expect($coa->verdict)->toBe(LabTest::PASS);
});

test("a certificate is judged against our specification", function () {
    // The supplier's own limits do not come into it.
    postCoa(['Assay' => 60, 'pH' => 6]);

    $coa = LabTest::withoutGlobalScopes()->latest('id')->first();

    expect($coa->verdict)->toBe(LabTest::FAIL);
});

test("a certificate never moves the material's assay", function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['potency' => 65]);
    specFor($material, potencyFromAssay: true);
    $batch = batchOf($material);

    postCoa(['Assay' => 71, 'pH' => 6], [], $user, $batch);

    // Their claim does not get to change our dosing.
    expect((float) $material->fresh()->potency)->toBe(65.0);
});

test("a batch with only a certificate still counts as untested", function () {
    $out = postCoa(['Assay' => 70, 'pH' => 6]);

    $batch = $out['batch'];
    $batch->loadMissing('tests');

    expect($batch->tests)->toHaveCount(1);
    expect($batch->tests->where('origin', LabTest::IN_HOUSE))->toHaveCount(0);
});

test('the comparison sets what they claimed beside what we found', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    postCoa(['Assay' => 71, 'pH' => 6], ['lab_name' => 'Their QC'], $user, $batch);
    recordReadings(openTest($batch), ['Assay' => 64.5, 'pH' => 6]);

    $rows = app(LabTesting::class)->comparison($batch->fresh());
    $assay = collect($rows)->firstWhere('parameter', 'Assay');

    expect($assay['claimed']['value'])->toBe(71.0);
    expect($assay['claimed']['verdict'])->toBe(LabTest::PASS);
    expect($assay['ours']['value'])->toBe(64.5);
    expect($assay['ours']['verdict'])->toBe(LabTest::FAIL);

    // 64.5 − 71
    expect($assay['gap'])->toBe(-6.5);

    // They said it was fine and it is not. This is the row worth seeing.
    expect($assay['overstated'])->toBeTrue();
});

test('a claim that matches what we found is not flagged', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    postCoa(['Assay' => 70, 'pH' => 6], [], $user, $batch);
    recordReadings(openTest($batch), ['Assay' => 70.2, 'pH' => 6]);

    $assay = collect(app(LabTesting::class)->comparison($batch->fresh()))->firstWhere('parameter', 'Assay');

    expect($assay['overstated'])->toBeFalse();
    expect($assay['gap'])->toBe(0.2);
});

test('the comparison holds the gap open when only one side exists', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    postCoa(['Assay' => 70, 'pH' => 6], [], $user, $batch);

    $assay = collect(app(LabTesting::class)->comparison($batch->fresh()))->firstWhere('parameter', 'Assay');

    expect($assay['claimed']['value'])->toBe(70.0);
    expect($assay['ours'])->toBeNull();
    expect($assay['gap'])->toBeNull();
    expect($assay['overstated'])->toBeFalse();
});

test('an unfinished test is left out of the comparison', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    postCoa(['Assay' => 70, 'pH' => 6], [], $user, $batch);
    recordReadings(openTest($batch), ['Assay' => 64], complete: false);

    $assay = collect(app(LabTesting::class)->comparison($batch->fresh()))->firstWhere('parameter', 'Assay');

    expect($assay['ours'])->toBeNull();
});

test('a sample sent out is recorded as waiting on the other lab', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $this->actingAs($user)
        ->post("/lab/batches/{$batch->id}/third-party", [
            'lab_name'     => 'Gujarat Test House',
            'reference_no' => 'GTH/2612/441',
            'cost'         => 2500,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $sent = LabTest::withoutGlobalScopes()->latest('id')->first();

    expect($sent->origin)->toBe(LabTest::THIRD_PARTY);
    expect($sent->lab_name)->toBe('Gujarat Test House');
    expect((float) $sent->cost)->toBe(2500.0);
    expect($sent->status)->toBe('in_progress');
    expect($sent->sent_on)->not->toBeNull();
    expect($sent->results)->toHaveCount(2);
});

test('an outside lab needs naming', function () {
    $user = batchUser('admin');
    $batch = batchOf(labMaterialFor());

    $this->actingAs($user)
        ->post("/lab/batches/{$batch->id}/third-party", ['reference_no' => 'X'])
        ->assertSessionHasErrors('lab_name');
});

test("an outside lab's finding does move the assay only when it is ours", function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['potency' => 65]);
    specFor($material, potencyFromAssay: true);
    $batch = batchOf($material);

    $this->actingAs($user)->post("/lab/batches/{$batch->id}/third-party", ['lab_name' => 'Gujarat Test House']);

    $sent = LabTest::withoutGlobalScopes()->latest('id')->first();
    $sent->forceFill(['company_id' => labCompany()->id])->save();

    $readings = [];
    foreach ($sent->load('results')->results as $r) {
        $readings[$r->id] = ['value_number' => $r->parameter_name === 'Assay' ? 71 : 6];
    }

    app(LabTesting::class)->record($sent, $readings, $user->id, true);

    expect($sent->fresh()->verdict)->toBe(LabTest::PASS);

    // Passed, but not on our bench, so the dosing is left alone.
    expect((float) $material->fresh()->potency)->toBe(65.0);
});

test('the certificate itself can be attached and read back', function () {
    Storage::fake('local');

    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $this->actingAs($user)->post("/lab/batches/{$batch->id}/vendor-coa", [
        'readings' => ['Assay' => ['value_number' => 70]],
        'lab_name' => 'Shah Chemicals QC',
        'report'   => UploadedFile::fake()->create('coa.pdf', 40, 'application/pdf'),
    ])->assertRedirect();

    $coa = LabTest::withoutGlobalScopes()->latest('id')->first();

    expect($coa->report_file)->not->toBeNull();
    expect($coa->report_name)->toBe('coa.pdf');
    Storage::disk('local')->assertExists($coa->report_file);

    $this->actingAs($user)->get("/lab/tests/{$coa->id}/report")->assertOk();
});

test('replacing a report does not leave the old one on the disk', function () {
    Storage::fake('local');

    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $this->actingAs($user)->post("/lab/batches/{$batch->id}/vendor-coa", [
        'readings' => [],
        'report'   => UploadedFile::fake()->create('first.pdf', 10, 'application/pdf'),
    ]);

    $coa = LabTest::withoutGlobalScopes()->latest('id')->first();
    $first = $coa->report_file;

    $this->actingAs($user)->post("/lab/tests/{$coa->id}/report", [
        'report' => UploadedFile::fake()->create('second.pdf', 10, 'application/pdf'),
    ])->assertRedirect();

    Storage::disk('local')->assertMissing($first);
    expect($coa->fresh()->report_name)->toBe('second.pdf');
});

test('only a lab file type is accepted', function () {
    $user = batchUser('admin');
    $batch = batchOf(labMaterialFor());

    $this->actingAs($user)
        ->post("/lab/batches/{$batch->id}/vendor-coa", [
            'readings' => [],
            'report'   => UploadedFile::fake()->create('virus.exe', 10),
        ])
        ->assertSessionHasErrors('report');
});

test('sales cannot record a certificate or read one', function () {
    $admin = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    postCoa(['Assay' => 70], [], $admin, $batch);
    $coa = LabTest::withoutGlobalScopes()->latest('id')->first();

    $sales = batchUser('sales');

    $this->actingAs($sales)
        ->post("/lab/batches/{$batch->id}/vendor-coa", ['readings' => []])
        ->assertForbidden();

    $this->actingAs($sales)->get("/lab/tests/{$coa->id}/report")->assertForbidden();
});
