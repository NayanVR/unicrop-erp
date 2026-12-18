<?php

use App\Models\Company;
use App\Models\Party;
use App\Models\Role;
use App\Models\User;
use App\Services\PartyImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

function importUser(string $slug = 'admin'): User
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

/** A CSV in the shape these lists come in, written to a real temp file. */
function importCsv(array $rows, array $headings = null): string
{
    $headings ??= [
        'Sr No', 'Party Name', 'Address', 'Group', 'Pincode', 'State Name',
        'Contact Person', 'Phone No', 'Mobile No', 'Email', 'Website',
        'PAN No', 'GSTIN', 'Reg Type',
    ];

    $path = tempnam(sys_get_temp_dir(), 'parties').'.csv';
    $handle = fopen($path, 'w');

    // These exports open with a title line above the headings.
    fputcsv($handle, ['Address Book']);
    fputcsv($handle, $headings);

    foreach ($rows as $row) {
        fputcsv($handle, $row);
    }

    fclose($handle);

    return $path;
}

function importRow(array $overrides = []): array
{
    return array_values(array_merge([
        'sr'      => '1',
        'name'    => 'AADYA ORGANIC',
        'address' => 'VILLAGE DARABNAGAR, AONLA ROAD, Bareilly',
        'group'   => 'Sundry Debtors',
        'pincode' => '243301',
        'state'   => 'Uttar Pradesh',
        'contact' => '',
        'phone'   => '',
        'mobile'  => '8630335338',
        'email'   => '',
        'website' => '',
        'pan'     => 'ARJPM4325Q',
        'gstin'   => '09ARJPM4325Q1Z4',
        'regtype' => 'Regular',
    ], $overrides));
}

function runImport(array $rows, ?User $user = null): array
{
    $import = app(PartyImport::class);
    $read = $import->read(importCsv($rows), 'csv');

    return $import->import($read['rows'], $user?->id);
}

test('a row becomes a party with its details in the right fields', function () {
    importUser();
    runImport([importRow()]);

    $party = Party::withoutGlobalScopes()->first();

    expect($party->name)->toBe('AADYA ORGANIC');
    expect($party->type)->toBe('customer');
    expect($party->gst_no)->toBe('09ARJPM4325Q1Z4');
    expect($party->pan_no)->toBe('ARJPM4325Q');
    expect($party->phone)->toBe('8630335338');
    expect($party->state)->toBe('Uttar Pradesh');
    expect($party->pincode)->toBe('243301');
    expect($party->is_active)->toBeTrue();
});

test('an imported party pays in advance until somebody grants it credit', function () {
    importUser();
    runImport([importRow()]);

    $party = Party::withoutGlobalScopes()->first();

    // The same starting point as a party added by hand. A spreadsheet must
    // not be able to hand out credit.
    expect((float) $party->credit_limit)->toBe(0.0);
    expect($party->credit_policy)->toBe('block');
});

test('the heading row is found below the title line, whatever the order', function () {
    importUser();

    $import = app(PartyImport::class);
    $path = importCsv(
        [['Mahadev Agro', '9876543210', 'Gujarat']],
        ['Name', 'Mobile', 'State'],
    );

    $read = $import->read($path, 'csv');

    expect($read['rows'])->toHaveCount(1);
    expect($read['rows'][0]['name'])->toBe('Mahadev Agro');
    expect($read['rows'][0]['mobile'])->toBe('9876543210');
});

test('Sundry Creditors come in as suppliers', function () {
    importUser();
    runImport([importRow(['name' => 'Shah Chemicals', 'group' => 'Sundry Creditors'])]);

    expect(Party::withoutGlobalScopes()->first()->type)->toBe('supplier');
});

test('the same name twice in one file makes one party', function () {
    importUser();

    $result = runImport([
        importRow(),
        importRow(['address' => 'A newer address for the same shop']),
    ]);

    expect(Party::withoutGlobalScopes()->count())->toBe(1);
    expect($result['repeats'])->toBe(1);
    expect($result['added'])->toBe(1);
});

test('one name under two GST numbers is kept as two parties', function () {
    importUser();

    $result = runImport([
        importRow(['name' => 'SRI HARI FERTILIZERS', 'gstin' => '09ARJPM4325Q1Z4']),
        importRow(['name' => 'SRI HARI FERTILIZERS', 'gstin' => '24AZMPA0091Q1Z6']),
    ]);

    expect(Party::withoutGlobalScopes()->count())->toBe(2);
    expect($result['same_name_different_gst'])->toContain('SRI HARI FERTILIZERS');
});

test('two names under one GST number are kept apart and reported', function () {
    importUser();

    // A renamed firm: both names are still searched for, so folding them
    // together would lose one.
    $result = runImport([
        importRow(['name' => 'AARADHYA ENTERPRISE']),
        importRow(['name' => 'POLVO BIOTECH']),
    ]);

    expect(Party::withoutGlobalScopes()->count())->toBe(2);
    expect($result['shared_gst'])->toHaveCount(1);
    expect($result['shared_gst'][0])->toContain('POLVO BIOTECH');
});

test('running the same file twice adds nothing the second time', function () {
    importUser();

    runImport([importRow(), importRow(['name' => 'Second Shop', 'gstin' => '24AZMPA0091Q1Z6'])]);
    $again = runImport([importRow(), importRow(['name' => 'Second Shop', 'gstin' => '24AZMPA0091Q1Z6'])]);

    expect(Party::withoutGlobalScopes()->count())->toBe(2);
    expect($again['added'])->toBe(0);
    expect($again['unchanged'])->toBe(2);
});

test('a party already on file keeps what it has and gains what it lacks', function () {
    importUser();

    $party = Party::create([
        'name'    => 'AADYA ORGANIC',
        'type'    => 'customer',
        'phone'   => '9999999999',
        'address' => 'The address the office already has',
    ]);
    $party->forceFill(['company_id' => Company::where('slug', 'unicrop')->value('id')])->save();

    runImport([importRow()]);

    $party->refresh();

    // Kept.
    expect($party->phone)->toBe('9999999999');
    expect($party->address)->toBe('The address the office already has');

    // Gained.
    expect($party->gst_no)->toBe('09ARJPM4325Q1Z4');
    expect($party->pincode)->toBe('243301');
});

test("an existing party's credit terms are never touched by an import", function () {
    importUser();

    $party = Party::create([
        'name'          => 'AADYA ORGANIC',
        'type'          => 'customer',
        'credit_limit'  => 50000,
        'credit_days'   => 30,
        'credit_policy' => 'warn',
    ]);
    $party->forceFill(['company_id' => Company::where('slug', 'unicrop')->value('id')])->save();

    runImport([importRow()]);

    $party->refresh();

    expect((float) $party->credit_limit)->toBe(50000.0);
    expect($party->credit_days)->toBe(30);
    expect($party->credit_policy)->toBe('warn');
});

test('two numbers in one cell keep the first and note the rest', function () {
    importUser();
    runImport([importRow(['mobile' => '9413352722/8930004587'])]);

    $party = Party::withoutGlobalScopes()->first();

    expect($party->phone)->toBe('9413352722');
    expect($party->notes)->toContain('8930004587');
});

test('a PAN or GSTIN that is not one is kept as a note, not in the field', function () {
    importUser();
    runImport([importRow(['pan' => 'NOT-A-PAN', 'gstin' => 'rubbish'])]);

    $party = Party::withoutGlobalScopes()->first();

    expect($party->pan_no)->toBeNull();
    expect($party->gst_no)->toBeNull();
    expect($party->notes)->toContain('NOT-A-PAN');
    expect($party->notes)->toContain('rubbish');
});

test('control characters Excel writes as _x0004_ are cleaned out', function () {
    importUser();
    runImport([importRow(['regtype' => '_x0004_ Unknown'])]);

    expect(Party::withoutGlobalScopes()->first()->notes)->not->toContain('_x0004_');
});

test('a bad email is dropped rather than stored', function () {
    importUser();
    runImport([importRow(['email' => 'not an email'])]);

    expect(Party::withoutGlobalScopes()->first()->email)->toBeNull();
});

test('rows with no name are skipped', function () {
    importUser();

    $result = runImport([importRow(), importRow(['name' => '', 'gstin' => '']), importRow(['name' => '  '])]);

    expect($result['read'])->toBe(1);
    expect(Party::withoutGlobalScopes()->count())->toBe(1);
});

test('the endpoint imports an uploaded file', function () {
    $user = importUser();
    $path = importCsv([importRow(), importRow(['name' => 'Second Shop', 'gstin' => ''])]);

    $this->actingAs($user)
        ->post('/parties/import', [
            'file' => new UploadedFile($path, 'customers.csv', 'text/csv', null, true),
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(Party::withoutGlobalScopes()->count())->toBe(2);
});

test('a file with no party-name column is refused with a reason', function () {
    $user = importUser();
    $path = importCsv([['x', 'y']], ['Something', 'Else']);

    $this->actingAs($user)
        ->post('/parties/import', [
            'file' => new UploadedFile($path, 'wrong.csv', 'text/csv', null, true),
        ])
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(Party::withoutGlobalScopes()->count())->toBe(0);
});

test('only people who may manage parties can import', function () {
    $design = importUser('design');
    $path = importCsv([importRow()]);

    $this->actingAs($design)
        ->post('/parties/import', [
            'file' => new UploadedFile($path, 'customers.csv', 'text/csv', null, true),
        ])
        ->assertForbidden();

    expect(Party::withoutGlobalScopes()->count())->toBe(0);
});
