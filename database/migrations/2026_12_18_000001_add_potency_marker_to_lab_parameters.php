<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which parameter is the one that says how strong the material is.
 *
 * `raw_materials.potency` already drives the recipes: a BOM line holds the
 * quantity at an assumed assay and the actual quantity is worked out from what
 * the material really is. Until now somebody typed that number in by hand,
 * which means the dosing was only as current as the last person to remember.
 *
 * Marked here rather than guessed from the parameter's name, because "Assay",
 * "Purity" and "a.i. content" are the same thing to a chemist and nothing at
 * all to a string comparison.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lab_parameters') || Schema::hasColumn('lab_parameters', 'updates_potency')) {
            return;
        }

        Schema::table('lab_parameters', function (Blueprint $table) {
            $table->boolean('updates_potency')->default(false)->after('method');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('lab_parameters') && Schema::hasColumn('lab_parameters', 'updates_potency')) {
            Schema::table('lab_parameters', function (Blueprint $table) {
                $table->dropColumn('updates_potency');
            });
        }
    }
};
