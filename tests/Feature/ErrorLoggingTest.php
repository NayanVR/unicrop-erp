<?php

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

function loggingUser(): User
{
    $company = Company::firstOrCreate(
        ['slug' => 'unicrop'],
        ['name' => 'Unicrop Biochem', 'is_active' => true],
    );
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);
    $user->companies()->syncWithoutDetaching([$company->id => ['is_default' => true]]);

    return $user;
}

/**
 * Points the errors channel at a file of its own and hands back a reader, so
 * the real logging path is exercised rather than a stand-in for it.
 */
function errorLogReader(): callable
{
    $path = storage_path('logs/test-errors-'.uniqid().'.log');

    config(['logging.channels.errors' => [
        'driver' => 'single',
        'path'   => $path,
        'level'  => 'error',
    ]]);

    return fn (): string => is_file($path) ? (string) file_get_contents($path) : '';
}

/**
 * Reports a failure from inside a real request, so the hook sees the URL, the
 * signed-in user and the company exactly as it would in production.
 */
function reportFromRequest(TestCase $test, User $user, Throwable $e): void
{
    Route::middleware('web')->get('/__report', function () use ($e) {
        report($e);

        return 'reported';
    });

    $test->actingAs($user)->get('/__report')->assertOk();
}

it('logs an unhandled failure with who hit it and what they asked for', function () {
    $read = errorLogReader();
    $user = loggingUser();

    reportFromRequest($this, $user, new RuntimeException('the thing exploded'));

    $log = $read();

    expect($log)->toContain('the thing exploded');
    expect($log)->toContain(RuntimeException::class);
    expect($log)->toContain('/__report');
    expect($log)->toContain('"method":"GET"');
    expect($log)->toContain('"user":'.$user->id);
    expect($log)->toContain('"trace"');
});

it('stays quiet for the refusals that are not failures', function (Throwable $e) {
    $read = errorLogReader();

    reportFromRequest($this, loggingUser(), $e);

    expect($read())->toBe('');
})->with([
    'not found'    => fn () => new NotFoundHttpException('no such page'),
    'forbidden'    => fn () => new AccessDeniedHttpException('not for you'),
    'unauthorised' => fn () => new AuthenticationException('please sign in'),
    'validation'   => fn () => ValidationException::withMessages(['name' => 'required']),
]);
