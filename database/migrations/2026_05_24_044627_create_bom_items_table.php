<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('bom_items')) {
            return;
        }

        Schema::create('bom_items', function (Blueprint $table) {
            $table->id();
            // Added by 2026_12_01_000002: this file shares a timestamp with
            // create_boms_table and sorts ahead of it.
            $table->foreignId('bom_id')->index();
            $table->foreignId('raw_material_id')->constrained()->cascadeOnDelete();
            $table->decimal('qty_per_batch', 14, 3);
            $table->string('unit')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bom_items');
    }
};
