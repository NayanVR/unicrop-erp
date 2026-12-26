<?php

use App\Http\Controllers\AiSchemaController;
use App\Http\Controllers\AiToolController;
use Illuminate\Support\Facades\Route;

/**
 * Tools for an outside assistant — Open WebUI and anything else that speaks
 * OpenAPI. Every route carries a key that stands for a real ERP user, so the
 * company scope and that user's permissions apply unchanged; `ai.token:<x>`
 * narrows it to what the key itself was allowed.
 *
 * Throttled per key, so a model stuck in a loop cannot hammer the database.
 */
Route::middleware('throttle:60,1')->group(function () {
    Route::middleware('ai.token')->get('openapi.json', AiSchemaController::class)->name('ai.schema');

    Route::middleware('ai.token:read')->group(function () {
        Route::get('products', [AiToolController::class, 'products'])->name('ai.products');
        Route::get('parties', [AiToolController::class, 'parties'])->name('ai.parties');
        Route::get('stock', [AiToolController::class, 'stock'])->name('ai.stock');
        Route::get('orders/{number}', [AiToolController::class, 'order'])->name('ai.order');
    });

    Route::middleware('ai.token:orders.create')
        ->post('orders', [AiToolController::class, 'createOrder'])->name('ai.orders.create');

    // A customer from the CRM. Same rules as the spreadsheet import.
    Route::middleware('ai.token:parties.create')
        ->post('customers', [AiToolController::class, 'upsertCustomer'])->name('ai.customers.create');

    Route::middleware('ai.token:bills.create')
        ->post('purchase-bills', [AiToolController::class, 'createPurchaseBill'])->name('ai.bills.create');
});
