<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Parties with no company are invisible.
 *
 * Everything on the Parties screen is filtered by the company you are working
 * in — `BelongsToCompany` adds `where company_id = ...` — so a party whose
 * company is empty matches nothing and appears nowhere. The 3,324 customers
 * brought in from the Tally list were inserted straight into the table without
 * one, so they are all in the database and none of them are on the screen.
 *
 * Where there is only one company there is nothing to decide, so they are
 * given it. Where there is more than one, guessing would put customers under
 * the wrong company — which is worse than leaving them where somebody can
 * still find them — so it says so and stops.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('parties') || ! Schema::hasColumn('parties', 'company_id')) {
            return;
        }

        $orphans = DB::table('parties')->whereNull('company_id')->count();

        if ($orphans === 0) {
            return;
        }

        $companies = DB::table('companies')->orderBy('id')->pluck('id');

        if ($companies->count() !== 1) {
            Log::warning(
                "{$orphans} parties have no company, so they do not appear on the Parties screen. "
                ."There are {$companies->count()} companies, so which one they belong to is a "
                .'decision somebody has to make rather than something to guess at here.'
            );

            return;
        }

        $company = $companies->first();
        $moved = 0;

        // In chunks: the site is still serving while this goes through.
        do {
            $ids = DB::table('parties')
                ->whereNull('company_id')
                ->orderBy('id')
                ->limit(2000)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $moved += DB::table('parties')->whereIn('id', $ids)->update(['company_id' => $company]);
        } while (true);

        Log::warning("Gave {$moved} parties the only company there is, so they show on the Parties screen.");
    }

    public function down(): void
    {
        // Not reversed: there is no record of which parties were empty before,
        // and emptying them again would only hide them.
    }
};
