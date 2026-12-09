<?php

namespace App\Http\Controllers;

use App\Services\PendingMigrations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Jobs an admin may need to run on the server, from the server's own screens.
 *
 * Migrations are allowed to fail without stopping the site, which keeps the
 * ERP up but leaves the schema behind the code until somebody with shell
 * access notices. This puts the same command behind a button, and shows what
 * it said — including why it failed, which is the part nobody could see.
 */
class SystemController extends Controller
{
    public function migrate(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->roles->first()?->slug === 'admin', 403);

        // A migration can rebuild a large table; the web timeout should not
        // be what decides whether it finishes.
        set_time_limit(0);

        try {
            $status = Artisan::call('migrate', ['--force' => true]);
            $output = trim(Artisan::output());
        } catch (Throwable $e) {
            $status = 1;
            $output = $e->getMessage();
        }

        PendingMigrations::forget();

        $left = count(PendingMigrations::names());

        return redirect()->back()->with('migration_result', [
            'ok'      => $status === 0 && $left === 0,
            'left'    => $left,
            // Long traces are not readable in a banner; the first part says
            // which migration failed and why, which is what is needed.
            'output'  => mb_substr($output, 0, 4000),
        ]);
    }
}
