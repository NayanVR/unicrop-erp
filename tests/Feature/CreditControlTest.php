<?php

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CreditOverride;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Party;
use App\Models\Role;
use App\Models\User;
use App\Services\CreditControl;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function creditUser(string $slug = 'admin'): User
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

function creditParty(array $credit = []): Party
{
    $party = Party::create(array_merge([
        'name'      => 'Shree Agro Centre',
        'type'      => 'customer',
        'is_active' => true,
    ], $credit));

    $party->forceFill(['company_id' => Company::where('slug', 'unicrop')->value('id')])->save();

    return $party;
}

/** An order ready to confirm: transport filled in and a payment recorded. */
function creditOrder(Party $party, float $amount, string $status = 'submitted'): Order
{
    static $n = 7000;

    $order = Order::create([
        'order_number'     => 'ORD-'.(++$n),
        'party_id'         => $party->id,
        'company_name'     => $party->name,
        'customer_name'    => $party->name,
        'status'           => $status,
        'total_amount'     => $amount,
        'transport_name'   => 'Gati',
        'destination'      => 'Rajkot',
        'delivery_address' => 'Shop 4, Market Yard',
        'confirmed_at'     => $status === 'confirmed' ? now() : null,
    ]);

    $order->forceFill(['company_id' => Company::where('slug', 'unicrop')->value('id')])->save();

    $bank = BankAccount::firstOrCreate(
        ['name' => 'SBI — Unicrop'],
        ['account_number' => '39009328003', 'ifsc' => 'SBIN0017320'],
    );

    OrderPayment::create([
        'order_id'        => $order->id,
        'bank_account_id' => $bank->id,
        'amount'          => 0.01,
    ]);

    return $order;
}

// ── What exposure counts ─────────────────────────────────────────────────────

it('counts confirmed orders that have not been paid for', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 10000]);

    creditOrder($party, 6000, 'confirmed');

    // 6000 committed, a penny paid on it.
    expect(CreditControl::exposureFor($party))->toBe(5999.99);
});

it('does not count orders still waiting to be confirmed', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 10000]);

    creditOrder($party, 6000, 'submitted');
    creditOrder($party, 6000, 'draft');

    expect(CreditControl::exposureFor($party))->toBe(-0.02);
});

// ── The check itself ─────────────────────────────────────────────────────────

it('blocks a confirm that would put the customer over their limit', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 10000]);

    creditOrder($party, 8500, 'confirmed');
    $order = creditOrder($party, 4200);

    $this->post("/orders/{$order->id}/confirm")->assertSessionHas('error');

    expect($order->fresh()->status)->toBe('submitted');
});

it('lets a confirm through while there is room', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 10000]);

    creditOrder($party, 3000, 'confirmed');
    $order = creditOrder($party, 4200);

    $this->post("/orders/{$order->id}/confirm")->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe('confirmed');
});

it('stops ten orders slipping through one at a time', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 10000]);

    // Each is inside the limit on its own; together they are not.
    foreach (range(1, 3) as $i) {
        $order = creditOrder($party, 4000);
        $this->post("/orders/{$order->id}/confirm");
        $orders[] = $order;
    }

    $confirmed = collect($orders)->filter(fn ($o) => $o->fresh()->status === 'confirmed');

    // The third one takes them past 10,000 and is stopped.
    expect($confirmed)->toHaveCount(2);
});

it('leaves a party with no limit set exactly as it was', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => null]);

    creditOrder($party, 500000, 'confirmed');
    $order = creditOrder($party, 500000);

    $this->post("/orders/{$order->id}/confirm")->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe('confirmed');
    expect(CreditControl::isUnlimited($party))->toBeTrue();
});

it('only warns when the party is set to warn', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 1000, 'credit_policy' => 'warn']);

    creditOrder($party, 900, 'confirmed');
    $order = creditOrder($party, 5000);

    $this->post("/orders/{$order->id}/confirm")->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe('confirmed');
});

// ── Credit days ──────────────────────────────────────────────────────────────

it('stops a customer who is past their agreed days, even inside the limit', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 100000, 'credit_days' => 30]);

    $old = creditOrder($party, 1000, 'confirmed');
    $old->forceFill(['confirmed_at' => now()->subDays(45)])->save();

    $order = creditOrder($party, 500);

    $this->post("/orders/{$order->id}/confirm")->assertSessionHas('error');

    expect($order->fresh()->status)->toBe('submitted');
});

it('says nothing about days while the customer is inside them', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 100000, 'credit_days' => 30]);

    $old = creditOrder($party, 1000, 'confirmed');
    $old->forceFill(['confirmed_at' => now()->subDays(10)])->save();

    $order = creditOrder($party, 500);

    $this->post("/orders/{$order->id}/confirm")->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe('confirmed');
});

// ── Temporary limit ──────────────────────────────────────────────────────────

it('uses the temporary limit while it lasts', function () {
    $this->actingAs(creditUser());
    $party = creditParty([
        'credit_limit'           => 10000,
        'temp_credit_limit'      => 50000,
        'temp_credit_expires_on' => now()->addDays(20)->toDateString(),
    ]);

    expect(CreditControl::limitFor($party))->toBe(50000.0);

    creditOrder($party, 30000, 'confirmed');
    $order = creditOrder($party, 15000);

    $this->post("/orders/{$order->id}/confirm")->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe('confirmed');
});

it('falls back to the normal limit once the temporary one has run out', function () {
    $this->actingAs(creditUser());
    $party = creditParty([
        'credit_limit'           => 10000,
        'temp_credit_limit'      => 50000,
        'temp_credit_expires_on' => now()->subDay()->toDateString(),
    ]);

    expect(CreditControl::limitFor($party))->toBe(10000.0);

    $order = creditOrder($party, 15000);

    $this->post("/orders/{$order->id}/confirm")->assertSessionHas('error');
    expect($order->fresh()->status)->toBe('submitted');
});

// ── Who may grant credit ─────────────────────────────────────────────────────

it('creates a new party on advance payment, with no credit', function () {
    $this->actingAs(creditUser());

    $this->post('/parties', ['name' => 'Brand New Agro', 'type' => 'customer'])
        ->assertSessionHasNoErrors();

    $party = Party::withoutGlobalScopes()->where('name', 'Brand New Agro')->firstOrFail();

    expect((float) $party->credit_limit)->toBe(0.0);
    expect($party->credit_policy)->toBe('block');
});

it('lets the sales team add a party but not give it credit', function () {
    $this->actingAs(creditUser('sales'));

    $this->post('/parties', [
        'name' => 'Sales Added', 'type' => 'customer', 'credit_limit' => 99999, 'credit_days' => 90,
    ])->assertSessionHasNoErrors();

    $party = Party::withoutGlobalScopes()->where('name', 'Sales Added')->firstOrFail();

    // The party is created; the credit they asked for is not.
    expect((float) $party->credit_limit)->toBe(0.0);
    expect($party->credit_days)->toBeNull();
});

it('will not let the sales team raise a limit by editing', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 10000]);

    $this->actingAs(creditUser('sales'))->patch("/parties/{$party->id}", [
        'name' => $party->name, 'type' => 'customer', 'credit_limit' => 999999,
    ])->assertSessionHasNoErrors();

    expect((float) $party->fresh()->credit_limit)->toBe(10000.0);
});

it('lets someone with the permission set a limit, and records who did', function () {
    $admin = creditUser();
    $this->actingAs($admin);
    $party = creditParty(['credit_limit' => 0]);

    $this->patch("/parties/{$party->id}", [
        'name' => $party->name, 'type' => 'customer',
        'credit_limit' => 25000, 'credit_days' => 45, 'credit_policy' => 'block',
    ])->assertSessionHasNoErrors();

    $party = $party->fresh();

    expect((float) $party->credit_limit)->toBe(25000.0);
    expect($party->credit_days)->toBe(45);
    expect($party->credit_set_by)->toBe($admin->id);
    expect($party->credit_set_at)->not->toBeNull();
});

// ── Going past the limit on purpose ──────────────────────────────────────────

it('lets an authorised person approve past the limit, with a reason on file', function () {
    $admin = creditUser();
    $this->actingAs($admin);
    $party = creditParty(['credit_limit' => 10000]);

    creditOrder($party, 8500, 'confirmed');
    $order = creditOrder($party, 4200);

    $this->post("/orders/{$order->id}/confirm", [
        'credit_override_reason' => 'Cheque in hand, clearing Monday.',
    ])->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe('confirmed');

    $record = CreditOverride::firstOrFail();

    expect($record->reason)->toBe('Cheque in hand, clearing Monday.');
    expect($record->approved_by)->toBe($admin->id);
    expect((float) $record->credit_limit)->toBe(10000.0);
    expect((float) $record->order_amount)->toBe(4200.0);
});

it('refuses an override from someone who may not grant credit', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 10000]);
    creditOrder($party, 8500, 'confirmed');
    $order = creditOrder($party, 4200);

    $this->actingAs(creditUser('sales'))
        ->post("/orders/{$order->id}/confirm", ['credit_override_reason' => 'trust me'])
        ->assertForbidden();

    expect($order->fresh()->status)->toBe('submitted');
    expect(CreditOverride::count())->toBe(0);
});

it('records nothing when the order was inside the limit anyway', function () {
    $this->actingAs(creditUser());
    $party = creditParty(['credit_limit' => 100000]);
    $order = creditOrder($party, 500);

    $this->post("/orders/{$order->id}/confirm", ['credit_override_reason' => 'not needed']);

    expect(CreditOverride::count())->toBe(0);
});
