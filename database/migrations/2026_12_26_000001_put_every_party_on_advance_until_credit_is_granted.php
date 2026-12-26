<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Nobody has credit until somebody with the authority grants it.
 *
 * `credit_limit` left empty means no limit at all — `CreditControl::isUnlimited`
 * reads a null as "nothing is enforced" — and every party predating the credit
 * feature was left that way, as were the 3,324 customers brought in from the
 * Tally list. So the rule the office asked for ("a new party pays in advance;
 * credit is granted afterwards, by somebody who may grant it") was true of
 * parties added through the screen and of nobody else.
 *
 * This sets the same starting point on every party that has no limit: zero,
 * and blocking. It touches only the empty ones, so a limit somebody has
 * already decided on is left exactly as it stands, and running it twice
 * changes nothing the second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('parties') || ! Schema::hasColumn('parties', 'credit_limit')) {
            return;
        }

        $without = DB::table('parties')->whereNull('credit_limit')->count();

        if ($without === 0) {
            return;
        }

        // In chunks: the table runs to several thousand rows and the site is
        // still serving while this goes through.
        $changed = 0;

        do {
            $ids = DB::table('parties')
                ->whereNull('credit_limit')
                ->orderBy('id')
                ->limit(2000)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $changed += DB::table('parties')->whereIn('id', $ids)->update([
                'credit_limit'  => 0,
                'credit_policy' => 'block',
            ]);
        } while (true);

        Log::warning(
            "Put {$changed} parties on advance payment: they had no credit limit set, which meant "
            .'no limit was enforced. Anyone who should have credit now needs it granted by somebody '
            .'who may grant it.'
        );
    }

    /**
     * Not reversed. There is no record of which parties were empty before
     * this ran, and handing credit back to everyone to undo it would be
     * worse than leaving them on advance.
     */
    public function down(): void
    {
        //
    }
};
