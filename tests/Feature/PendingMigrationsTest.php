<?php

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\PendingMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function migrationUser(string $slug = 'admin'): User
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

/** Make the database look as if the last update had not been applied. */
function pretendOneIsPending(): string
{
    PendingMigrations::forget();

    $name = DB::table('migrations')->orderByDesc('id')->value('migration');
    DB::table('migrations')->where('migration', $name)->delete();
    PendingMigrations::forget();

    return $name;
}

it('says nothing is waiting when everything has run', function () {
    PendingMigrations::forget();

    expect(PendingMigrations::any())->toBeFalse();
    expect(PendingMigrations::names())->toBe([]);
});

it('names an update that has not been applied', function () {
    $name = pretendOneIsPending();

    expect(PendingMigrations::names())->toContain($name);
    expect(PendingMigrations::any())->toBeTrue();
});

it('tells an admin on every page', function () {
    pretendOneIsPending();

    $this->actingAs(migrationUser())
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('pendingMigrations', 1));
});

it('does not bother anyone else with it', function () {
    pretendOneIsPending();

    $this->actingAs(migrationUser('sales'))
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('pendingMigrations', 0));
});

it('says nothing when there is nothing to say', function () {
    PendingMigrations::forget();

    $this->actingAs(migrationUser())
        ->get('/dashboard')
        ->assertInertia(fn ($page) => $page->where('pendingMigrations', 0));
});

it('lets an admin apply them and shows what it said', function () {
    $name = pretendOneIsPending();

    $this->actingAs(migrationUser())
        ->post('/system/migrate')
        ->assertSessionHas('migration_result.ok', true);

    expect(DB::table('migrations')->where('migration', $name)->exists())->toBeTrue();
    expect(PendingMigrations::any())->toBeFalse();
});

it('keeps that button to admins', function () {
    $this->actingAs(migrationUser('sales'))
        ->post('/system/migrate')
        ->assertForbidden();
});

it('answers rather than throws when it cannot tell', function () {
    // As it is on a database so far behind that even `migrations` is absent.
    PendingMigrations::forget();
    Schema::drop('migrations');

    expect(PendingMigrations::names())->toBe([]);
    expect(PendingMigrations::any())->toBeFalse();
});
