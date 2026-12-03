<?php

use App\Models\Company;
use App\Models\Godown;
use App\Models\GodownStock;
use App\Models\RawMaterial;
use App\Models\Role;
use App\Models\UnitTransfer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function transferUser(string $slug = 'factory'): User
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

/** Two godowns and one material, with the sending godown already stocked. */
function transferSetup(float $atSource = 100): array
{
    // Godowns and materials are company-scoped, and the scope only knows
    // which company that is once a request has run. Without this the
    // fixtures land outside it and the controller cannot find them.
    test()->get('/unit-transfer')->assertOk();

    $companyId = Company::where('slug', 'unicrop')->value('id');

    $from = Godown::firstOrCreate(['name' => 'Manjusar']);
    $to   = Godown::firstOrCreate(['name' => 'Savli']);
    $from->forceFill(['company_id' => $companyId])->save();
    $to->forceFill(['company_id' => $companyId])->save();

    $material = RawMaterial::create([
        'name'            => 'Humic Acid',
        'unit'            => 'kg',
        'stock_qty'       => $atSource,
        'approval_status' => 'approved',
        'is_active'       => true,
    ]);
    $material->forceFill(['company_id' => $companyId])->save();

    GodownStock::create([
        'godown_id'       => $from->id,
        'raw_material_id' => $material->id,
        'stock_qty'       => $atSource,
    ]);

    return [$from, $to, $material];
}

function stockAt(Godown $godown, RawMaterial $material): float
{
    return (float) GodownStock::where('godown_id', $godown->id)
        ->where('raw_material_id', $material->id)
        ->value('stock_qty');
}

function createTransfer(float $qty = 30): array
{
    [$from, $to, $material] = transferSetup();

    test()->post('/unit-transfer', [
        'from_unit' => $from->name,
        'to_unit'   => $to->name,
        'item_type' => 'raw_material',
        'item_name' => $material->name,
        'quantity'  => $qty,
        'unit'      => 'kg',
    ])->assertSessionHasNoErrors();

    return [$from, $to, $material, UnitTransfer::withoutGlobalScopes()->latest('id')->firstOrFail()];
}

it('takes the stock out of the sending godown when the transfer leaves', function () {
    $this->actingAs(transferUser());
    [$from, $to, $material] = createTransfer(30);

    expect(stockAt($from, $material))->toBe(70.0);
    // Nothing has arrived yet — it is on the road.
    expect(stockAt($to, $material))->toBe(0.0);
});

it('credits the receiving godown only once it is unloaded', function () {
    $this->actingAs(transferUser());
    [$from, $to, $material, $transfer] = createTransfer(30);

    $this->patch("/unit-transfer/{$transfer->id}/status", ['status' => 'unloaded'])
        ->assertSessionHasNoErrors();

    expect(stockAt($from, $material))->toBe(70.0);
    expect(stockAt($to, $material))->toBe(30.0);
    expect($transfer->fresh()->received_by_user_id)->not->toBeNull();
});

it('puts the stock back when a transfer is cancelled', function () {
    $this->actingAs(transferUser());
    [$from, $to, $material, $transfer] = createTransfer(30);

    $this->patch("/unit-transfer/{$transfer->id}/status", ['status' => 'cancelled'])
        ->assertSessionHasNoErrors();

    expect(stockAt($from, $material))->toBe(100.0);
    expect(stockAt($to, $material))->toBe(0.0);
});

it('refuses to finalise a transfer twice, so stock cannot be credited again', function () {
    $this->actingAs(transferUser());
    [$from, $to, $material, $transfer] = createTransfer(30);

    $this->patch("/unit-transfer/{$transfer->id}/status", ['status' => 'unloaded']);
    $this->patch("/unit-transfer/{$transfer->id}/status", ['status' => 'unloaded'])
        ->assertSessionHas('error');

    // Credited once, not twice.
    expect(stockAt($to, $material))->toBe(30.0);
});

it('returns in-transit stock to the sender when the transfer is deleted', function () {
    $this->actingAs(transferUser());
    [$from, $to, $material, $transfer] = createTransfer(30);

    $this->delete("/unit-transfer/{$transfer->id}")->assertSessionHasNoErrors();

    expect(stockAt($from, $material))->toBe(100.0);
    expect(UnitTransfer::withoutGlobalScopes()->count())->toBe(0);
});

it('will not move a quantity of nothing', function () {
    $this->actingAs(transferUser());
    [$from, $to, $material] = transferSetup();

    $this->post('/unit-transfer', [
        'from_unit' => $from->name,
        'to_unit'   => $to->name,
        'item_type' => 'raw_material',
        'item_name' => $material->name,
        'quantity'  => 0,
        'unit'      => 'kg',
    ])->assertSessionHasErrors('quantity');

    expect(stockAt($from, $material))->toBe(100.0);
});

it('keeps the page away from roles that do not move stock', function (string $role) {
    $this->actingAs(transferUser($role))
        ->get('/unit-transfer')
        ->assertForbidden();
})->with(['sales', 'design']);
