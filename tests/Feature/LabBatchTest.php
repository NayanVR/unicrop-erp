<?php

use App\Models\Bom;
use App\Models\Company;
use App\Models\FillingRecipe;
use App\Models\FillingRun;
use App\Models\LabBatch;
use App\Models\LabParameter;
use App\Models\LabSpec;
use App\Models\LabTest;
use App\Models\ProductionRun;
use App\Models\RawMaterial;
use App\Models\Role;
use App\Models\User;
use App\Services\LabTesting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function labCompany(): Company
{
    return Company::firstOrCreate(
        ['slug' => 'unicrop'],
        ['name' => 'Unicrop Biochem', 'is_active' => true],
    );
}

function batchUser(string $slug = 'admin'): User
{
    $company = labCompany();
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->sync([$role->id]);
    $user->companies()->syncWithoutDetaching([$company->id => ['is_default' => true]]);

    return $user;
}

function labMaterialFor(string $name = 'Folic Acid'): RawMaterial
{
    $material = RawMaterial::create(['name' => $name, 'unit' => 'kg']);
    $material->forceFill(['company_id' => labCompany()->id])->save();

    return $material;
}

/** A standing specification: assay 68–72 (critical), pH 5–7. */
function specFor(RawMaterial $material, bool $potencyFromAssay = false): LabSpec
{
    $company = labCompany()->id;

    $assay = LabParameter::create(['name' => 'Assay', 'unit' => '%', 'updates_potency' => $potencyFromAssay]);
    $assay->forceFill(['company_id' => $company])->save();

    $ph = LabParameter::create(['name' => 'pH']);
    $ph->forceFill(['company_id' => $company])->save();

    $spec = LabSpec::create([
        'subject_type' => RawMaterial::class,
        'subject_id'   => $material->id,
        'subject_name' => $material->name,
        'version'      => 1,
        'is_active'    => true,
    ]);
    $spec->forceFill(['company_id' => $company])->save();

    $spec->limits()->create([
        'lab_parameter_id' => $assay->id, 'parameter_name' => 'Assay', 'unit' => '%',
        'min_value' => 68, 'max_value' => 72, 'is_critical' => true, 'sort_order' => 0,
    ]);
    $spec->limits()->create([
        'lab_parameter_id' => $ph->id, 'parameter_name' => 'pH',
        'min_value' => 5, 'max_value' => 7, 'is_critical' => false, 'sort_order' => 1,
    ]);

    return $spec->load('limits');
}

function batchOf(RawMaterial $material, string $number = 'B-001'): LabBatch
{
    $batch = LabBatch::create([
        'batch_number' => $number,
        'subject_type' => RawMaterial::class,
        'subject_id'   => $material->id,
        'subject_name' => $material->name,
        'status'       => LabBatch::QUARANTINE,
    ]);
    $batch->forceFill(['company_id' => labCompany()->id])->save();

    return $batch;
}

/**
 * Open a test the way a request would, company and all: created outside one,
 * the company scope would hide it from its own batch.
 */
function openTest(LabBatch $batch): LabTest
{
    $test = app(LabTesting::class)->open($batch, null);
    $test->forceFill(['company_id' => labCompany()->id])->save();

    return $test->load('results');
}

/** @param array<string, float|string> $readings keyed by parameter name */
function recordReadings(LabTest $test, array $readings, bool $complete = true): LabTest
{
    $payload = [];

    foreach ($test->results as $result) {
        if (array_key_exists($result->parameter_name, $readings)) {
            $payload[$result->id] = ['value_number' => $readings[$result->parameter_name]];
        }
    }

    return app(LabTesting::class)->record($test, $payload, null, $complete);
}

test('a batch starts in quarantine and is not usable', function () {
    batchUser();
    $batch = batchOf(labMaterialFor());

    expect($batch->status)->toBe(LabBatch::QUARANTINE);
    expect($batch->isUsable())->toBeFalse();
});

test('opening a test lays out a line per parameter with the limits copied on', function () {
    batchUser();
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $test = openTest($batch);

    expect($test->results)->toHaveCount(2);

    $assay = $test->results->firstWhere('parameter_name', 'Assay');

    expect((float) $assay->min_value)->toBe(68.0);
    expect((float) $assay->max_value)->toBe(72.0);
    expect($assay->is_critical)->toBeTrue();
    expect($assay->verdict)->toBe(LabTest::NOT_JUDGED);
});

test('revising the specification afterwards does not change what a test was judged against', function () {
    batchUser();
    $material = labMaterialFor();
    $spec = specFor($material);
    $batch = batchOf($material);

    $test = openTest($batch);

    // The spec is tightened after the test was opened.
    $spec->limits()->where('parameter_name', 'Assay')->update(['min_value' => 90]);

    $assay = $test->results->firstWhere('parameter_name', 'Assay');

    expect((float) $assay->fresh()->min_value)->toBe(68.0);
});

test('readings inside the limits pass the test', function () {
    batchUser();
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $test = recordReadings(openTest($batch), ['Assay' => 70, 'pH' => 6]);

    expect($test->verdict)->toBe(LabTest::PASS);
    expect($test->status)->toBe('completed');
    expect($test->completed_at)->not->toBeNull();
});

test('one reading outside its limits fails the whole test', function () {
    batchUser();
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    // pH is not critical, but a specification that may be missed is not one.
    $test = recordReadings(openTest($batch), ['Assay' => 70, 'pH' => 9]);

    expect($test->verdict)->toBe(LabTest::FAIL);
    expect(app(LabTesting::class)->hasCriticalFailure($test))->toBeFalse();
});

test('a critical parameter out of limits is marked as such', function () {
    batchUser();
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $test = recordReadings(openTest($batch), ['Assay' => 64, 'pH' => 6]);

    expect($test->verdict)->toBe(LabTest::FAIL);
    expect(app(LabTesting::class)->hasCriticalFailure($test))->toBeTrue();
});

test('a test with nothing filled in does not pass', function () {
    batchUser();
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $test = recordReadings(openTest($batch), []);

    expect($test->verdict)->toBe(LabTest::NOT_JUDGED);
});

test('a draft keeps the test open', function () {
    batchUser();
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $test = recordReadings(openTest($batch), ['Assay' => 70], complete: false);

    expect($test->status)->toBe('in_progress');
    expect($test->verdict)->toBeNull();
    expect($test->completed_at)->toBeNull();
});

test('a passing assay puts the measured strength back on the material', function () {
    batchUser();
    $material = labMaterialFor();
    specFor($material, potencyFromAssay: true);
    $batch = batchOf($material);

    recordReadings(openTest($batch), ['Assay' => 70.5, 'pH' => 6]);

    // The recipes dose from this, so it must follow what the lab found.
    expect((float) $material->fresh()->potency)->toBe(70.5);
});

test('a failed test leaves the material strength alone', function () {
    batchUser();
    $material = labMaterialFor();
    $material->update(['potency' => 65]);
    specFor($material, potencyFromAssay: true);
    $batch = batchOf($material);

    recordReadings(openTest($batch), ['Assay' => 40, 'pH' => 6]);

    expect((float) $material->fresh()->potency)->toBe(65.0);
});

test('a parameter not marked for potency never moves it', function () {
    batchUser();
    $material = labMaterialFor();
    $material->update(['potency' => 65]);
    specFor($material, potencyFromAssay: false);
    $batch = batchOf($material);

    recordReadings(openTest($batch), ['Assay' => 70, 'pH' => 6]);

    expect((float) $material->fresh()->potency)->toBe(65.0);
});

test('a production run raises its own batch', function () {
    batchUser();
    $material = labMaterialFor('Humic Acid');

    $bom = Bom::create([
        'name' => 'Humic 12%',
        'batch_size' => 100,
        'batch_unit' => 'kg',
        'output_raw_material_id' => $material->id,
    ]);
    $bom->forceFill(['company_id' => labCompany()->id])->save();

    $run = ProductionRun::create([
        'batch_number' => 'PR-2412-001',
        'bom_id'       => $bom->id,
        'bom_name'     => $bom->name,
        'batch_count'  => 3,
        'batch_size'   => 100,
        'batch_unit'   => 'kg',
        'total_cost'   => 0,
        'items'        => [],
    ]);

    $batch = LabBatch::withoutGlobalScopes()->where('source_id', $run->id)->first();

    expect($batch)->not->toBeNull();
    expect($batch->batch_number)->toBe('PR-2412-001');
    expect($batch->status)->toBe(LabBatch::QUARANTINE);
    expect((float) $batch->quantity)->toBe(300.0);
    expect($batch->subject_id)->toBe($material->id);
});

test('a filling run raises a batch with a number of its own', function () {
    batchUser();
    $material = labMaterialFor('Bio Stimulant');

    $recipe = FillingRecipe::create([
        'name' => 'Bio Stimulant 250ml',
        'output_raw_material_id' => $material->id,
    ]);

    $run = FillingRun::create([
        'filling_recipe_id' => $recipe->id,
        'our_brand'   => 'Bio Stimulant',
        'packing_size' => '250ml',
        'quantity'    => 480,
        'items'       => [],
    ]);

    $batch = LabBatch::withoutGlobalScopes()->where('source_id', $run->id)
        ->where('source_type', FillingRun::class)->first();

    expect($batch)->not->toBeNull();
    expect($batch->batch_number)->toBe('FR-'.str_pad((string) $run->id, 5, '0', STR_PAD_LEFT));
    expect((float) $batch->quantity)->toBe(480.0);
});

test('a batch is raised once, not again on every save', function () {
    batchUser();

    $bom = Bom::create(['name' => 'Something', 'batch_size' => 10, 'batch_unit' => 'kg']);
    $bom->forceFill(['company_id' => labCompany()->id])->save();

    $run = ProductionRun::create([
        'batch_number' => 'PR-2412-002', 'bom_id' => $bom->id, 'bom_name' => $bom->name,
        'batch_count' => 1, 'batch_size' => 10, 'batch_unit' => 'kg', 'total_cost' => 0, 'items' => [],
    ]);

    $run->update(['notes' => 'changed my mind']);
    $run->touch();

    expect(LabBatch::withoutGlobalScopes()->where('source_id', $run->id)->count())->toBe(1);
});

test('only somebody who may release can decide a batch', function () {
    $lab = batchUser('lab');
    $material = labMaterialFor();
    $batch = batchOf($material);

    // The lab runs the tests; releasing is a separate authority.
    $this->actingAs($lab)
        ->post("/lab/batches/{$batch->id}/decide", ['status' => LabBatch::RELEASED, 'note' => 'Looks fine'])
        ->assertForbidden();

    expect($batch->fresh()->status)->toBe(LabBatch::QUARANTINE);
});

test('a release records who, when and why', function () {
    $admin = batchUser('admin');
    $batch = batchOf(labMaterialFor());

    $this->actingAs($admin)
        ->post("/lab/batches/{$batch->id}/decide", [
            'status' => LabBatch::RELEASED,
            'note'   => 'Assay within limits, approved by QA.',
        ])
        ->assertRedirect();

    $batch->refresh();

    expect($batch->status)->toBe(LabBatch::RELEASED);
    expect($batch->isUsable())->toBeTrue();
    expect($batch->decided_by)->toBe($admin->id);
    expect($batch->decided_at)->not->toBeNull();
    expect($batch->decision_note)->toContain('approved by QA');
});

test('a decision without a reason is refused', function () {
    $admin = batchUser('admin');
    $batch = batchOf(labMaterialFor());

    $this->actingAs($admin)
        ->post("/lab/batches/{$batch->id}/decide", ['status' => LabBatch::REJECTED, 'note' => ''])
        ->assertSessionHasErrors('note');

    expect($batch->fresh()->status)->toBe(LabBatch::QUARANTINE);
});

test('releasing over a failed test is allowed, and says so', function () {
    $admin = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    recordReadings(openTest($batch), ['Assay' => 60, 'pH' => 6]);

    // The office asked for warnings, not blocks. The warning has to be real.
    $response = $this->actingAs($admin)->post("/lab/batches/{$batch->id}/decide", [
        'status' => LabBatch::RELEASED,
        'note'   => 'Supplier confirmed a lab error; retest ordered.',
    ]);

    $response->assertRedirect();

    expect($batch->fresh()->status)->toBe(LabBatch::RELEASED);
    expect(session('success'))->toContain('failed');
    expect(session('success'))->toContain('critical');
});

test('an expiry before the date of manufacture is refused', function () {
    $admin = batchUser('admin');

    $this->actingAs($admin)
        ->post('/lab/batches', [
            'batch_number'    => 'B-002',
            'subject_name'    => 'Something',
            'manufactured_on' => '2026-06-01',
            'expires_on'      => '2026-01-01',
        ])
        ->assertSessionHasErrors('expires_on');
});

test('drawing a sample numbers it from the batch', function () {
    $admin = batchUser('admin');
    $batch = batchOf(labMaterialFor());

    $this->actingAs($admin)->post("/lab/batches/{$batch->id}/samples", ['purpose' => 'routine']);
    $this->actingAs($admin)->post("/lab/batches/{$batch->id}/samples", ['purpose' => 'retest']);

    expect($batch->samples()->pluck('sample_code')->all())->toBe(['B-001 / 1', 'B-001 / 2']);
});

test('opening a test on something with no specification says so', function () {
    $admin = batchUser('admin');
    $batch = batchOf(labMaterialFor());

    $this->actingAs($admin)
        ->post("/lab/batches/{$batch->id}/tests")
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(LabTest::withoutGlobalScopes()->count())->toBe(1);
});

test('sales cannot reach the batches at all', function () {
    $sales = batchUser('sales');

    $this->actingAs($sales)->get('/lab/batches')->assertForbidden();
});

test('factory can see the batches but not change them', function () {
    $factory = batchUser('factory');
    $batch = batchOf(labMaterialFor());

    $this->actingAs($factory)->get('/lab/batches')->assertOk();
    $this->actingAs($factory)->post("/lab/batches/{$batch->id}/samples", ['purpose' => 'routine'])->assertForbidden();
});

test('the endpoint records readings and judges them', function () {
    $admin = batchUser('admin');
    $material = labMaterialFor();
    specFor($material, potencyFromAssay: true);
    $batch = batchOf($material);

    $this->actingAs($admin)->post("/lab/batches/{$batch->id}/tests")->assertRedirect();

    $test = LabTest::withoutGlobalScopes()->with('results')->latest('id')->first();

    $readings = [];
    foreach ($test->results as $result) {
        $readings[$result->id] = ['value_number' => $result->parameter_name === 'Assay' ? 70.5 : 6];
    }

    $this->actingAs($admin)
        ->patch("/lab/tests/{$test->id}", ['readings' => $readings, 'complete' => true])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($test->fresh()->verdict)->toBe(LabTest::PASS);
    expect((float) $material->fresh()->potency)->toBe(70.5);
});

test('the endpoint reports a failure as an error, naming the parameter', function () {
    $admin = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $this->actingAs($admin)->post("/lab/batches/{$batch->id}/tests");

    $test = LabTest::withoutGlobalScopes()->with('results')->latest('id')->first();

    $readings = [];
    foreach ($test->results as $result) {
        $readings[$result->id] = ['value_number' => $result->parameter_name === 'Assay' ? 60 : 6];
    }

    $this->actingAs($admin)
        ->patch("/lab/tests/{$test->id}", ['readings' => $readings, 'complete' => true])
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(session('error'))->toContain('Assay');
    expect(session('error'))->toContain('critical');
});

test('a draft through the endpoint leaves the test open', function () {
    $admin = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $this->actingAs($admin)->post("/lab/batches/{$batch->id}/tests");
    $test = LabTest::withoutGlobalScopes()->with('results')->latest('id')->first();

    $this->actingAs($admin)
        ->patch("/lab/tests/{$test->id}", [
            'readings' => [$test->results->first()->id => ['value_number' => 70]],
            'complete' => false,
        ])
        ->assertRedirect();

    expect($test->fresh()->status)->toBe('in_progress');
    expect($test->fresh()->verdict)->toBeNull();
});
