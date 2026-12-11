<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R&D: trials, what went into them, and what was seen.
 *
 * A trial is kept apart from the production recipes so that an experiment can
 * never be mistaken for something the factory should make. What it consumes is
 * real stock all the same, so the cost of trying is not invisible.
 *
 * A trial that works is promoted into a BOM, and the trial it came from stays
 * on file. A trial that fails stays too, with the reason — knowing what not to
 * do again is most of what R&D is worth.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rnd_trials')) {
            Schema::create('rnd_trials', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();

                $table->string('trial_number');
                $table->string('title');

                // What this trial is trying to find out.
                $table->text('objective')->nullable();

                // planned | running | completed | abandoned
                $table->string('status')->default('planned');

                // succeeded | failed | inconclusive — set at the end, and
                // kept separate from status: a trial can be finished and
                // still have failed, which is a result, not an error.
                $table->string('outcome')->nullable();
                $table->text('conclusion')->nullable();

                $table->decimal('batch_size', 16, 3)->nullable();
                $table->string('batch_unit')->nullable();

                $table->date('started_on')->nullable();
                $table->date('ended_on')->nullable();

                $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();

                // Set once the recipe has been taken into production.
                $table->foreignId('promoted_bom_id')->nullable()->constrained('boms')->nullOnDelete();
                $table->timestamp('promoted_at')->nullable();

                // Whether what it consumed has been taken out of stock, so a
                // trial cannot quietly be charged twice.
                $table->boolean('stock_consumed')->default(false);

                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status']);
                $table->index(['company_id', 'trial_number']);
            });
        }

        // The trial recipe. Deliberately not bom_items: an experiment is not
        // a bill of materials until somebody says it is.
        if (! Schema::hasTable('rnd_trial_items')) {
            Schema::create('rnd_trial_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rnd_trial_id')->constrained()->cascadeOnDelete();
                $table->foreignId('raw_material_id')->nullable()->constrained()->nullOnDelete();

                // Kept so the line still reads after the material is deleted.
                $table->string('material_name');

                $table->decimal('quantity', 16, 4)->default(0);
                $table->string('unit')->nullable();

                // What it cost at the time, so the trial's cost is not
                // rewritten by a later change in rates.
                $table->decimal('rate', 14, 4)->nullable();
                $table->decimal('amount', 16, 2)->nullable();

                $table->text('notes')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index('rnd_trial_id');
            });
        }

        // What was seen, as it was seen — dated, so the sequence is kept.
        if (! Schema::hasTable('rnd_observations')) {
            Schema::create('rnd_observations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rnd_trial_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

                $table->timestamp('observed_at')->nullable();
                $table->text('note');

                $table->string('file')->nullable();
                $table->string('file_name')->nullable();

                $table->timestamps();

                $table->index('rnd_trial_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['rnd_observations', 'rnd_trial_items', 'rnd_trials'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
