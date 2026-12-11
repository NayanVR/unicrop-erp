<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The same trap as the deferred foreign keys, one migration along: production
 * holds `bom_items` rows whose raw material was deleted before the key existed,
 * and MySQL would not put the new `on delete set null` key on while they were
 * there (errno 1452), so every migration behind it stayed blocked.
 *
 * Letting those pointers go is exactly what the new key does to such a row, so
 * the row, its quantity and its remembered name all stay.
 */
function materialNamesMigration(): object
{
    return require base_path('database/migrations/2026_12_04_000001_keep_material_names_on_history.php');
}

/**
 * Put the table back in the state production is in: the cascading key gone, so
 * a deleted material can leave a line behind.
 */
function dropMaterialKey(): void
{
    Schema::table('bom_items', function ($table) {
        $table->dropForeign(['raw_material_id']);
    });
}

function makeOrphanBomItem(?string $name = null): int
{
    $materialId = DB::table('raw_materials')->insertGetId([
        'name' => 'Folic Acid',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $bomId = DB::table('boms')->insertGetId([
        'name' => 'Test BOM',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $itemId = DB::table('bom_items')->insertGetId([
        'bom_id' => $bomId,
        'raw_material_id' => $materialId,
        'material_name' => $name,
        'qty_per_batch' => 7,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // The material goes, the line stays behind pointing at nothing — the state
    // a database that ran without the key ends up in.
    Schema::withoutForeignKeyConstraints(function () use ($materialId) {
        DB::table('raw_materials')->where('id', $materialId)->delete();
    });

    return $itemId;
}

test('a line whose material is gone survives the migration', function () {
    dropMaterialKey();
    $itemId = makeOrphanBomItem();

    materialNamesMigration()->up();

    $line = DB::table('bom_items')->find($itemId);

    expect($line)->not->toBeNull();
    expect($line->raw_material_id)->toBeNull();
    expect((float) $line->qty_per_batch)->toBe(7.0);

    // Not left blank: the screens read this to say "(deleted)".
    expect($line->material_name)->not->toBeNull();
});

test('a name already written down is kept, not overwritten', function () {
    dropMaterialKey();
    $itemId = makeOrphanBomItem('Folic Acid');

    materialNamesMigration()->up();

    expect(DB::table('bom_items')->find($itemId)->material_name)->toBe('Folic Acid');
});

test('it says how many lines it released', function () {
    dropMaterialKey();
    makeOrphanBomItem();
    makeOrphanBomItem();

    $said = [];
    Log::listen(function ($message) use (&$said) {
        $said[] = $message->message;
    });

    materialNamesMigration()->up();

    expect(collect($said)->first(fn ($m) => str_contains($m, 'bom_items')))
        ->toContain('Released 2 row(s)');
});

test('a database with no orphans is left alone', function () {
    $said = [];
    Log::listen(function ($message) use (&$said) {
        $said[] = $message->message;
    });

    materialNamesMigration()->up();

    expect(collect($said)->filter(fn ($m) => str_contains($m, 'Released'))->all())->toBe([]);
});
