<?php

use App\Models\AiRequest;
use App\Models\AiToken;
use App\Models\Company;
use App\Models\Order;
use App\Models\Party;
use App\Models\PurchaseBill;
use App\Models\RawMaterial;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function aiCompany(string $slug = 'unicrop', string $name = 'Unicrop Biochem'): Company
{
    return Company::firstOrCreate(['slug' => $slug], ['name' => $name, 'is_active' => true]);
}

function aiUser(string $slug = 'admin', ?Company $company = null): User
{
    $company ??= aiCompany();
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->sync([$role->id]);
    $user->companies()->syncWithoutDetaching([$company->id => ['is_default' => true]]);

    return $user;
}

/** @param array<int, string> $abilities */
function aiKey(array $abilities = ['read'], ?User $user = null, ?Company $company = null): string
{
    $company ??= aiCompany();
    $user ??= aiUser('admin', $company);

    return AiToken::issue($company->id, $user->id, 'Qwen on Open WebUI', $abilities)['plain'];
}

function aiCall(string $key): array
{
    return ['Authorization' => 'Bearer '.$key];
}

function aiProduct(string $name, float $rate = 70): RawMaterial
{
    $material = RawMaterial::create([
        'name'            => $name,
        'category'        => 'Finished Goods',
        'unit'            => 'ltr',
        'stock_qty'       => 40,
        'gst'             => 18,
        'selling_rate'    => $rate,
        'approval_status' => 'approved',
        'is_active'       => true,
    ]);

    $material->forceFill(['company_id' => aiCompany()->id])->save();

    return $material;
}

// ── Getting in ───────────────────────────────────────────────────────────────

it('turns away a request with no key', function () {
    $this->getJson('/api/ai/products')->assertStatus(401);
});

it('turns away a key it does not know', function () {
    $this->getJson('/api/ai/products', aiCall('ubc_not-a-real-key'))->assertStatus(401);
});

it('turns away a key that was switched off', function () {
    $key = aiKey();
    AiToken::query()->update(['is_active' => false]);

    $this->getJson('/api/ai/products', aiCall($key))->assertStatus(401);
});

it('turns away a key whose user was deactivated', function () {
    $user = aiUser();
    $key = aiKey(['read'], $user);
    $user->update(['is_active' => false]);

    $this->getJson('/api/ai/products', aiCall($key))->assertStatus(403);
});

// ── What a key may do ────────────────────────────────────────────────────────

it('will not place an order with a read-only key', function () {
    $key = aiKey(['read']);

    $this->postJson('/api/ai/orders', [
        'customer' => 'Shree Agro',
        'items'    => [['product' => 'Ribophyll', 'quantity' => 5]],
    ], aiCall($key))->assertStatus(403);

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

it('will not record a bill with a key that may only order', function () {
    $key = aiKey(['read', 'orders.create']);

    $this->postJson('/api/ai/purchase-bills', [
        'vendor' => 'Gujarat Chemicals', 'bill_date' => '2026-12-01', 'amount' => 5000,
    ], aiCall($key))->assertStatus(403);

    expect(PurchaseBill::withoutGlobalScopes()->count())->toBe(0);
});

// ── Looking things up ────────────────────────────────────────────────────────

it('finds a product with its rate and stock', function () {
    $key = aiKey();
    aiProduct('Ribophyll', 70);
    aiProduct('Ultra Gold', 122);

    $this->getJson('/api/ai/products?q=ribo', aiCall($key))
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Ribophyll')
        ->assertJsonPath('data.0.rate', 70)
        ->assertJsonPath('data.0.in_stock', 40);
});

it('finds a party', function () {
    $key = aiKey();
    $party = Party::create(['name' => 'Shree Agro Centre', 'type' => 'customer', 'is_active' => true]);
    $party->forceFill(['company_id' => aiCompany()->id])->save();

    $this->getJson('/api/ai/parties?q=shree', aiCall($key))
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Shree Agro Centre');
});

it('says plainly when nothing matches', function () {
    $key = aiKey();

    $this->getJson('/api/ai/products?q=nothing-like-this', aiCall($key))
        ->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('message', 'No product matches "nothing-like-this".');
});

// ── Writing things down ──────────────────────────────────────────────────────

it('creates an order as a draft, never as a placed one', function () {
    $key = aiKey(['read', 'orders.create']);
    aiProduct('Ribophyll', 70);

    $response = $this->postJson('/api/ai/orders', [
        'customer' => 'Shree Agro Centre',
        'items'    => [['product' => 'Ribophyll', 'packing' => '1 Ltr', 'quantity' => 10]],
    ], aiCall($key))->assertOk();

    $order = Order::withoutGlobalScopes()->with('items')->firstOrFail();

    expect($order->status)->toBe('draft');
    expect($order->company_name)->toBe('Shree Agro Centre');
    expect($order->items)->toHaveCount(1);
    // No rate was given, so the product's own selling rate is used.
    expect((float) $order->items->first()->rate)->toBe(70.0);
    expect((float) $order->items->first()->amount)->toBe(700.0);
    // The draft has to open showing a real total, not zero.
    expect((float) $order->subtotal)->toBe(700.0);
    expect((float) $order->gst_total)->toBe(126.0);
    expect((float) $order->total_amount)->toBe(826.0);

    $response->assertJsonPath('data.status', 'draft');
    expect($response->json('message'))->toContain('waiting in All Orders');
});

it('refuses an order with no items', function () {
    $key = aiKey(['read', 'orders.create']);

    $this->postJson('/api/ai/orders', ['customer' => 'Shree Agro'], aiCall($key))
        ->assertStatus(422)
        ->assertJsonValidationErrors('items');
});

it('records a purchase bill', function () {
    $key = aiKey(['read', 'bills.create']);

    $this->postJson('/api/ai/purchase-bills', [
        'vendor'     => 'Gujarat Chemicals',
        'bill_date'  => '2026-12-01',
        'amount'     => 48000,
        'gst_amount' => 8640,
    ], aiCall($key))->assertOk();

    $bill = PurchaseBill::withoutGlobalScopes()->firstOrFail();

    expect($bill->vendor_name)->toBe('Gujarat Chemicals');
    expect((float) $bill->amount)->toBe(48000.0);
    expect($bill->payment_status)->toBe('unpaid');
});

// ── Staying inside the company ───────────────────────────────────────────────

it('cannot see another company through a key', function () {
    $other = Company::create(['name' => 'Other Co', 'slug' => 'other-co', 'is_active' => true]);
    $key = aiKey(['read'], aiUser('admin', $other), $other);

    aiProduct('Ribophyll', 70);

    $this->getJson('/api/ai/products?q=ribo', aiCall($key))
        ->assertOk()
        ->assertJsonPath('data', []);
});

// ── The record of what it did ────────────────────────────────────────────────

it('writes down every call, refusals included', function () {
    $key = aiKey(['read']);
    aiProduct('Ribophyll', 70);

    $this->getJson('/api/ai/products?q=ribo', aiCall($key));
    $this->postJson('/api/ai/orders', ['customer' => 'X', 'items' => []], aiCall($key));
    $this->getJson('/api/ai/products', aiCall('ubc_wrong'));

    $logged = AiRequest::orderBy('id')->get();

    expect($logged)->toHaveCount(3);
    expect($logged[0]->action)->toBe('GET api/ai/products');
    expect($logged[0]->status)->toBe(200);
    // The refusal is on the record too, with no key attached to it.
    expect($logged[1]->status)->toBe(403);
    expect($logged[2]->status)->toBe(401);
    expect($logged[2]->ai_token_id)->toBeNull();
});

it('notes when a key was last used', function () {
    $key = aiKey();

    expect(AiToken::firstOrFail()->last_used_at)->toBeNull();

    $this->getJson('/api/ai/products', aiCall($key))->assertOk();

    expect(AiToken::firstOrFail()->last_used_at)->not->toBeNull();
});

// ── What the model is told it can do ─────────────────────────────────────────

it('describes only the tools the key is allowed', function () {
    $readOnly = aiKey(['read']);

    $schema = $this->getJson('/api/ai/openapi.json', aiCall($readOnly))->assertOk()->json();

    expect($schema['paths'])->toHaveKey('/api/ai/products');
    expect($schema['paths'])->not->toHaveKey('/api/ai/orders');
    expect($schema['paths'])->not->toHaveKey('/api/ai/purchase-bills');
});

it('describes the writing tools once the key may use them', function () {
    $full = aiKey(['read', 'orders.create', 'bills.create']);

    $schema = $this->getJson('/api/ai/openapi.json', aiCall($full))->assertOk()->json();

    expect($schema['paths'])->toHaveKey('/api/ai/orders');
    expect($schema['paths'])->toHaveKey('/api/ai/purchase-bills');
    expect($schema['paths']['/api/ai/orders']['post']['operationId'])->toBe('createOrder');
});

// ── The key itself ───────────────────────────────────────────────────────────

it('keeps only a hash of the key', function () {
    $plain = aiKey();
    $token = AiToken::firstOrFail();

    expect($token->token_hash)->not->toBe($plain);
    expect($token->token_hash)->toBe(hash('sha256', $plain));
    expect($token->getAttributes())->not->toHaveKey('token');
});

// ── Where the tools live ─────────────────────────────────────────────────────

it('keeps every tool under api/ai and nowhere else', function () {
    // laravel/mcp loads routes/ai.php itself, so a file by that name is
    // registered twice — once without the prefix, where `orders/{number}`
    // swallows /orders/create and locks the app's own pages out.
    $loose = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'ai.'))
        ->reject(fn ($route) => str_starts_with($route->uri(), 'api/ai/'))
        ->map(fn ($route) => $route->uri())
        ->values();

    expect($loose->all())->toBe([]);
});

it('leaves the order page alone', function () {
    $user = aiUser('admin');

    $this->actingAs($user)->get('/orders/create')->assertOk();
});

it('explains itself instead of crashing when its table is missing', function () {
    $this->actingAs(aiUser('admin'));

    // As it is on a server where the migration has not run yet.
    Schema::drop('ai_requests');
    Schema::drop('ai_tokens');

    $this->get('/ai-access')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('erp/ai-access/index')
            ->where('notReady', true)
            ->has('tokens', 0));
});
