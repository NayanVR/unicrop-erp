<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
     *
     * A database that ran for a while before the constraints existed can hold
     * rows whose parent is already gone — an `order_items` row whose order was
     * deleted. MySQL refuses to add the constraint while one of those is there
     * (errno 1452) and the whole migration run stops behind it, which is worse
     * than the missing constraint. So each table is counted first and skipped
     * on its own if it has orphans: the other constraints still go on, the
     * count is reported, and no business data is deleted here.
     */
    public function up(): void
    {
        $deferred = [
            'order_items'       => ['order_id', 'orders'],
            'order_attachments' => ['order_id', 'orders'],
            'bom_items'         => ['bom_id', 'boms'],
        ];

        foreach ($deferred as $table => [$column, $references]) {
            if (! Schema::hasTable($table) || ! Schema::hasTable($references) || $this->hasForeignKey($table, $column)) {
                continue;
            }

            $orphans = $this->orphanCount($table, $column, $references);

            if ($orphans > 0) {
                $this->say(
                    "Skipped the foreign key on {$table}.{$column}: {$orphans} row(s) point at a "
                    ."{$references} record that no longer exists. Clean those rows up and re-run this "
                    .'migration to add the constraint.'
                );

                continue;
            }

            try {
                Schema::table($table, function (Blueprint $blueprint) use ($column, $references) {
                    $blueprint->foreign($column)->references('id')->on($references)->cascadeOnDelete();
                });
            } catch (\Throwable $e) {
                // Never let this one constraint hold back every migration behind it.
                $this->say("Could not add the foreign key on {$table}.{$column}: ".$e->getMessage());
            }
        }
    }

    public function down(): void
    {
        // Left in place: the columns are meaningless without the orders they
        // point at, and dropping the constraint buys nothing.
    }

    /**
     * Rows whose parent is gone. A NULL column points at nothing and is fine.
     */
    private function orphanCount(string $table, string $column, string $references): int
    {
        return (int) DB::table($table)
            ->leftJoin($references, "{$references}.id", '=', "{$table}.{$column}")
            ->whereNotNull("{$table}.{$column}")
            ->whereNull("{$references}.id")
            ->count();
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

    /**
     * Say it where whoever started the migration will see it — the console, or
     * the buffer behind the "Run them now" button — and in the log either way.
     */
    private function say(string $message): void
    {
        Log::warning($message);

        try {
            $migrator = app('migrator');
            $output = \Closure::bind(fn () => $this->output, $migrator, $migrator)();
            $output?->writeln('  <comment>'.$message.'</comment>');
        } catch (\Throwable) {
            // The message is in the log; never fail the migration over printing.
        }
    }
};
