<?php

use App\Models\Company;
use App\Models\CompanyAsset;
use App\Models\DeletedRecord;
use App\Models\RawMaterial;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function binUser(string $slug = 'admin'): User
{
    $company = Company::firstOrCreate(
        ['slug' => 'unicrop'],
        ['name' => 'Unicrop Biochem', 'is_active' => true],
    );
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);
    $user->companies()->syncWithoutDetaching([$company->id => ['is_default' => true]]);

    return $user;
}

function binMaterial(string $name = 'Folic Acid'): RawMaterial
{
    $material = RawMaterial::create([
        'name'            => $name,
        'category'        => 'Raw Material',
        'unit'            => 'kg',
        'stock_qty'       => 50,
        'approval_status' => 'approved',
        'is_active'       => true,
    ]);

    $material->forceFill([
        'company_id' => Company::where('slug', 'unicrop')->value('id'),
    ])->save();

    return $material;
}

it('remembers what was deleted, by whom', function () {
    $admin = binUser();
    $this->actingAs($admin);

    $material = binMaterial();

    $this->delete("/inventory/materials/{$material->id}")->assertSessionHasNoErrors();

    $record = DeletedRecord::firstOrFail();

    expect($record->label)->toBe('Folic Acid');
    expect($record->kind())->toBe('Material');
    expect($record->record_id)->toBe($material->id);
    expect($record->deleted_by)->toBe($admin->id);
    // The whole row is kept, so the detail can be read back.
    expect($record->data['unit'])->toBe('kg');
});

it('lists what was deleted on the bin page', function () {
    $this->actingAs(binUser());
    $material = binMaterial('Atonic');
    $this->delete("/inventory/materials/{$material->id}");

    $this->get('/bin')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('erp/bin/index')
            ->has('records', 1)
            ->where('records.0.label', 'Atonic')
            ->where('records.0.kind', 'Material'));
});

it('carries a line of detail under the name', function () {
    $this->actingAs(binUser());
    $material = binMaterial();
    $this->delete("/inventory/materials/{$material->id}");

    expect(DeletedRecord::firstOrFail()->summary)->toContain('Raw Material');
});

it('puts a standalone record back where it was', function () {
    $this->actingAs(binUser());

    $this->post('/assets', [
        'name' => 'Dell Latitude', 'category' => 'Laptop', 'quantity' => 1,
        'unit' => 'pcs', 'status' => 'in_use',
    ])->assertSessionHasNoErrors();

    $asset = CompanyAsset::withoutGlobalScopes()->firstOrFail();
    $this->delete("/assets/{$asset->id}")->assertSessionHasNoErrors();

    expect(CompanyAsset::withoutGlobalScopes()->count())->toBe(0);

    $record = DeletedRecord::where('model', CompanyAsset::class)->firstOrFail();
    expect($record->isRestorable())->toBeTrue();

    $this->post("/bin/{$record->id}/restore")->assertSessionHasNoErrors();

    $back = CompanyAsset::withoutGlobalScopes()->firstOrFail();

    // Back under its own id, so anything pointing at it still lines up.
    expect($back->id)->toBe($asset->id);
    expect($back->name)->toBe('Dell Latitude');
    expect($record->fresh()->restored_at)->not->toBeNull();
});

it('does not offer to put back something whose contents went with it', function () {
    $this->actingAs(binUser());
    $material = binMaterial();
    $this->delete("/inventory/materials/{$material->id}");

    $record = DeletedRecord::firstOrFail();

    expect($record->isRestorable())->toBeFalse();
    $this->post("/bin/{$record->id}/restore")->assertSessionHas('error');
});

it('refuses to put the same thing back twice', function () {
    $this->actingAs(binUser());
    $this->post('/assets', [
        'name' => 'Dell Latitude', 'category' => 'Laptop', 'quantity' => 1,
        'unit' => 'pcs', 'status' => 'in_use',
    ]);
    $asset = CompanyAsset::withoutGlobalScopes()->firstOrFail();
    $this->delete("/assets/{$asset->id}");

    $record = DeletedRecord::where('model', CompanyAsset::class)->firstOrFail();

    $this->post("/bin/{$record->id}/restore")->assertSessionHasNoErrors();
    $this->post("/bin/{$record->id}/restore")->assertSessionHas('error');

    expect(CompanyAsset::withoutGlobalScopes()->count())->toBe(1);
});

it('lets an admin clear an entry for good', function () {
    $this->actingAs(binUser());
    $material = binMaterial();
    $this->delete("/inventory/materials/{$material->id}");

    $record = DeletedRecord::firstOrFail();
    $this->delete("/bin/{$record->id}")->assertSessionHasNoErrors();

    expect(DeletedRecord::count())->toBe(0);
});

it('keeps restoring and clearing to admins', function () {
    $this->actingAs(binUser());
    $material = binMaterial();
    $this->delete("/inventory/materials/{$material->id}");
    $record = DeletedRecord::firstOrFail();

    $this->actingAs(binUser('sales'));
    $this->post("/bin/{$record->id}/restore")->assertForbidden();
    $this->delete("/bin/{$record->id}")->assertForbidden();

    expect(DeletedRecord::count())->toBe(1);
});

it('keeps the bin away from roles that were not given it', function (string $role) {
    $this->actingAs(binUser($role))
        ->get('/bin')
        ->assertForbidden();
})->with(['factory', 'design']);

it('explains itself instead of crashing when its table is missing', function () {
    $this->actingAs(binUser());

    // As it is on a server where the migration has not run yet.
    Schema::drop('deleted_records');

    $this->get('/bin')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('erp/bin/index')
            ->where('notReady', true)
            ->has('records', 0));
});
