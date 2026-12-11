<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How much a customer may owe before their orders stop being confirmed.
     *
     * `credit_limit` null means no limit has been set, which leaves the party
     * exactly as it was before this existed. A new party is created with a
     * limit of zero — advance payment only — so credit is something granted
     * deliberately rather than the default. Existing parties keep null, or
     * the ERP would stop taking orders from everyone on the day this lands.
     *
     * A temporary limit stands in for the permanent one until its date
     * passes, for the season when a customer needs more room for a month.
     */
    public function up(): void
    {
        if (Schema::hasTable('parties') && ! Schema::hasColumn('parties', 'credit_limit')) {
            Schema::table('parties', function (Blueprint $table) {
                $table->decimal('credit_limit', 14, 2)->nullable()->after('is_active');
                $table->unsignedSmallInteger('credit_days')->nullable()->after('credit_limit');

                // warn: say so and let it through. block: stop it.
                $table->string('credit_policy', 10)->default('block')->after('credit_days');

                $table->decimal('temp_credit_limit', 14, 2)->nullable()->after('credit_policy');
                $table->date('temp_credit_expires_on')->nullable()->after('temp_credit_limit');

                $table->foreignId('credit_set_by')->nullable()->after('temp_credit_expires_on')
                    ->constrained('users')->nullOnDelete();
                $table->timestamp('credit_set_at')->nullable()->after('credit_set_by');
            });
        }

        if (! Schema::hasTable('credit_overrides')) {
            Schema::create('credit_overrides', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('party_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();

                // What the numbers were at the moment it was let through, so
                // the decision can be read back as it was made.
                $table->decimal('credit_limit', 14, 2)->nullable();
                $table->decimal('exposure_before', 14, 2);
                $table->decimal('order_amount', 14, 2);
                $table->string('reason', 500);

                $table->timestamps();
                $table->index(['company_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_overrides');

        if (Schema::hasTable('parties') && Schema::hasColumn('parties', 'credit_limit')) {
            Schema::table('parties', function (Blueprint $table) {
                $table->dropConstrainedForeignId('credit_set_by');
                $table->dropColumn([
                    'credit_limit', 'credit_days', 'credit_policy',
                    'temp_credit_limit', 'temp_credit_expires_on', 'credit_set_at',
                ]);
            });
        }
    }
};
