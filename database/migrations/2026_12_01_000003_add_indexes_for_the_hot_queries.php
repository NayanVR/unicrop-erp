<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every scoped model carries a `where company_id = ?` from its global
     * scope, and each list then filters on status, activity or a date on top
     * of it. MySQL's own index on the foreign key covers the company alone,
     * so these pick up where that stops: the second column.
     *
     * Harmless at today's row counts; the point is that they are in place
     * before the counts make them matter.
     */
    private const INDEXES = [
        'orders' => [
            ['company_id', 'status'],
            ['company_id', 'order_date'],
            ['created_by', 'status'],
        ],
        'order_items' => [
            ['order_id', 'status'],
        ],
        'raw_materials' => [
            ['company_id', 'approval_status', 'is_active'],
            ['category'],
        ],
        'inventory_transactions' => [
            ['raw_material_id', 'created_at'],
        ],
        'parties' => [
            ['company_id', 'is_active'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($indexes as $columns) {
                if ($this->missingColumn($table, $columns) || $this->alreadyCovered($table, $columns)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                    $blueprint->index($columns);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($indexes as $columns) {
                if ($this->missingColumn($table, $columns)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                    $blueprint->dropIndex($columns);
                });
            }
        }
    }

    /** @param array<int, string> $columns */
    private function missingColumn(string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An index whose leading columns already match does the same work, so a
     * second one would only cost writes.
     *
     * @param  array<int, string>  $columns
     */
    private function alreadyCovered(string $table, array $columns): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            $existing = array_slice($index['columns'] ?? [], 0, count($columns));

            if ($existing === $columns) {
                return true;
            }
        }

        return false;
    }
};
