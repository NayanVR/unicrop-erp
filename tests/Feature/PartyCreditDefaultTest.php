<?php

use App\Models\Company;
use App\Models\Party;
use App\Services\CreditControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * An empty credit limit means no limit is enforced at all, and that is how
 * every party predating the credit feature was left — along with the 3,324
 * brought in from the Tally list. The migration puts them all on advance.
 */
function creditMigration(): object
{
    return require base_path(
        'database/migrations/2026_12_26_000001_put_every_party_on_advance_until_credit_is_granted.php'
    );
}

function partyWith(array $attributes): Party
{
    $party = Party::create(array_merge(['name' => 'Shree Agro', 'type' => 'customer'], $attributes));
    $party->forceFill(['company_id' => Company::firstOrCreate(
        ['slug' => 'unicrop'],
        ['name' => 'Unicrop Biochem', 'is_active' => true],
    )->id])->save();

    return $party;
}

test('an empty limit really does mean no limit, which is the problem', function () {
    $party = partyWith(['name' => 'Left empty']);
    DB::table('parties')->where('id', $party->id)->update(['credit_limit' => null]);

    expect(CreditControl::isUnlimited($party->fresh()))->toBeTrue();
});

test('every party with no limit is put on advance', function () {
    $a = partyWith(['name' => 'From the Tally list']);
    $b = partyWith(['name' => 'From before the feature', 'type' => 'supplier']);

    DB::table('parties')->whereIn('id', [$a->id, $b->id])->update(['credit_limit' => null]);

    creditMigration()->up();

    foreach ([$a, $b] as $party) {
        $party->refresh();

        expect((float) $party->credit_limit)->toBe(0.0);
        expect($party->credit_policy)->toBe('block');
        expect(CreditControl::isUnlimited($party))->toBeFalse();
    }
});

test('a limit somebody decided on is left exactly as it is', function () {
    $party = partyWith([
        'name'          => 'Has terms already',
        'credit_limit'  => 150000,
        'credit_days'   => 45,
        'credit_policy' => 'warn',
    ]);

    creditMigration()->up();

    $party->refresh();

    expect((float) $party->credit_limit)->toBe(150000.0);
    expect($party->credit_days)->toBe(45);
    expect($party->credit_policy)->toBe('warn');
});

test('a limit of zero somebody set on purpose is untouched', function () {
    $party = partyWith(['name' => 'Advance only already', 'credit_limit' => 0, 'credit_policy' => 'warn']);

    creditMigration()->up();

    // Only the empty ones are filled in, so this keeps its warn policy.
    expect($party->fresh()->credit_policy)->toBe('warn');
});

test('running it twice changes nothing the second time', function () {
    $party = partyWith(['name' => 'Left empty']);
    DB::table('parties')->where('id', $party->id)->update(['credit_limit' => null]);

    creditMigration()->up();
    $party->refresh();
    $party->update(['credit_limit' => 90000]);

    creditMigration()->up();

    expect((float) $party->fresh()->credit_limit)->toBe(90000.0);
});

test('an order for a party on advance is now checked again', function () {
    $party = partyWith(['name' => 'From the Tally list']);
    DB::table('parties')->where('id', $party->id)->update(['credit_limit' => null]);

    creditMigration()->up();

    // Nothing is enforced while the limit is empty; once it is zero the
    // check has something to measure against.
    expect(CreditControl::isUnlimited($party->fresh()))->toBeFalse();
    expect(CreditControl::limitFor($party->fresh()))->toBe(0.0);
});
