<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The lab's spine: batch → sample → test → result.
 *
 * A batch is a quantity of one thing made or received at one time: a drum of
 * technical that arrived on a bill, a production run, a filling run, a trial
 * from R&D. Samples are drawn from it. A test is one examination of a sample,
 * judged against the specification, and it carries its own findings.
 *
 * A test can come from three places, and keeping them apart is the point:
 *   in_house    — we tested it ourselves
 *   third_party — we sent the sample out to an outside laboratory
 *   vendor_coa  — the supplier's own certificate, which is a claim, not a
 *                 finding of ours
 *
 * All three land in the same results table, so what the supplier declared can
 * be set beside what the lab actually found.
 */
return new class extends Migration
{
    public function up(): void
    {
        // What can be measured at all: pH, assay, moisture, density.
        if (! Schema::hasTable('lab_parameters')) {
            Schema::create('lab_parameters', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
                $table->string('name');
                $table->string('unit')->nullable();

                // "IS 6940:1982", "Gas chromatography" — how it is measured.
                $table->string('method')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['company_id', 'is_active']);
            });
        }

        // What a given material or product must come out at. Kept as its own
        // record rather than columns on the material so that the limits a
        // batch was judged against stay readable after the spec is revised.
        if (! Schema::hasTable('lab_specs')) {
            Schema::create('lab_specs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();

                // What it is a specification for: a raw material, a finished
                // good, a product. Left loose so one table serves all three.
                $table->string('subject_type');
                $table->unsignedBigInteger('subject_id');

                // Kept so the spec still reads properly if the material goes.
                $table->string('subject_name');

                $table->string('name')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['company_id', 'subject_type', 'subject_id'], 'lab_specs_subject_index');
            });
        }

        if (! Schema::hasTable('lab_spec_limits')) {
            Schema::create('lab_spec_limits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lab_spec_id')->constrained()->cascadeOnDelete();
                $table->foreignId('lab_parameter_id')->nullable()->constrained()->nullOnDelete();

                // The parameter's name as it stood, so a limit still reads
                // after the parameter itself is deleted.
                $table->string('parameter_name');
                $table->string('unit')->nullable();

                $table->decimal('min_value', 16, 4)->nullable();
                $table->decimal('max_value', 16, 4)->nullable();
                $table->decimal('target_value', 16, 4)->nullable();

                // Some parameters fail the batch on their own; others are
                // recorded but do not.
                $table->boolean('is_critical')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index('lab_spec_id');
            });
        }

        // A quantity of one thing, made or received at one time.
        if (! Schema::hasTable('lab_batches')) {
            Schema::create('lab_batches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();

                $table->string('batch_number');

                // Where the batch came from: a purchase bill line, a
                // production run, a filling run, an R&D trial. Nullable for a
                // batch entered by hand.
                $table->string('source_type')->nullable();
                $table->unsignedBigInteger('source_id')->nullable();

                // What the batch is of, and what to call it afterwards.
                $table->string('subject_type')->nullable();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->string('subject_name');

                $table->decimal('quantity', 16, 3)->nullable();
                $table->string('unit')->nullable();
                $table->date('manufactured_on')->nullable();
                $table->date('expires_on')->nullable();

                // Who it came from, for incoming material.
                $table->string('vendor_name')->nullable();

                // quarantine → released | rejected | hold. A batch starts in
                // quarantine: present, counted, but not yet cleared for use.
                $table->string('status')->default('quarantine');
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->text('decision_note')->nullable();

                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['company_id', 'status']);
                $table->index(['company_id', 'batch_number']);
                $table->index(['source_type', 'source_id']);
                $table->index(['subject_type', 'subject_id']);
            });
        }

        // What was drawn from the batch to test.
        if (! Schema::hasTable('lab_samples')) {
            Schema::create('lab_samples', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('lab_batch_id')->constrained()->cascadeOnDelete();

                $table->string('sample_code');

                // routine | retest | stability | rnd | complaint | retention
                $table->string('purpose')->default('routine');

                $table->decimal('quantity', 16, 3)->nullable();
                $table->string('unit')->nullable();

                // Where the sample itself is kept, so it can be found again.
                $table->string('location')->nullable();

                $table->foreignId('drawn_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('drawn_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'sample_code']);
                $table->index('lab_batch_id');
            });
        }

        // One examination, from one of the three places.
        if (! Schema::hasTable('lab_tests')) {
            Schema::create('lab_tests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('lab_batch_id')->constrained()->cascadeOnDelete();

                // A vendor's certificate has no sample of ours behind it.
                $table->foreignId('lab_sample_id')->nullable()->constrained()->nullOnDelete();

                // in_house | third_party | vendor_coa
                $table->string('origin')->default('in_house');

                // The specification it was judged against, and its name kept
                // alongside so the judgement stays readable.
                $table->foreignId('lab_spec_id')->nullable()->constrained()->nullOnDelete();

                // For an outside laboratory, and for a vendor's certificate:
                // who issued it, when it went and came back, their reference,
                // what it cost, and the document itself.
                $table->string('lab_name')->nullable();
                $table->string('reference_no')->nullable();
                $table->date('sent_on')->nullable();
                $table->date('received_on')->nullable();
                $table->decimal('cost', 12, 2)->nullable();
                $table->string('report_file')->nullable();
                $table->string('report_name')->nullable();

                // pending | in_progress | completed | cancelled
                $table->string('status')->default('pending');

                // pass | fail | not_judged — set once the findings are in.
                $table->string('verdict')->nullable();

                $table->foreignId('tested_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('completed_at')->nullable();
                $table->text('remarks')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status']);
                $table->index(['company_id', 'origin']);
                $table->index('lab_batch_id');
            });
        }

        // One finding: what this parameter came out at, and whether that is
        // inside the limits that applied at the time.
        if (! Schema::hasTable('lab_test_results')) {
            Schema::create('lab_test_results', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lab_test_id')->constrained()->cascadeOnDelete();
                $table->foreignId('lab_parameter_id')->nullable()->constrained()->nullOnDelete();
                $table->string('parameter_name');
                $table->string('unit')->nullable();

                // Numbers are compared; the text is what gets printed, so a
                // reading like "Clear, pale yellow" has somewhere to live.
                $table->decimal('value_number', 16, 4)->nullable();
                $table->string('value_text')->nullable();

                // The limits as they stood when this was judged, copied rather
                // than looked up, so revising the spec never rewrites history.
                $table->decimal('min_value', 16, 4)->nullable();
                $table->decimal('max_value', 16, 4)->nullable();
                $table->boolean('is_critical')->default(false);

                // pass | fail | not_judged
                $table->string('verdict')->default('not_judged');

                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index('lab_test_id');
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'lab_test_results',
            'lab_tests',
            'lab_samples',
            'lab_batches',
            'lab_spec_limits',
            'lab_specs',
            'lab_parameters',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
