<?php

use App\Models\Company;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\Party;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function securityUser(string $slug): User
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

// ── Passwords are never kept in clear ────────────────────────────────────────

it('has no column to keep a password in clear', function () {
    expect(Schema::hasColumn('users', 'password_plain'))->toBeFalse();
});

it('does not send any password to the user management screen', function () {
    $admin = securityUser('admin');

    $this->actingAs($admin)
        ->get('/users')
        ->assertOk()
        ->assertInertia(function ($page) {
            foreach ($page->toArray()['props']['users'] as $row) {
                expect($row)->not->toHaveKey('password_plain');
            }
        });
});

it('hands a new password back once instead of storing it', function () {
    $this->actingAs(securityUser('admin'));
    $role = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'Sales']);

    $this->post('/users', [
        'name'     => 'New Person',
        'email'    => 'new.person@example.com',
        'password' => 'hunter2-correct-horse',
        'roles'    => [$role->id],
        'status'   => 'active',
    ])->assertSessionHas('new_password.password', 'hunter2-correct-horse');

    $created = User::where('email', 'new.person@example.com')->firstOrFail();

    // Stored as a hash, and nowhere else.
    expect($created->password)->not->toBe('hunter2-correct-horse');
    expect(Hash::check('hunter2-correct-horse', $created->password))->toBeTrue();
    expect($created->getAttributes())->not->toHaveKey('password_plain');
});

// ── Identity paperwork stays with the people who handle it ───────────────────

function partyWithPanCard(): Party
{
    Storage::fake('local');
    Storage::disk('local')->put('party-pan-cards/1/pan_card.pdf', '%PDF-1.4 fake');

    $party = Party::create(['name' => 'Shree Agro', 'type' => 'customer', 'is_active' => true]);
    $party->forceFill([
        'company_id'    => Company::where('slug', 'unicrop')->value('id'),
        'pan_card_path' => 'party-pan-cards/1/pan_card.pdf',
    ])->save();

    return $party;
}

it('keeps a party PAN card away from roles that do not handle parties', function (string $role) {
    $this->actingAs(securityUser($role));
    $party = partyWithPanCard();

    $this->get("/parties/{$party->id}/pan-card")->assertForbidden();
})->with(['factory', 'design']);

it('still lets the sales side open a party PAN card', function () {
    $this->actingAs(securityUser('sales'));
    $party = partyWithPanCard();

    $this->get("/parties/{$party->id}/pan-card")->assertOk();
});

function orderWithAttachment(string $type): array
{
    Storage::fake('local');
    Storage::fake('public');

    $company = Company::where('slug', 'unicrop')->value('id');

    $order = Order::create([
        'order_number'  => 'ORD-9001',
        'company_name'  => 'Shree Agro',
        'customer_name' => 'Shree Agro',
        'status'        => 'submitted',
    ]);
    $order->forceFill(['company_id' => $company])->save();

    $disk = in_array($type, ['pan', 'aadhaar'], true) ? 'public' : 'local';
    Storage::disk($disk)->put("order-docs/{$order->id}/doc.pdf", '%PDF-1.4 fake');

    $attachment = OrderAttachment::create([
        'order_id'      => $order->id,
        'document_type' => $type,
        'path'          => "order-docs/{$order->id}/doc.pdf",
        'original_name' => 'doc.pdf',
        'mime_type'     => 'application/pdf',
        'size'          => 13,
    ]);

    return [$order, $attachment];
}

it('keeps an identity attachment away from the factory floor', function (string $type) {
    $this->actingAs(securityUser('factory'));
    [$order, $attachment] = orderWithAttachment($type);

    $this->get("/orders/{$order->id}/documents/{$attachment->id}")->assertForbidden();
})->with(['pan', 'aadhaar']);

it('still lets the factory pull an ordinary order document', function () {
    $this->actingAs(securityUser('factory'));
    [$order, $attachment] = orderWithAttachment('eway');

    $this->get("/orders/{$order->id}/documents/{$attachment->id}")->assertOk();
});

it('lets the accounts side pull an identity attachment', function () {
    $this->actingAs(securityUser('accountant'));
    [$order, $attachment] = orderWithAttachment('pan');

    $this->get("/orders/{$order->id}/documents/{$attachment->id}")->assertOk();
});

// ── The seeder no longer ships a known password ──────────────────────────────

it('refuses to create the first admin without a password being chosen', function () {
    User::query()->delete();
    putenv('ADMIN_PASSWORD');

    $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

    expect(User::where('email', 'admin@unicropbiochem.com')->exists())->toBeFalse();
});
