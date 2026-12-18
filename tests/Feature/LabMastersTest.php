<?php

use App\Models\Company;
use App\Models\LabParameter;
use App\Models\LabSpec;
use App\Models\RawMaterial;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function labUser(string $slug = 'lab'): User
{
    $company = Company::firstOrCreate(
        ['slug' => 'unicrop'],
        ['name' => 'Unicrop Biochem', 'is_active' => true],
    );
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->sync([$role->id]);
    $user->companies()->syncWithoutDetaching([$company->id => ['is_default' => true]]);

    return $user;
}

function labMaterial(string $name = 'Folic Acid'): RawMaterial
{
    $material = RawMaterial::create(['name' => $name, 'unit' => 'kg']);

    $material->forceFill(['company_id' => Company::where('slug', 'unicrop')->value('id')])->save();

    return $material;
}

test('the lab can add a parameter', function () {
    $this->actingAs(labUser())
        ->post('/lab/parameters', [
            'name'   => 'Assay',
            'unit'   => '%',
            'method' => 'HPLC',
        ])
        ->assertRedirect();

    $parameter = LabParameter::withoutGlobalScopes()->first();

    expect($parameter->name)->toBe('Assay');
    expect($parameter->unit)->toBe('%');
    expect($parameter->is_active)->toBeTrue();
});

test('two parameters cannot share a name', function () {
    $user = labUser();

    $this->actingAs($user)->post('/lab/parameters', ['name' => 'pH'])->assertRedirect();

    $this->actingAs($user)
        ->post('/lab/parameters', ['name' => 'pH'])
        ->assertSessionHasErrors('name');

    expect(LabParameter::withoutGlobalScopes()->count())->toBe(1);
});

test('sales cannot open the lab at all', function () {
    $sales = labUser('sales');

    $this->actingAs($sales)->get('/lab/parameters')->assertForbidden();
    $this->actingAs($sales)->get('/lab/specs')->assertForbidden();
    $this->actingAs($sales)->post('/lab/parameters', ['name' => 'pH'])->assertForbidden();
});

test('factory can read the specifications but not write them', function () {
    $factory = labUser('factory');

    $this->actingAs($factory)->get('/lab/specs')->assertOk();
    $this->actingAs($factory)->post('/lab/parameters', ['name' => 'pH'])->assertForbidden();
});

test('a specification is saved with its limits', function () {
    $user = labUser();
    $material = labMaterial();

    $this->actingAs($user)->post('/lab/parameters', ['name' => 'Assay', 'unit' => '%']);
    $parameter = LabParameter::withoutGlobalScopes()->first();

    $this->actingAs($user)
        ->post('/lab/specs', [
            'subject_type' => 'material',
            'subject_id'   => $material->id,
            'limits'       => [
                ['lab_parameter_id' => $parameter->id, 'min_value' => 68, 'max_value' => 72, 'is_critical' => true],
            ],
        ])
        ->assertRedirect();

    $spec = LabSpec::withoutGlobalScopes()->with('limits')->first();

    expect($spec->subject_name)->toBe('Folic Acid');
    expect($spec->version)->toBe(1);
    expect($spec->is_active)->toBeTrue();
    expect($spec->limits)->toHaveCount(1);

    $limit = $spec->limits->first();

    // The parameter's name and unit are written onto the limit, so the line
    // still reads if the parameter is later removed.
    expect($limit->parameter_name)->toBe('Assay');
    expect($limit->unit)->toBe('%');
    expect((float) $limit->min_value)->toBe(68.0);
    expect($limit->is_critical)->toBeTrue();
});

test('revising saves a new version and retires the old one', function () {
    $user = labUser();
    $material = labMaterial();

    $payload = fn (float $min) => [
        'subject_type' => 'material',
        'subject_id'   => $material->id,
        'limits'       => [['parameter_name' => 'Assay', 'min_value' => $min, 'max_value' => 99]],
    ];

    $this->actingAs($user)->post('/lab/specs', $payload(68))->assertRedirect();
    $this->actingAs($user)->post('/lab/specs', $payload(70))->assertRedirect();

    $specs = LabSpec::withoutGlobalScopes()->orderBy('version')->get();

    expect($specs)->toHaveCount(2);
    expect($specs[0]->version)->toBe(1);
    expect($specs[0]->is_active)->toBeFalse();
    expect($specs[1]->version)->toBe(2);
    expect($specs[1]->is_active)->toBeTrue();
});

test('the earlier version keeps the limits it was written with', function () {
    $user = labUser();
    $material = labMaterial();

    $payload = fn (float $min) => [
        'subject_type' => 'material',
        'subject_id'   => $material->id,
        'limits'       => [['parameter_name' => 'Assay', 'min_value' => $min, 'max_value' => 99]],
    ];

    $this->actingAs($user)->post('/lab/specs', $payload(68));
    $this->actingAs($user)->post('/lab/specs', $payload(70));

    $first = LabSpec::withoutGlobalScopes()->with('limits')->where('version', 1)->first();

    // Revising must never restate what an older version said.
    expect((float) $first->limits->first()->min_value)->toBe(68.0);
});

test('an older version can be put back in charge', function () {
    $user = labUser();
    $material = labMaterial();

    $payload = fn (float $min) => [
        'subject_type' => 'material',
        'subject_id'   => $material->id,
        'limits'       => [['parameter_name' => 'Assay', 'min_value' => $min]],
    ];

    $this->actingAs($user)->post('/lab/specs', $payload(68));
    $this->actingAs($user)->post('/lab/specs', $payload(70));

    $first = LabSpec::withoutGlobalScopes()->where('version', 1)->first();

    $this->actingAs($user)->post("/lab/specs/{$first->id}/activate")->assertRedirect();

    expect($first->fresh()->is_active)->toBeTrue();
    expect(LabSpec::withoutGlobalScopes()->where('version', 2)->first()->is_active)->toBeFalse();
    expect(LabSpec::withoutGlobalScopes()->where('is_active', true)->count())->toBe(1);
});

test('a minimum above the maximum is refused', function () {
    $user = labUser();
    $material = labMaterial();

    $this->actingAs($user)
        ->post('/lab/specs', [
            'subject_type' => 'material',
            'subject_id'   => $material->id,
            'limits'       => [['parameter_name' => 'Assay', 'min_value' => 90, 'max_value' => 10]],
        ])
        ->assertSessionHasErrors('limits.0.min_value');

    expect(LabSpec::withoutGlobalScopes()->count())->toBe(0);
});

test('a specification needs at least one parameter', function () {
    $user = labUser();
    $material = labMaterial();

    $this->actingAs($user)
        ->post('/lab/specs', [
            'subject_type' => 'material',
            'subject_id'   => $material->id,
            'limits'       => [],
        ])
        ->assertSessionHasErrors('limits');
});

test('a deleted parameter leaves the specifications that used it readable', function () {
    $user = labUser();
    $material = labMaterial();

    $this->actingAs($user)->post('/lab/parameters', ['name' => 'Assay', 'unit' => '%']);
    $parameter = LabParameter::withoutGlobalScopes()->first();

    $this->actingAs($user)->post('/lab/specs', [
        'subject_type' => 'material',
        'subject_id'   => $material->id,
        'limits'       => [['lab_parameter_id' => $parameter->id, 'min_value' => 68]],
    ]);

    $this->actingAs($user)->delete("/lab/parameters/{$parameter->id}")->assertRedirect();

    $limit = LabSpec::withoutGlobalScopes()->with('limits')->first()->limits->first();

    expect($limit->lab_parameter_id)->toBeNull();
    expect($limit->parameter_name)->toBe('Assay');
});

test('a parameter can be marked as the one that sets the assay', function () {
    $user = labUser();

    $this->actingAs($user)
        ->post('/lab/parameters', ['name' => 'Assay', 'unit' => '%', 'updates_potency' => true])
        ->assertRedirect();

    expect(LabParameter::withoutGlobalScopes()->first()->updates_potency)->toBeTrue();
});

test('parameters are not marked for the assay unless asked', function () {
    $user = labUser();

    $this->actingAs($user)->post('/lab/parameters', ['name' => 'pH'])->assertRedirect();

    expect(LabParameter::withoutGlobalScopes()->first()->updates_potency)->toBeFalse();
});
