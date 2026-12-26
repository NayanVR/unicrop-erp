<?php

use App\Models\AiToken;
use App\Models\Company;
use App\Models\Party;
use App\Models\Role;
use App\Models\User;
use App\Services\CreditControl;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A customer added in the CRM turning up here.
 *
 * It goes through the same door as the spreadsheet import, so these check that
 * the rules really are the same: matched by name, nothing already on file
 * overwritten, and nobody arriving with credit.
 */
function crmKey(array $abilities = ['parties.create']): string
{
    $company = Company::firstOrCreate(
        ['slug' => 'unicrop'],
        ['name' => 'Unicrop Biochem', 'is_active' => true],
    );
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->sync([$role->id]);
    $user->companies()->syncWithoutDetaching([$company->id => ['is_default' => true]]);

    return AiToken::issue($company->id, $user->id, 'Setu CRM', $abilities)['plain'];
}

function sendCustomer(array $payload, ?string $key = null)
{
    $key ??= crmKey();

    return test()->withHeaders(['Authorization' => 'Bearer '.$key])
        ->postJson('/api/ai/customers', $payload);
}

test('a customer from the CRM becomes a party', function () {
    $response = sendCustomer([
        'name'           => 'Shree Agro Centre',
        'mobile'         => '9876543210',
        'email'          => 'shree@example.com',
        'address'        => 'Main Bazaar, Rajkot',
        'state'          => 'Gujarat',
        'pincode'        => '360001',
        'gstin'          => '24AZMPA0091Q1Z6',
        'pan'            => 'AZMPA0091Q',
        'contact_person' => 'Mahesh Patel',
    ]);

    $response->assertOk();
    expect($response->json('data.created'))->toBeTrue();

    $party = Party::withoutGlobalScopes()->first();

    expect($party->name)->toBe('Shree Agro Centre');
    expect($party->type)->toBe('customer');
    expect($party->phone)->toBe('9876543210');
    expect($party->gst_no)->toBe('24AZMPA0091Q1Z6');
    expect($party->customer_name)->toBe('Mahesh Patel');
    expect($party->state)->toBe('Gujarat');
});

test('a customer from the CRM arrives on advance payment', function () {
    sendCustomer(['name' => 'Shree Agro Centre']);

    $party = Party::withoutGlobalScopes()->first();

    // The CRM does not get to hand out credit either.
    expect((float) $party->credit_limit)->toBe(0.0);
    expect($party->credit_policy)->toBe('block');
    expect(CreditControl::isUnlimited($party))->toBeFalse();
});

test('whatever the CRM calls its fields, they land in the right place', function () {
    sendCustomer([
        'party_name'  => 'Mahadev Krishi Kendra',
        'mobile_no'   => '9999988888',
        'email_id'    => 'mahadev@example.com',
        'gst_number'  => '24AZMPA0091Q1Z6',
        'pan_card'    => 'AZMPA0091Q',
        'pin_code'    => '395003',
        'state_name'  => 'Gujarat',
        'contact name' => 'Ramesh',
    ]);

    $party = Party::withoutGlobalScopes()->first();

    expect($party->name)->toBe('Mahadev Krishi Kendra');
    expect($party->phone)->toBe('9999988888');
    expect($party->email)->toBe('mahadev@example.com');
    expect($party->gst_no)->toBe('24AZMPA0091Q1Z6');
    expect($party->pincode)->toBe('395003');
    expect($party->customer_name)->toBe('Ramesh');
});

test('the same customer sent twice does not become two', function () {
    $key = crmKey();

    sendCustomer(['name' => 'Shree Agro Centre', 'mobile' => '9876543210'], $key);
    $again = sendCustomer(['name' => 'shree agro centre', 'mobile' => '9876543210'], $key);

    expect(Party::withoutGlobalScopes()->count())->toBe(1);
    expect($again->json('data.created'))->toBeFalse();
});

test('an edit in the CRM fills a gap but does not overwrite the office', function () {
    $key = crmKey();

    sendCustomer(['name' => 'Shree Agro Centre', 'mobile' => '9876543210'], $key);

    $party = Party::withoutGlobalScopes()->first();
    $party->forceFill(['address' => 'The address the office checked'])->save();

    $response = sendCustomer([
        'name'    => 'Shree Agro Centre',
        'mobile'  => '1111111111',
        'address' => 'Whatever the CRM has',
        'gstin'   => '24AZMPA0091Q1Z6',
    ], $key);

    $party->refresh();

    // Kept: somebody here decided these.
    expect($party->phone)->toBe('9876543210');
    expect($party->address)->toBe('The address the office checked');

    // Gained: this was missing.
    expect($party->gst_no)->toBe('24AZMPA0091Q1Z6');
    expect($response->json('data.filled'))->toBeTrue();
});

test('a record with no name is refused with a reason, not a 500', function () {
    $response = sendCustomer(['mobile' => '9876543210']);

    $response->assertStatus(422);
    expect($response->json('error'))->toContain('needs a name');
    expect(Party::withoutGlobalScopes()->count())->toBe(0);
});

test('a key without the ability cannot add customers', function () {
    $readOnly = crmKey(['read']);

    sendCustomer(['name' => 'Shree Agro Centre'], $readOnly)->assertForbidden();

    expect(Party::withoutGlobalScopes()->count())->toBe(0);
});

test('no key, no customers', function () {
    $this->postJson('/api/ai/customers', ['name' => 'Shree Agro Centre'])->assertUnauthorized();

    expect(Party::withoutGlobalScopes()->count())->toBe(0);
});

test('a junk GST number is kept as a note rather than stored as one', function () {
    sendCustomer(['name' => 'Shree Agro Centre', 'gstin' => 'not a gstin']);

    $party = Party::withoutGlobalScopes()->first();

    expect($party->gst_no)->toBeNull();
    expect($party->notes)->toContain('not a gstin');
});

test('the ability is offered when a key is made', function () {
    expect(AiToken::ABILITIES)->toHaveKey('parties.create');
});
