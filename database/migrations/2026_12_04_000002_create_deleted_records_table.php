<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The bin. Deleting something used to leave no trace at all — no way to
     * see what it was, who removed it, or when. Every delete now leaves a
     * record here, with the whole row kept so it can be read back and, for
     * the simple ones, put back.
     */
    public function up(): void
    {
        if (Schema::hasTable('deleted_records')) {
            return;
        }

        Schema::create('deleted_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();

            // The model class and the id it had, so a restore knows where it
            // belongs and a listing can group by kind.
            $table->string('model');
            $table->unsignedBigInteger('record_id');

            // What to call it on screen, and a line of detail under that.
            $table->string('label');
            $table->string('summary')->nullable();

            // The row as it stood, for reading back and for restoring.
            $table->json('data');
            $table->timestamp('restored_at')->nullable();

            $table->timestamps();
            $table->index(['company_id', 'model']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_records');
    }
};
