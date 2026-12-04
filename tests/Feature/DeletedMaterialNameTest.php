<?php

use App\Models\Bom;
use App\Models\BomItem;
use App\Models\Company;
use App\Models\InventoryTransaction;
use App\Models\RawMaterial;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function materialNameUser(): User
{
    $company = Company::firstOrCreate(
        ['slug' => 'unicrop'],
        ['name' => 'Unicrop Biochem', 'is_active' => true],
    );
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);
    $user->companies()->syncWithoutDetaching([$company->id => ['is_default' => true]]);

    return $user;
}

function namedMaterial(string $name): RawMaterial
{
    $material = RawMaterial::create([
        'name'            => $name,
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

it('writes the material name onto a BOM line as it is saved', function () {
    $this->actingAs(materialNameUser());
    $material = namedMaterial('Folic Acid');

    $bom  = Bom::create(['name' => 'Cherry Plus', 'batch_size' => 1, 'batch_unit' => 'L']);
    $item = $bom->items()->create(['raw_material_id' => $material->id, 'qty_per_batch' => 8, 'unit' => 'gm']);

    expect($item->fresh()->material_name)->toBe('Folic Acid');
});

it('keeps the BOM line and its name after the material is deleted', function () {
    $this->actingAs(materialNameUser());
    $material = namedMaterial('Folic Acid');

    $bom  = Bom::create(['name' => 'Cherry Plus', 'batch_size' => 1, 'batch_unit' => 'L']);
    $item = $bom->items()->create(['raw_material_id' => $material->id, 'qty_per_batch' => 8, 'unit' => 'gm']);

    $this->delete("/inventory/materials/{$material->id}")->assertSessionHasNoErrors();

    $item = BomItem::findOrFail($item->id);

    // The ingredient is still on the recipe, and still has a name.
    expect($item->raw_material_id)->toBeNull();
    expect($item->material_name)->toBe('Folic Acid');
    expect($item->materialLabel())->toBe('Folic Acid');
    expect($item->materialIsGone())->toBeTrue();
    expect((float) $item->qty_per_batch)->toBe(8.0);
});

it('keeps the stock ledger readable after the material is deleted', function () {
    $this->actingAs(materialNameUser());
    $material = namedMaterial('Atonic');

    $movement = InventoryTransaction::create([
        'raw_material_id' => $material->id,
        'type'            => 'purchase',
        'qty'             => 10,
        'previous_stock'  => 50,
        'new_stock'       => 60,
    ]);

    $this->delete("/inventory/materials/{$material->id}")->assertSessionHasNoErrors();

    $movement = InventoryTransaction::findOrFail($movement->id);

    expect($movement->material_name)->toBe('Atonic');
    expect((float) $movement->qty)->toBe(10.0);
});

it('does not rewrite old history when a material is renamed', function () {
    $this->actingAs(materialNameUser());
    $material = namedMaterial('Folic Acid');

    $bom  = Bom::create(['name' => 'Cherry Plus', 'batch_size' => 1, 'batch_unit' => 'L']);
    $item = $bom->items()->create(['raw_material_id' => $material->id, 'qty_per_batch' => 8, 'unit' => 'gm']);

    $material->update(['name' => 'Folic Acid 98%']);
    $item->update(['qty_per_batch' => 9]);

    // The line was written when it was called Folic Acid; while the material
    // is still there the live name wins on screen anyway.
    expect($item->fresh()->material_name)->toBe('Folic Acid');
    expect($item->fresh()->materialLabel())->toBe('Folic Acid 98%');
});

it('picks up the new name when a line is pointed at another material', function () {
    $this->actingAs(materialNameUser());
    $first  = namedMaterial('Folic Acid');
    $second = namedMaterial('Formaldehyde');

    $bom  = Bom::create(['name' => 'Cherry Plus', 'batch_size' => 1, 'batch_unit' => 'L']);
    $item = $bom->items()->create(['raw_material_id' => $first->id, 'qty_per_batch' => 8, 'unit' => 'gm']);

    $item->update(['raw_material_id' => $second->id]);

    expect($item->fresh()->material_name)->toBe('Formaldehyde');
});
