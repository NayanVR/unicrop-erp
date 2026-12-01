<?php

use App\Models\Company;
use App\Models\FinishedGood;
use App\Models\Policy;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;

/**
 * Products are mappings: a child company's own product name pointed at one of
 * Unicrop's finished goods, so an order placed under either name resolves to
 * the same thing.
 */
function createCompanyAdmin(Company $company): User
{
    $role = Role::firstOrCreate(['slug' => Role::ADMIN], ['name' => 'Admin']);
    $policy = Policy::where('is_system', true)->where('slug', Role::ADMIN)->first();

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->sync([$role->id]);
    $user->companies()->sync([
        $company->id => ['policy_id' => $policy?->id, 'is_default' => true],
    ]);

    return $user;
}

function unicropFinishedGood(Company $company, string $name): FinishedGood
{
    $good = FinishedGood::create(['name' => $name, 'quantity' => 0, 'unit' => 'ltr']);
    $good->forceFill(['company_id' => $company->id])->save();

    return $good;
}

test('a child company product can be mapped to a Unicrop finished good', function () {
    $unicrop = Company::first();
    $child   = Company::create(['name' => 'Child Co', 'slug' => 'child-co', 'is_active' => true]);

    $admin = createCompanyAdmin($unicrop);
    $good  = unicropFinishedGood($unicrop, 'Ribophyll');

    $this->actingAs($admin)->post('/products', [
        'company_id'       => $child->id,
        'name'             => 'Child Brand Name',
        'finished_good_id' => $good->id,
    ])->assertRedirect()->assertSessionDoesntHaveErrors();

    $product = Product::withoutGlobalScopes()->firstOrFail();

    expect($product->name)->toBe('Child Brand Name');
    expect($product->company_id)->toBe($child->id);
    expect($product->finished_good_id)->toBe($good->id);
});

test('a mapping needs both a company and a finished good', function () {
    $unicrop = Company::first();
    $admin   = createCompanyAdmin($unicrop);

    $this->actingAs($admin)->post('/products', ['name' => 'Dangling'])
        ->assertSessionHasErrors(['company_id', 'finished_good_id']);

    expect(Product::withoutGlobalScopes()->count())->toBe(0);
});

test('the page lists the child companies mappings, not its own', function () {
    $unicrop = Company::first();
    $child   = Company::create(['name' => 'Child Co', 'slug' => 'child-co', 'is_active' => true]);

    $admin = createCompanyAdmin($unicrop);
    $good  = unicropFinishedGood($unicrop, 'Ribophyll');

    $this->actingAs($admin)->post('/products', [
        'company_id'       => $child->id,
        'name'             => 'Child Brand Name',
        'finished_good_id' => $good->id,
    ])->assertSessionDoesntHaveErrors();

    $this->actingAs($admin)->get('/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('products', 1));
});

test('a mapping can be renamed and removed', function () {
    $unicrop = Company::first();
    $child   = Company::create(['name' => 'Child Co', 'slug' => 'child-co', 'is_active' => true]);

    $admin = createCompanyAdmin($unicrop);
    $good  = unicropFinishedGood($unicrop, 'Ribophyll');

    $this->actingAs($admin)->post('/products', [
        'company_id'       => $child->id,
        'name'             => 'First Name',
        'finished_good_id' => $good->id,
    ])->assertSessionDoesntHaveErrors();

    $product = Product::withoutGlobalScopes()->firstOrFail();

    $this->actingAs($admin)->patch("/products/{$product->id}", [
        'company_id'       => $child->id,
        'name'             => 'Second Name',
        'finished_good_id' => $good->id,
    ])->assertSessionDoesntHaveErrors();

    expect($product->fresh()->name)->toBe('Second Name');

    $this->actingAs($admin)->delete("/products/{$product->id}");

    expect(Product::withoutGlobalScopes()->count())->toBe(0);
});
