<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
        // Rebuilding a large table takes longer than the image's 60-second
        // default, and being cut off mid-run leaves the rest unapplied.
        set_time_limit(0);

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (! Schema::hasColumn($table, 'material_name')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('material_name')->nullable()->after('raw_material_id');
                });
            }

            $this->backfillNames($table);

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
     * Everything already on file gets the name it has today.
     *
     * Joined rather than looked up per row: the stock ledger runs to hundreds
     * of thousands of rows, and a correlated subquery over it takes long
     * enough to run the deploy out of time.
     */
    private function backfillNames(string $table): void
    {
        $lastId = 0;

        // A few thousand rows at a time. The stock ledger runs to hundreds of
        // thousands, and one statement over all of them holds a lock on a
        // table the live site is still writing to.
        do {
            $ids = DB::table($table)
                ->whereNull('material_name')
                ->whereNotNull('raw_material_id')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(5000)
                ->pluck('id');

            if ($ids->isEmpty()) {
                return;
            }

            $lastId = $ids->last();

            DB::table($table)
                ->whereIn('id', $ids)
                ->update([
                    'material_name' => DB::raw(
                        '(select name from raw_materials where raw_materials.id = '.$table.'.raw_material_id)'
                    ),
                ]);
        } while (true);
    }

    /**
     * Rows pointing at a material that is already gone.
     *
     * These are from before the key existed, or from a run where it was
     * dropped. MySQL will not put the new key on while one of them is there
     * (errno 1452) and the whole migration run stops behind it. Letting the
     * pointer go is exactly what `on delete set null` would have done to these
     * rows had the key been there, so nothing is lost that the key would have
     * kept — and the row itself, with its name and its numbers, stays.
     *
     * The name cannot be looked up for these: the material record is gone. So
     * the row is marked as a deleted material rather than left blank, which is
     * what the screens read to say "(deleted)".
     */
    private function releaseOrphans(string $table): void
    {
        // Grouped by the material they point at: there are only ever a handful
        // of deleted materials, however many rows mention them.
        $missingIds = DB::table($table)
            ->leftJoin('raw_materials', 'raw_materials.id', '=', $table.'.raw_material_id')
            ->whereNotNull($table.'.raw_material_id')
            ->whereNull('raw_materials.id')
            ->distinct()
            ->pluck($table.'.raw_material_id');

        if ($missingIds->isEmpty()) {
            return;
        }

        $released = 0;

        foreach ($missingIds as $materialId) {
            // Written one statement at a time so it stays the same on MySQL
            // and SQLite, without a driver-specific string concatenation.
            DB::table($table)
                ->where('raw_material_id', $materialId)
                ->whereNull('material_name')
                ->update(['material_name' => 'Material #'.$materialId]);

            $released += DB::table($table)
                ->where('raw_material_id', $materialId)
                ->update(['raw_material_id' => null]);
        }

        Log::warning(
            "Released {$released} row(s) in {$table} that pointed at a raw material which no longer "
            .'exists. The rows are kept and now read as a deleted material.'
        );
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

        // Only once the column can hold a null, and before the new key goes on.
        $this->releaseOrphans($table);

        Schema::table($table, function (Blueprint $blueprint) {
            $blueprint->foreign('raw_material_id')
                ->references('id')->on('raw_materials')
                ->nullOnDelete();
        });
    }
};
