<?php

/**
 * Fixtures the lab's tests share.
 *
 * Pest does not carry functions from one test file into another, and the
 * batch, specification and reading helpers are needed by every one of them —
 * so they live here and are required once from Pest.php.
 */

use App\Models\Company;
use App\Models\LabBatch;
use App\Models\LabParameter;
use App\Models\LabSpec;
use App\Models\LabTest;
use App\Models\RawMaterial;
use App\Models\Role;
use App\Models\User;
use App\Services\LabTesting;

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
