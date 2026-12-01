<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `create_order_items_table`, `create_order_attachments_table` and
     * `create_bom_items_table` each share a timestamp with the table they
     * point at and sort ahead of it, so on an
     * empty database their foreign keys pointed at a table that did not exist
     * yet and the whole migration run stopped. Those files now create the
     * column without the constraint, and it is added here, once every table
     * is in place.
     *
     * On a database where the constraints already exist nothing is added.
     */
    public function up(): void
    {
        $deferred = [
            'order_items'       => ['order_id', 'orders'],
            'order_attachments' => ['order_id', 'orders'],
            'bom_items'         => ['bom_id', 'boms'],
        ];

        foreach ($deferred as $table => [$column, $references]) {
            if (! Schema::hasTable($table) || $this->hasForeignKey($table, $column)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column, $references) {
                $blueprint->foreign($column)->references('id')->on($references)->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Left in place: the columns are meaningless without the orders they
        // point at, and dropping the constraint buys nothing.
    }

    private function hasForeignKey(string $table, string $column): bool
    {
        foreach (Schema::getForeignKeys($table) as $key) {
            if (($key['columns'] ?? []) === [$column]) {
                return true;
            }
        }

        return false;
    }
};
