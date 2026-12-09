<?php

use App\Http\Middleware\AuthenticateAiToken;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveCurrentCompany;
use App\Services\CurrentCompany;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            // API routes use the web middleware stack so session auth + CSRF work with JS fetch
            Route::middleware('web')
                ->prefix('api/v1')
                ->group(base_path('routes/api.php'));

            // The assistant's tools: a key in the header, no session, no CSRF.
            // Not routes/ai.php — laravel/mcp claims that name and loads it
            // itself, which would register every route here a second time
            // without the prefix.
            Route::prefix('api/ai')
                ->group(base_path('routes/ai-tools.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->alias([
            'role'     => EnsureUserHasRole::class,
            'ai.token' => AuthenticateAiToken::class,
        ]);

        $middleware->web(append: [
            HandleAppearance::class,
            ResolveCurrentCompany::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A 500 in front of someone used to leave nothing anyone would find.
        // Unhandled failures now go to their own log with enough context to
        // act on: who hit it, which company they were in, and what they asked
        // for. Expected refusals (404, 403, validation) are not failures and
        // would only bury the real ones.
        // Laravel drops the expected ones before this runs — 404s, 403s,
        // validation, sign-in prompts — so what arrives here is a real
        // failure. ErrorLoggingTest holds that guarantee in place.
        $exceptions->report(function (Throwable $e): void {
            // Writing this down must never be able to break the page. If the
            // file cannot be opened — the wrong owner after an artisan run as
            // root, a full disk — throwing here would itself be reported, and
            // that report would throw again: every page answering 500 with a
            // wall of the same message. The default channel still carries the
            // failure, so losing the copy costs little.
            try {
                $request = request();
                $user    = $request?->user();

                Log::channel('errors')->error($e->getMessage(), [
                    'exception' => $e::class,
                    'at'        => $e->getFile().':'.$e->getLine(),
                    'url'       => $request?->fullUrl(),
                    'method'    => $request?->method(),
                    'user'      => $user?->id,
                    'user_name' => $user?->name,
                    'company'   => app(CurrentCompany::class)->id(),
                    'ip'        => $request?->ip(),
                    'trace'     => collect($e->getTrace())
                        ->take(8)
                        ->map(fn ($f) => ($f['file'] ?? '?').':'.($f['line'] ?? '?'))
                        ->all(),
                ]);
            } catch (Throwable) {
                // A logger cannot ask for help. Let it go.
            }
        });
    })->create();
