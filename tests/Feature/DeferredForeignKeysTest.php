<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Production ran for weeks before the deferred foreign keys existed, so it
 * holds `order_items` rows whose order was deleted. MySQL refuses to add the
 * constraint while one of those is there (errno 1452), and because that
 * migration failed every migration behind it was blocked. It must now count
 * the orphans, skip that one key, report it, and let the run continue.
 */
function deferredForeignKeyMigration(): object
{
    return require base_path('database/migrations/2026_12_01_000002_add_deferred_foreign_keys.php');
}

function dropDeferredOrderItemsKey(): void
{
    Schema::table('order_items', function ($table) {
        $table->dropForeign(['order_id']);
    });
}

function orderItemsHasOrderKey(): bool
{
    foreach (Schema::getForeignKeys('order_items') as $key) {
        if (($key['columns'] ?? []) === ['order_id']) {
            return true;
        }
    }

    return false;
}

/** @return array<int, string> */
function sayingsWhile(callable $work): array
{
    $said = [];
    Log::listen(function ($message) use (&$said) {
        $said[] = $message->message;
    });

    $work();

    return $said;
}

test('an orphan row makes it skip that key instead of failing the run', function () {
    dropDeferredOrderItemsKey();
    expect(orderItemsHasOrderKey())->toBeFalse();

    // A row pointing at an order that is not there.
    Schema::withoutForeignKeyConstraints(function () {
        DB::table('order_items')->insert([
            'order_id' => 999999,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $said = sayingsWhile(fn () => deferredForeignKeyMigration()->up());

    expect(collect($said)->first(fn ($m) => str_contains($m, 'order_items.order_id')))
        ->toContain('1 row(s)');

    // The constraint is left off that table rather than failing the run.
    expect(orderItemsHasOrderKey())->toBeFalse();
});

test('a clean table gets the key and nothing is reported', function () {
    dropDeferredOrderItemsKey();
    expect(orderItemsHasOrderKey())->toBeFalse();

    $said = sayingsWhile(fn () => deferredForeignKeyMigration()->up());

    expect(collect($said)->filter(fn ($m) => str_contains($m, 'Skipped the foreign key'))->all())->toBe([]);
    expect(orderItemsHasOrderKey())->toBeTrue();
});

test('re-running over existing keys changes nothing', function () {
    $said = sayingsWhile(fn () => deferredForeignKeyMigration()->up());

    expect($said)->toBe([]);
    expect(orderItemsHasOrderKey())->toBeTrue();
});

test('every migration that used to sit behind it has run', function () {
    // These are the ones production was missing while the deferred-key
    // migration kept failing.
    foreach (['deleted_records', 'ai_tokens', 'credit_overrides'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    expect(Schema::hasColumn('bom_items', 'material_name'))->toBeTrue();
    expect(Schema::hasColumn('parties', 'credit_limit'))->toBeTrue();
});
