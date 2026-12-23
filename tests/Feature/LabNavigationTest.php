<?php

use App\Services\LabNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Four pages behind one entry in the sidebar, with a tab strip to move
 * between them — and only the tabs the person may actually open, because a
 * tab that leads to a refusal is worse than no tab.
 *
 * Fixtures come from tests/Support/lab.php.
 */

/** @return array<int, string> */
function tabIds($user): array
{
    return array_column(LabNavigation::tabsFor($user), 'id');
}

test('the lab sees all four', function () {
    expect(tabIds(batchUser('lab')))->toBe(['batches', 'parameters', 'specs', 'trials']);
});

test('admin sees all four', function () {
    expect(tabIds(batchUser('admin')))->toBe(['batches', 'parameters', 'specs', 'trials']);
});

test('factory sees the lab but not the experiments', function () {
    // Reading results is part of making things; running trials is not.
    expect(tabIds(batchUser('factory')))->toBe(['batches', 'parameters', 'specs']);
});

test('sales gets no tabs at all', function () {
    expect(tabIds(batchUser('sales')))->toBe([]);
});

test('a signed-out visitor gets nothing', function () {
    expect(LabNavigation::tabsFor(null))->toBe([]);
});

test('the sidebar entry lands wherever the person may go', function () {
    expect(LabNavigation::homeFor(batchUser('lab')))->toContain('/lab/batches');
    expect(LabNavigation::homeFor(batchUser('sales')))->toBeNull();
});

test('every tab points at a page that opens', function () {
    $user = batchUser('admin');

    foreach (LabNavigation::tabsFor($user) as $tab) {
        $this->actingAs($user)->get($tab['href'])->assertOk();
    }
});

test("factory's tabs all open for factory", function () {
    $user = batchUser('factory');

    $tabs = LabNavigation::tabsFor($user);

    expect($tabs)->not->toBeEmpty();

    foreach ($tabs as $tab) {
        $this->actingAs($user)->get($tab['href'])->assertOk();
    }
});

test('each page tells the strip which tab it is', function () {
    $user = batchUser('admin');

    foreach ([
        '/lab/batches'    => 'batches',
        '/lab/parameters' => 'parameters',
        '/lab/specs'      => 'specs',
        '/rnd/trials'     => 'trials',
    ] as $url => $expected) {
        $this->actingAs($user)
            ->get($url)
            ->assertInertia(fn ($page) => $page
                ->where('labTab', $expected)
                ->has('labTabs', 4));
    }
});
