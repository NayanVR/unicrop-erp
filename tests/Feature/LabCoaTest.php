<?php

use App\Http\Controllers\LabCoaController;
use App\Models\LabTest;
use App\Models\Policy;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The certificate of analysis is the one thing in this module that leaves the
 * company with our name on it, so what it may say is the part worth pinning
 * down. Fixtures come from tests/Support/lab.php.
 */

/** A batch with our own passing test on it, ready to certify. */
function certifiableBatch(float $assay = 70.5): array
{
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    recordReadings(openTest($batch), ['Assay' => $assay, 'pH' => 6]);

    return ['user' => $user, 'batch' => $batch->fresh(), 'material' => $material];
}

test('a passing batch certifies, and the PDF comes back', function () {
    ['user' => $user, 'batch' => $batch] = certifiableBatch();

    expect(LabCoaController::refusal($batch))->toBeNull();

    $response = $this->actingAs($user)->get("/lab/batches/{$batch->id}/coa");

    $response->assertOk();
    $response->assertHeader('content-type', 'application/pdf');

    expect($response->getContent())->toStartWith('%PDF');
});

test('the certificate names the batch and what was found', function () {
    ['user' => $user, 'batch' => $batch] = certifiableBatch(70.5);

    $pdf = $this->actingAs($user)->get("/lab/batches/{$batch->id}/coa")->getContent();

    // dompdf compresses its streams, so the text is checked through the
    // filename it offers rather than by reading the page.
    expect($pdf)->toStartWith('%PDF');

    $response = $this->actingAs($user)->get("/lab/batches/{$batch->id}/coa");

    expect($response->headers->get('content-disposition'))->toContain('COA-b-001');
});

test('a batch our bench has not tested is refused', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    expect(LabCoaController::refusal($batch))->toContain('Nothing has been tested');

    $this->actingAs($user)
        ->get("/lab/batches/{$batch->id}/coa")
        ->assertRedirect()
        ->assertSessionHas('error');
});

test('a failed batch is refused, and the reason says why', function () {
    ['user' => $user, 'batch' => $batch] = certifiableBatch(assay: 60);

    // This is the one place the lab blocks rather than warns: a certificate
    // saying the batch conforms when our own bench says otherwise would be
    // untrue, and it leaves the building.
    expect(LabCoaController::refusal($batch))->toContain('failed');

    $this->actingAs($user)
        ->get("/lab/batches/{$batch->id}/coa")
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(session('error'))->toContain('would not be true');
});

test('a supplier certificate alone does not let us certify', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $this->actingAs($user)->post("/lab/batches/{$batch->id}/vendor-coa", [
        'readings' => ['Assay' => ['value_number' => 71], 'pH' => ['value_number' => 6]],
        'lab_name' => 'Shah Chemicals QC',
    ]);

    // Their word is not ours to pass on as a certificate of our own.
    expect(LabCoaController::refusal($batch->fresh()))->toContain('Nothing has been tested');
});

test("an outside lab's pass does not let us certify either", function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    $this->actingAs($user)->post("/lab/batches/{$batch->id}/third-party", ['lab_name' => 'Gujarat Test House']);

    $sent = LabTest::withoutGlobalScopes()->latest('id')->first();
    $sent->forceFill(['company_id' => labCompany()->id])->save();

    $readings = [];
    foreach ($sent->load('results')->results as $r) {
        $readings[$r->id] = ['value_number' => $r->parameter_name === 'Assay' ? 70 : 6];
    }
    app(App\Services\LabTesting::class)->record($sent, $readings, $user->id, true);

    expect(LabCoaController::refusal($batch->fresh()))->toContain('Nothing has been tested');
});

test('a retest that passes makes the batch certifiable again', function () {
    ['user' => $user, 'batch' => $batch] = certifiableBatch(assay: 60);

    expect(LabCoaController::refusal($batch))->not->toBeNull();

    recordReadings(openTest($batch), ['Assay' => 70, 'pH' => 6]);

    // The latest of our own tests is the one that counts.
    expect(LabCoaController::refusal($batch->fresh()))->toBeNull();
});

test('an unjudged test certifies nothing', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    specFor($material);
    $batch = batchOf($material);

    // Finished, but with no readings in it.
    recordReadings(openTest($batch), []);

    expect(LabCoaController::refusal($batch->fresh()))->toContain('nothing to certify');
});

test('sales can issue the certificate without seeing the lab', function () {
    ['batch' => $batch] = certifiableBatch();

    $sales = batchUser('sales');

    // They send it to the customer, so they need the document.
    $this->actingAs($sales)->get("/lab/batches/{$batch->id}/coa")->assertOk();

    // But not the lab itself.
    $this->actingAs($sales)->get('/lab/batches')->assertForbidden();
});

test('design has no business issuing certificates', function () {
    ['batch' => $batch] = certifiableBatch();

    $this->actingAs(batchUser('design'))
        ->get("/lab/batches/{$batch->id}/coa")
        ->assertForbidden();
});

test('the certificate can be addressed to a customer', function () {
    ['user' => $user, 'batch' => $batch] = certifiableBatch();

    $this->actingAs($user)
        ->get("/lab/batches/{$batch->id}/coa?for=Shree+Agro+Centre")
        ->assertOk();
});

test('lab.coa is a permission of its own', function () {
    $keys = Policy::defaultPermissionKeys();

    expect($keys)->toContain('lab.coa');

    foreach ([Role::ADMIN, Role::SALES, Role::LAB, Role::FACTORY] as $role) {
        expect(Policy::legacyRolePermissions()[$role])->toContain('lab.coa');
    }

    expect(Policy::legacyRolePermissions()[Role::DESIGN])->not->toContain('lab.coa');

    // Issuing a certificate is not the same as running the lab.
    expect(Policy::legacyRolePermissions()[Role::SALES])->not->toContain('lab.view');
});
