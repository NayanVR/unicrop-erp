<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deleting a material took its history with it: every one of these tables
     * cascaded, so a BOM quietly lost an ingredient and the stock ledger lost
     * the movements. Where the row did survive, the screen could only call it
     * "Material #9".
     *
     * Each row now keeps the material's name, and the key is released rather
     * than cascading, so the record stays readable: "Folic Acid (deleted)".
     */
    private const TABLES = [
        'bom_items',
        'filling_recipe_items',
        'inventory_transactions',
        'inventory_reorders',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (! Schema::hasColumn($table, 'material_name')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('material_name')->nullable()->after('raw_material_id');
                });
            }

            // Everything already on file gets the name it has today.
            DB::table($table)
                ->whereNull('material_name')
                ->whereNotNull('raw_material_id')
                ->update([
                    'material_name' => DB::raw(
                        '(select name from raw_materials where raw_materials.id = '.$table.'.raw_material_id)'
                    ),
                ]);

            $this->releaseMaterialKey($table);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'material_name')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('material_name');
                });
            }
        }
    }

    /**
     * Swap the cascading key for one that simply lets go, leaving the row and
     * its remembered name behind.
     */
    private function releaseMaterialKey(string $table): void
    {
        $existing = collect(Schema::getForeignKeys($table))
            ->first(fn ($key) => ($key['columns'] ?? []) === ['raw_material_id']);

        if ($existing && ($existing['on_delete'] ?? null) === 'set null') {
            return;
        }

        if ($existing) {
            // By column, not by name: SQLite cannot drop a key by its name,
            // and these were all created with the conventional one.
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['raw_material_id']);
            });
        }

        Schema::table($table, function (Blueprint $blueprint) {
            $blueprint->unsignedBigInteger('raw_material_id')->nullable()->change();
        });

        Schema::table($table, function (Blueprint $blueprint) {
            $blueprint->foreign('raw_material_id')
                ->references('id')->on('raw_materials')
                ->nullOnDelete();
        });
    }
};
