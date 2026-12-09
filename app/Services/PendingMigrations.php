<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Which database updates have been written but not applied.
 *
 * Migrations are deliberately allowed to fail without stopping the site —
 * three deploys went down that way — but the cost is that the code can
 * outrun its own schema, and a page whose table is missing answers 500 with
 * nothing an admin can act on. This says, plainly, that an update is
 * waiting, so the app can show that instead of a stack trace.
 */
class PendingMigrations
{
    private const CACHE_KEY = 'erp.pending-migrations';
    private const CACHE_FOR = 60;

    /**
     * Names of the migrations still to run, newest last.
     *
     * @return array<int, string>
     */
    public static function names(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_FOR, fn () => self::look());
        } catch (Throwable) {
            // A broken cache store must not break the page asking.
            return [];
        }
    }

    public static function any(): bool
    {
        return self::names() !== [];
    }

    /** Forget the cached answer — after running migrations, say. */
    public static function forget(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // Nothing to do.
        }
    }

    /**
     * @return array<int, string>
     */
    private static function look(): array
    {
        try {
            if (! Schema::hasTable('migrations')) {
                return [];
            }

            $ran = DB::table('migrations')->pluck('migration')->flip();

            return collect(File::files(database_path('migrations')))
                ->map(fn ($file) => $file->getFilenameWithoutExtension())
                ->reject(fn ($name) => $ran->has($name))
                ->sort()
                ->values()
                ->all();
        } catch (Throwable) {
            // Cannot tell — say nothing rather than cry wolf.
            return [];
        }
    }
}
