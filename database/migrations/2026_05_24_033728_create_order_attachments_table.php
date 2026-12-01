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
        if (!Schema::hasTable('order_attachments')) {
            Schema::create('order_attachments', function (Blueprint $table) {
                $table->id();
                // The constraint is added by 2026_12_01_000002 instead: this file
                // shares a timestamp with create_orders_table and sorts ahead of
                // it, so on an empty database `orders` does not exist yet.
                $table->foreignId('order_id')->index();
                $table->string('original_name');
                $table->string('path');
                $table->string('mime_type');
                $table->unsignedBigInteger('size');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_attachments');
    }
};
