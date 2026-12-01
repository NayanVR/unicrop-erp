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
        if (Schema::hasTable('order_items')) {
            return;
        }

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            // The constraint is added by 2026_12_01_000002 instead: this file
            // shares a timestamp with create_orders_table and sorts ahead of
            // it, so on an empty database `orders` does not exist yet.
            $table->foreignId('order_id')->index();
            $table->string('our_brand')->nullable();
            $table->string('party_brand')->nullable();
            $table->string('packing_size')->nullable();
            $table->decimal('quantity', 12, 2)->default(0);
            $table->decimal('rate', 12, 2)->default(0);
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('gst_percent', 5, 2)->default(0);
            $table->decimal('gst_amount', 12, 2)->default(0);
            $table->string('type')->nullable();
            $table->string('shape')->nullable();
            $table->string('cap_color')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
