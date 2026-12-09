<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keys for an outside assistant — Open WebUI and the like — to act in the
     * ERP through its tools API.
     *
     * A key always stands for a real user, so everything that user may not do
     * the assistant may not do either: the company scope, the role and the
     * permissions all apply unchanged. `abilities` narrows it further, so a
     * key can be allowed to look things up without being allowed to write.
     *
     * Only the hash is kept. The key itself is shown once, when it is made.
     */
    public function up(): void
    {
        if (! Schema::hasTable('ai_tokens')) {
            Schema::create('ai_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

                $table->string('name');
                $table->string('token_hash', 64)->unique();
                $table->json('abilities');
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_used_at')->nullable();

                $table->timestamps();
                $table->index(['company_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('ai_requests')) {
            Schema::create('ai_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ai_token_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();

                // What was asked for, what came back, and whether it worked —
                // so there is a record of everything the assistant did.
                $table->string('action');
                $table->json('payload')->nullable();
                $table->unsignedSmallInteger('status');
                $table->string('result')->nullable();

                $table->timestamps();
                $table->index(['company_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_requests');
        Schema::dropIfExists('ai_tokens');
    }
};
