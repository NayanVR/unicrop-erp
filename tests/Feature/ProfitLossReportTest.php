<?php

use App\Models\Company;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function reportUser(string $slug = 'admin'): User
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

/** @param array<int, array{brand: string, size: string, qty: float, amount: float}> $items */
function soldOrder(string $date, string $status, array $items): Order
{
    static $n = 9000;

    $order = Order::create([
        'order_number'  => 'ORD-'.(++$n),
        'company_name'  => 'Shree Agro',
        'customer_name' => 'Shree Agro',
        'status'        => $status,
        'order_date'    => $date,
    ]);
    $order->forceFill([
        'company_id' => Company::where('slug', 'unicrop')->value('id'),
    ])->save();

    foreach ($items as $item) {
        OrderItem::create([
            'order_id'     => $order->id,
            'our_brand'    => $item['brand'],
            'packing_size' => $item['size'],
            'quantity'     => $item['qty'],
            'rate'         => $item['amount'] / max($item['qty'], 1),
            'amount'       => $item['amount'],
        ]);
    }

    return $order;
}

/** @return array<int, array<string, mixed>> */
function reportRows(int $year): array
{
    $rows = [];

    test()->get("/reports/profit-loss?year={$year}")
        ->assertOk()
        ->assertInertia(function ($page) use (&$rows) {
            $rows = $page->toArray()['props']['rows'];
        });

    return $rows;
}

it('adds up sales per product per month', function () {
    $this->actingAs(reportUser());

    soldOrder('2026-03-04', 'confirmed', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 10, 'amount' => 700]]);
    soldOrder('2026-03-19', 'dispatched', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 5, 'amount' => 350]]);

    $rows = reportRows(2026);

    expect($rows)->toHaveCount(1);
    expect($rows[0]['month'])->toBe(3);
    expect((float) $rows[0]['qty'])->toBe(15.0);
    expect((float) $rows[0]['sales'])->toBe(1050.0);
});

it('keeps each month and each pack size on its own line', function () {
    $this->actingAs(reportUser());

    soldOrder('2026-03-04', 'confirmed', [
        ['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 10, 'amount' => 700],
        ['brand' => 'Ribophyll', 'size' => '5 Ltr', 'qty' => 2, 'amount' => 450],
    ]);
    soldOrder('2026-04-04', 'confirmed', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 1, 'amount' => 70]]);

    expect(reportRows(2026))->toHaveCount(3);
});

it('counts only orders that were actually sold', function () {
    $this->actingAs(reportUser());

    soldOrder('2026-03-04', 'confirmed', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 10, 'amount' => 700]]);
    // Still being worked on — not revenue.
    soldOrder('2026-03-05', 'draft', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 99, 'amount' => 6930]]);
    soldOrder('2026-03-06', 'submitted', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 99, 'amount' => 6930]]);

    $rows = reportRows(2026);

    expect($rows)->toHaveCount(1);
    expect((float) $rows[0]['sales'])->toBe(700.0);
});

it('shows one year at a time', function () {
    $this->actingAs(reportUser());

    soldOrder('2025-07-04', 'confirmed', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 10, 'amount' => 700]]);
    soldOrder('2026-07-04', 'confirmed', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 4, 'amount' => 280]]);

    expect((float) reportRows(2025)[0]['sales'])->toBe(700.0);
    expect((float) reportRows(2026)[0]['sales'])->toBe(280.0);
});

it('offers every year that has sales in it', function () {
    $this->actingAs(reportUser());

    soldOrder('2025-07-04', 'confirmed', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 1, 'amount' => 70]]);
    soldOrder('2026-07-04', 'confirmed', [['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 1, 'amount' => 70]]);

    $this->get('/reports/profit-loss')->assertInertia(function ($page) {
        expect($page->toArray()['props']['years'])->toBe([2026, 2025]);
    });
});

it('skips a line with no product name on it', function () {
    $this->actingAs(reportUser());

    soldOrder('2026-03-04', 'confirmed', [
        ['brand' => 'Ribophyll', 'size' => '1 Ltr', 'qty' => 10, 'amount' => 700],
        ['brand' => '', 'size' => '1 Ltr', 'qty' => 3, 'amount' => 210],
    ]);

    expect(reportRows(2026))->toHaveCount(1);
});

it('keeps the profit and loss report away from the shop floor', function (string $role) {
    $this->actingAs(reportUser($role))
        ->get('/reports/profit-loss')
        ->assertForbidden();
})->with(['sales', 'factory', 'design']);
