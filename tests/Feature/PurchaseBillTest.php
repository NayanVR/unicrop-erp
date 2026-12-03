<?php

use App\Models\Company;
use App\Models\PurchaseBill;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function billUser(string $slug = 'admin'): User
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

function billPayload(array $overrides = []): array
{
    return array_merge([
        'vendor_name'    => 'Gujarat Chemicals',
        'bill_number'    => 'GC/2026/114',
        'bill_date'      => '2026-11-20',
        'amount'         => 48000,
        'gst_amount'     => 8640,
        'payment_status' => 'unpaid',
        'category'       => 'Raw Material',
    ], $overrides);
}

it('records a purchase bill against the user who entered it', function () {
    $admin = billUser();

    $this->actingAs($admin)->post('/purchase-bills', billPayload())
        ->assertSessionHasNoErrors();

    $bill = PurchaseBill::withoutGlobalScopes()->firstOrFail();

    expect($bill->vendor_name)->toBe('Gujarat Chemicals');
    expect((float) $bill->amount)->toBe(48000.0);
    expect($bill->user_id)->toBe($admin->id);
});

it('insists on a vendor, a date, an amount and a payment status', function () {
    $this->actingAs(billUser())
        ->post('/purchase-bills', ['notes' => 'nothing else'])
        ->assertSessionHasErrors(['vendor_name', 'bill_date', 'amount', 'payment_status']);

    expect(PurchaseBill::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a payment status it does not know', function () {
    $this->actingAs(billUser())
        ->post('/purchase-bills', billPayload(['payment_status' => 'maybe']))
        ->assertSessionHasErrors('payment_status');
});

it('refuses a negative amount', function () {
    $this->actingAs(billUser())
        ->post('/purchase-bills', billPayload(['amount' => -100]))
        ->assertSessionHasErrors('amount');
});

it('lets a bill be settled and removed', function () {
    $this->actingAs(billUser())->post('/purchase-bills', billPayload());
    $bill = PurchaseBill::withoutGlobalScopes()->firstOrFail();

    $this->patch("/purchase-bills/{$bill->id}", billPayload(['payment_status' => 'paid']))
        ->assertSessionHasNoErrors();

    expect($bill->fresh()->payment_status)->toBe('paid');

    $this->delete("/purchase-bills/{$bill->id}");

    expect(PurchaseBill::withoutGlobalScopes()->count())->toBe(0);
});

it('keeps purchase bills away from roles that do not buy', function (string $role) {
    $this->actingAs(billUser($role))
        ->get('/purchase-bills')
        ->assertForbidden();
})->with(['sales', 'design', 'factory']);
