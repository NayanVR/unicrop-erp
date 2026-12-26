<?php

use App\Http\Controllers\AssetController;
use App\Http\Controllers\BomController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\BomRecipeController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GodownController;
use App\Http\Controllers\DesignController;
use App\Http\Controllers\FactoryController;
use App\Http\Controllers\FillingController;
use App\Http\Controllers\FinishedGoodsController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PartyController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductPhotoController;
use App\Http\Controllers\PurchaseBillController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UnitTransferController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
})->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('companies/switch', [CompanyController::class, 'switch'])->name('companies.switch');
    Route::get('product-photos/{photo}/image', [ProductPhotoController::class, 'show'])->name('product-photos.show');
    // A PAN card is identity paperwork, not a product photo: only the people
    // who look after parties may pull one.
    Route::get('parties/{party}/pan-card', [PartyController::class, 'showPanCard'])
        ->middleware('role:parties.manage')
        ->name('parties.pan-card');

    Route::middleware(['role:users.manage'])->group(function () {
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::post('users/{user}/force-logout', [UserController::class, 'forceLogout'])->name('users.force-logout');

        Route::get('companies', [CompanyController::class, 'index'])->name('companies.index');
        Route::post('companies', [CompanyController::class, 'store'])->name('companies.store');
        Route::patch('companies/{company}', [CompanyController::class, 'update'])->name('companies.update');
        Route::delete('companies/{company}', [CompanyController::class, 'destroy'])->name('companies.destroy');

        Route::get('policies', [PolicyController::class, 'index'])->name('policies.index');
        Route::post('policies', [PolicyController::class, 'store'])->name('policies.store');
        Route::patch('policies/{policy}', [PolicyController::class, 'update'])->name('policies.update');
        Route::delete('policies/{policy}', [PolicyController::class, 'destroy'])->name('policies.destroy');
    });

    // Orders list — controller filters by role; sales see confirmed/dispatched only
    Route::middleware(['role:orders.view'])->group(function () {
        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        // Factory has no orders.view permission, so allow its own instead
        Route::get('transport-report', [\App\Http\Controllers\TransportReportController::class, 'index'])
            ->withoutMiddleware('role:orders.view')
            ->middleware('role:orders.view,factory.manage')
            ->name('transport-report.index');
    });

    // Order print/PDF — also needed by factory for production orders
    Route::middleware(['role:orders.print'])->group(function () {
        Route::get('orders/{order}/print', [OrderController::class, 'print'])->name('orders.print');
    });

    // Order documents — anyone who may see orders can pull an invoice or an
    // e-way bill; the handler keeps PAN and Aadhaar to the accounts side.
    Route::get('orders/{order}/documents/{attachment}', [OrderController::class, 'downloadDocument'])
        ->middleware('role:orders.view,orders.print')
        ->name('orders.documents.show');

    // Order documents — upload / delete / eway flag restricted to accountant and admin
    Route::middleware(['role:orders.documents.manage'])->group(function () {
        Route::post('orders/{order}/documents', [OrderController::class, 'uploadDocument'])->name('orders.documents.store');
        Route::delete('orders/{order}/documents/{attachment}', [OrderController::class, 'deleteDocument'])->name('orders.documents.destroy');
        Route::post('orders/{order}/eway-not-required', [OrderController::class, 'setEwayNotRequired'])->name('orders.eway-not-required');
        Route::post('orders/{order}/payments/{payment}/tally-entry', [OrderController::class, 'markPaymentTallyEntry'])->name('orders.payments.tally-entry');
    });

    Route::middleware(['role:orders.edit'])->group(function () {
        Route::get('orders/create', [OrderController::class, 'create'])->name('orders.create');
        Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
        Route::get('orders/{order}/edit', [OrderController::class, 'edit'])->name('orders.edit');
        Route::patch('orders/{order}', [OrderController::class, 'update'])->name('orders.update');
    });

    Route::middleware(['role:orders.process'])->group(function () {
        Route::delete('orders/{order}', [OrderController::class, 'destroy'])->name('orders.destroy');
        Route::post('orders/{order}/restore', [OrderController::class, 'restore'])->name('orders.restore');
        Route::post('orders/{order}/confirm', [OrderController::class, 'confirm'])->name('orders.confirm');
        Route::post('orders/{order}/payments', [OrderController::class, 'storePayment'])->name('orders.payments.store');
        Route::delete('orders/{order}/payments/{payment}', [OrderController::class, 'destroyPayment'])->name('orders.payments.destroy');
        Route::post('orders/{order}/send-to-design', [OrderController::class, 'sendToDesign'])->name('orders.send-to-design');
        Route::post('orders/{order}/label-print', [FactoryController::class, 'recordLabelPrint'])->name('orders.label-print');
        Route::post('erp/settings/transports', [SettingsController::class, 'storeTransport'])->name('settings.transports.store');
        Route::delete('erp/settings/transports/{transport}', [SettingsController::class, 'destroyTransport'])->name('settings.transports.destroy');
    });

    Route::middleware(['role:factory.manage'])->group(function () {
        Route::post('orders/{order}/approve-urgent', [OrderController::class, 'approveUrgent'])->name('orders.approve-urgent');
        Route::post('orders/{order}/reject-urgent', [OrderController::class, 'rejectUrgent'])->name('orders.reject-urgent');

        Route::get('factory', [FactoryController::class, 'index'])->name('factory.index');
        Route::get('filling', [FillingController::class, 'index'])->name('filling.index');
        Route::post('filling', [FillingController::class, 'store'])->name('filling.store');
        Route::delete('filling/runs/{run}', [FillingController::class, 'destroyRun'])->name('filling.runs.destroy');
        Route::patch('filling/{recipe}', [FillingController::class, 'update'])->name('filling.update');
        Route::delete('filling/{recipe}', [FillingController::class, 'destroy'])->name('filling.destroy');
        Route::post('filling/{recipe}/run', [FillingController::class, 'runFilling'])->name('filling.run');
        Route::post('factory/items/{item}/advance', [FactoryController::class, 'advanceStage'])->name('factory.items.advance');
        Route::post('factory/items/{item}/revert', [FactoryController::class, 'revertStage'])->name('factory.items.revert');
        Route::post('factory/items/{item}/set-stage', [FactoryController::class, 'setStage'])->name('factory.items.set-stage');
        Route::post('factory/items/{item}/labels', [FactoryController::class, 'recordLabels'])->name('factory.items.labels');
        Route::patch('factory/items/{item}', [FactoryController::class, 'updateItem'])->name('factory.items.update');
        Route::post('factory/orders/{order}/notes', [FactoryController::class, 'saveNotes'])->name('factory.orders.notes');
        Route::post('factory/orders/{order}/dispatch', [FactoryController::class, 'dispatchOrder'])->name('factory.orders.dispatch');
        Route::post('factory/orders/{order}/label-print', [FactoryController::class, 'recordLabelPrint'])->name('factory.orders.label-print');

        // Inventory — factory + admin only
        Route::delete('inventory/materials/{material}', [InventoryController::class, 'destroyMaterial'])->name('inventory.materials.destroy');
        Route::post('inventory/reorders', [InventoryController::class, 'storeReorder'])->name('inventory.reorders.store');
        Route::post('inventory/reorders/{reorder}/receive', [InventoryController::class, 'receiveReorder'])->name('inventory.reorders.receive');
        Route::delete('inventory/reorders/{reorder}', [InventoryController::class, 'destroyReorder'])->name('inventory.reorders.destroy');
        Route::post('inventory/categories', [InventoryController::class, 'storeCategory'])->name('inventory.categories.store');
        Route::patch('inventory/categories/{category}', [InventoryController::class, 'updateCategory'])->name('inventory.categories.update');
        Route::post('inventory/godowns', [GodownController::class, 'store'])->name('inventory.godowns.store');
        Route::patch('inventory/godowns/{godown}', [GodownController::class, 'update'])->name('inventory.godowns.update');
        Route::delete('inventory/godowns/{godown}', [GodownController::class, 'destroy'])->name('inventory.godowns.destroy');
        Route::post('inventory/godowns/{godown}/set-default', [GodownController::class, 'setDefault'])->name('inventory.godowns.set-default');
        Route::delete('inventory/categories/{category}', [InventoryController::class, 'destroyCategory'])->name('inventory.categories.destroy');

        Route::get('bom', [BomController::class, 'index'])->name('bom.index');

        Route::post('bom', [BomController::class, 'store'])->name('bom.store');
        Route::patch('bom/{bom}', [BomController::class, 'update'])->name('bom.update');
        Route::post('bom/{bom}/run', [BomController::class, 'runProduction'])->name('bom.run');
        Route::delete('bom/{bom}', [BomController::class, 'destroy'])->name('bom.destroy');
        Route::delete('bom/runs/{run}', [BomController::class, 'destroyRun'])->name('bom.runs.destroy');
        Route::patch('bom-category/rename', [BomController::class, 'renameCategory'])->name('bom.category.rename');
        Route::delete('bom-category/delete', [BomController::class, 'deleteCategory'])->name('bom.category.delete');
    });

    // Inventory — view: admin, factory, accountant, sales
    Route::middleware(['role:inventory.view'])->group(function () {
        Route::get('inventory', [InventoryController::class, 'index'])->name('inventory.index');

        // Adding or deducting stock is open to admins, the factory, and anyone
        // an admin has granted the permission — the controller does the check.
        Route::post('inventory/materials/{material}/transactions', [InventoryController::class, 'addTransaction'])->name('inventory.materials.transactions');
    });

    // Inventory — edit material + bill entry: factory, accountant, and admin
    Route::middleware(['role:inventory.edit'])->group(function () {
        Route::post('inventory/materials', [InventoryController::class, 'storeMaterial'])->name('inventory.materials.store');
        Route::post('inventory/materials/bulk-tax', [InventoryController::class, 'bulkTax'])->name('inventory.materials.bulk-tax');
        Route::patch('inventory/materials/{material}', [InventoryController::class, 'updateMaterial'])->name('inventory.materials.update');
        Route::post('inventory/purchase-bills', [InventoryController::class, 'storePurchaseBill'])->name('inventory.purchase-bills.store');
        Route::delete('inventory/purchase-bills/{bill}', [InventoryController::class, 'destroyPurchaseBill'])->name('inventory.purchase-bills.destroy');
        Route::post('inventory/reorders/{reorder}/receive-with-bill', [InventoryController::class, 'receiveWithBill'])->name('inventory.reorders.receive-with-bill');
    });

    Route::middleware(['role:admin.settings'])->group(function () {
        Route::post('inventory/materials/{material}/approve', [InventoryController::class, 'approveMaterial'])->name('inventory.materials.approve');
        Route::post('inventory/materials/{material}/reject', [InventoryController::class, 'rejectMaterial'])->name('inventory.materials.reject');

        Route::get('reports/profit-loss', [\App\Http\Controllers\ReportController::class, 'profitLoss'])->name('reports.profit-loss');

        Route::get('erp/settings', [SettingsController::class, 'index'])->name('settings.index');

        Route::patch('erp/settings/transports/{transport}', [SettingsController::class, 'updateTransport'])->name('settings.transports.update');
        Route::post('erp/settings/alert', [SettingsController::class, 'updateAlertSettings'])->name('settings.alert.update');
        Route::post('erp/settings/alert/test', [SettingsController::class, 'testAlert'])->name('settings.alert.test');

        Route::post('erp/settings/reminder', [SettingsController::class, 'updateReminderSettings'])->name('settings.reminder.update');
        Route::post('erp/settings/reminder/test', [SettingsController::class, 'testReminder'])->name('settings.reminder.test');

        Route::post('erp/settings/packing-sizes', [SettingsController::class, 'storePackingSize'])->name('settings.packing-sizes.store');
        Route::patch('erp/settings/packing-sizes/{packingSize}', [SettingsController::class, 'updatePackingSize'])->name('settings.packing-sizes.update');
        Route::delete('erp/settings/packing-sizes/{packingSize}', [SettingsController::class, 'destroyPackingSize'])->name('settings.packing-sizes.destroy');

        Route::post('erp/settings/bank-accounts', [SettingsController::class, 'storeBankAccount'])->name('settings.bank-accounts.store');
        Route::patch('erp/settings/bank-accounts/{bankAccount}', [SettingsController::class, 'updateBankAccount'])->name('settings.bank-accounts.update');
        Route::delete('erp/settings/bank-accounts/{bankAccount}', [SettingsController::class, 'destroyBankAccount'])->name('settings.bank-accounts.destroy');
        Route::patch('erp/settings/bank-accounts/{bankAccount}/set-default', [SettingsController::class, 'setDefaultBankAccount'])->name('settings.bank-accounts.set-default');

        Route::get('purchase-bills', [PurchaseBillController::class, 'index'])->name('purchase-bills.index');
        Route::post('purchase-bills', [PurchaseBillController::class, 'store'])->name('purchase-bills.store');
        Route::patch('purchase-bills/{bill}', [PurchaseBillController::class, 'update'])->name('purchase-bills.update');
        Route::delete('purchase-bills/{bill}', [PurchaseBillController::class, 'destroy'])->name('purchase-bills.destroy');
    });

    Route::middleware(['role:rate-calculator.view'])->group(function () {
        Route::get('rate-calculator', [\App\Http\Controllers\RateCalculatorController::class, 'index'])->name('rate-calculator.index');
        Route::post('rate-calculator/other-cost', [\App\Http\Controllers\RateCalculatorController::class, 'saveOtherCost'])
            ->middleware('role:admin.settings')
            ->name('rate-calculator.other-cost');
    });

    Route::middleware(['role:price-list.view'])->group(function () {
        Route::get('price-list', [\App\Http\Controllers\PriceListController::class, 'index'])->name('price-list.index');
        Route::get('price-list/pdf', [\App\Http\Controllers\PriceListController::class, 'download'])->name('price-list.pdf');
        // Maintaining the list is an admin job; sales only reads and prints it.
        Route::middleware('role:admin.settings')->group(function () {
            Route::post('price-list/items', [\App\Http\Controllers\PriceListController::class, 'store'])->name('price-list.store');
            Route::patch('price-list/items/{priceListItem}', [\App\Http\Controllers\PriceListController::class, 'update'])->name('price-list.update');
            Route::delete('price-list/items/{priceListItem}', [\App\Http\Controllers\PriceListController::class, 'destroy'])->name('price-list.destroy');
            Route::post('price-list/import', [\App\Http\Controllers\PriceListController::class, 'import'])->name('price-list.import');
            Route::post('price-list/settings', [\App\Http\Controllers\PriceListController::class, 'updateSettings'])->name('price-list.settings');
        });
    });

    // Applying database updates from the admin's own screen, for when
    // nobody has shell access to the container.
    Route::middleware(['role:admin.settings', 'throttle:6,1'])
        ->post('system/migrate', [\App\Http\Controllers\SystemController::class, 'migrate'])
        ->name('system.migrate');

    // Keys for an outside assistant, and what it has been doing.
    Route::middleware(['role:admin.settings'])->group(function () {
        Route::get('ai-access', [\App\Http\Controllers\AiAccessController::class, 'index'])->name('ai-access.index');
        Route::post('ai-access', [\App\Http\Controllers\AiAccessController::class, 'store'])->name('ai-access.store');
        Route::patch('ai-access/{aiToken}', [\App\Http\Controllers\AiAccessController::class, 'update'])->name('ai-access.update');
        Route::delete('ai-access/{aiToken}', [\App\Http\Controllers\AiAccessController::class, 'destroy'])->name('ai-access.destroy');
    });

    // The lab: what can be measured, and what each thing must come out at.
    Route::middleware(['role:lab.view'])->group(function () {
        Route::get('lab/parameters', [\App\Http\Controllers\LabParameterController::class, 'index'])->name('lab.parameters.index');
        Route::get('lab/specs', [\App\Http\Controllers\LabSpecController::class, 'index'])->name('lab.specs.index');

        Route::get('lab/batches', [\App\Http\Controllers\LabBatchController::class, 'index'])->name('lab.batches.index');
        Route::get('lab/tests/{test}/report', [\App\Http\Controllers\LabTestController::class, 'report'])->name('lab.tests.report');

        Route::middleware('role:lab.manage')->group(function () {
            Route::post('lab/batches', [\App\Http\Controllers\LabBatchController::class, 'store'])->name('lab.batches.store');
            Route::post('lab/batches/incoming', [\App\Http\Controllers\LabBatchController::class, 'storeIncoming'])->name('lab.batches.incoming');
            Route::patch('lab/batches/{batch}', [\App\Http\Controllers\LabBatchController::class, 'update'])->name('lab.batches.update');
            Route::delete('lab/batches/{batch}', [\App\Http\Controllers\LabBatchController::class, 'destroy'])->name('lab.batches.destroy');

            Route::post('lab/batches/{batch}/samples', [\App\Http\Controllers\LabTestController::class, 'storeSample'])->name('lab.samples.store');
            Route::delete('lab/samples/{sample}', [\App\Http\Controllers\LabTestController::class, 'destroySample'])->name('lab.samples.destroy');

            Route::post('lab/batches/{batch}/tests', [\App\Http\Controllers\LabTestController::class, 'store'])->name('lab.tests.store');
            Route::post('lab/batches/{batch}/vendor-coa', [\App\Http\Controllers\LabTestController::class, 'storeVendorCoa'])->name('lab.tests.vendor-coa');
            Route::post('lab/batches/{batch}/third-party', [\App\Http\Controllers\LabTestController::class, 'storeThirdParty'])->name('lab.tests.third-party');
            Route::post('lab/tests/{test}/report', [\App\Http\Controllers\LabTestController::class, 'uploadReport'])->name('lab.tests.report.upload');
            Route::patch('lab/tests/{test}', [\App\Http\Controllers\LabTestController::class, 'update'])->name('lab.tests.update');
            Route::post('lab/tests/{test}/readings', [\App\Http\Controllers\LabTestController::class, 'addReading'])->name('lab.tests.readings');
            Route::delete('lab/tests/{test}', [\App\Http\Controllers\LabTestController::class, 'destroy'])->name('lab.tests.destroy');

            Route::post('lab/parameters', [\App\Http\Controllers\LabParameterController::class, 'store'])->name('lab.parameters.store');
            Route::patch('lab/parameters/{parameter}', [\App\Http\Controllers\LabParameterController::class, 'update'])->name('lab.parameters.update');
            Route::delete('lab/parameters/{parameter}', [\App\Http\Controllers\LabParameterController::class, 'destroy'])->name('lab.parameters.destroy');

            Route::post('lab/specs', [\App\Http\Controllers\LabSpecController::class, 'store'])->name('lab.specs.store');
            Route::patch('lab/specs/{spec}', [\App\Http\Controllers\LabSpecController::class, 'update'])->name('lab.specs.update');
            Route::post('lab/specs/{spec}/activate', [\App\Http\Controllers\LabSpecController::class, 'activate'])->name('lab.specs.activate');
            Route::delete('lab/specs/{spec}', [\App\Http\Controllers\LabSpecController::class, 'destroy'])->name('lab.specs.destroy');
        });
    });

    // The certificate that goes to the customer. Sales need the document
    // without needing the lab, so it is its own permission.
    Route::middleware(['role:lab.coa'])->group(function () {
        Route::get('lab/batches/{batch}/coa', [\App\Http\Controllers\LabCoaController::class, 'download'])->name('lab.batches.coa');
    });

    // Releasing a batch is a separate authority from running the lab.
    Route::middleware(['role:lab.release'])->group(function () {
        Route::post('lab/batches/{batch}/decide', [\App\Http\Controllers\LabBatchController::class, 'decide'])->name('lab.batches.decide');
    });

    // COAlyst — the certificate program, behind the same login as the rest.
    Route::middleware(['role:coalyst.use'])->group(function () {
        Route::get('tools/coalyst', [\App\Http\Controllers\CoalystController::class, 'index'])->name('coalyst.index');
        Route::get('tools/coalyst/app', [\App\Http\Controllers\CoalystController::class, 'app'])->name('coalyst.app');
        Route::get('tools/coalyst/download/{which}', [\App\Http\Controllers\CoalystController::class, 'download'])->name('coalyst.download');
    });

    // R&D: trials, what went into them, and what came of them.
    Route::middleware(['role:rnd.manage'])->group(function () {
        Route::get('rnd/trials', [\App\Http\Controllers\RndTrialController::class, 'index'])->name('rnd.trials.index');
        Route::post('rnd/trials', [\App\Http\Controllers\RndTrialController::class, 'store'])->name('rnd.trials.store');
        Route::patch('rnd/trials/{trial}', [\App\Http\Controllers\RndTrialController::class, 'update'])->name('rnd.trials.update');
        Route::delete('rnd/trials/{trial}', [\App\Http\Controllers\RndTrialController::class, 'destroy'])->name('rnd.trials.destroy');

        Route::post('rnd/trials/{trial}/items', [\App\Http\Controllers\RndTrialController::class, 'saveItems'])->name('rnd.trials.items');
        Route::post('rnd/trials/{trial}/consume', [\App\Http\Controllers\RndTrialController::class, 'consume'])->name('rnd.trials.consume');
        Route::post('rnd/trials/{trial}/promote', [\App\Http\Controllers\RndTrialController::class, 'promote'])->name('rnd.trials.promote');

        Route::post('rnd/trials/{trial}/observations', [\App\Http\Controllers\RndTrialController::class, 'addObservation'])->name('rnd.observations.store');
        Route::get('rnd/observations/{observation}/file', [\App\Http\Controllers\RndTrialController::class, 'observationFile'])->name('rnd.observations.file');
        Route::delete('rnd/observations/{observation}', [\App\Http\Controllers\RndTrialController::class, 'destroyObservation'])->name('rnd.observations.destroy');
    });

    // The bin — what was deleted, by whom, and when.
    Route::middleware(['role:bin.view'])->group(function () {
        Route::get('bin', [\App\Http\Controllers\BinController::class, 'index'])->name('bin.index');

        Route::middleware('role:admin.settings')->group(function () {
            Route::post('bin/{record}/restore', [\App\Http\Controllers\BinController::class, 'restore'])->name('bin.restore');
            Route::delete('bin/{record}', [\App\Http\Controllers\BinController::class, 'destroy'])->name('bin.destroy');
        });
    });

    // In-app notifications (JSON API, no Inertia)
    Route::get('erp/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('erp/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::post('erp/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');

    Route::middleware(['role:finished-goods.manage'])->group(function () {
        Route::get('finished-goods', [FinishedGoodsController::class, 'index'])->name('finished-goods.index');
        Route::post('finished-goods', [FinishedGoodsController::class, 'store'])->name('finished-goods.store');
        Route::patch('finished-goods/{finishedGood}', [FinishedGoodsController::class, 'update'])->name('finished-goods.update');
        Route::delete('finished-goods/{finishedGood}', [FinishedGoodsController::class, 'destroy'])->name('finished-goods.destroy');

        Route::get('unit-transfer', [UnitTransferController::class, 'index'])->name('unit-transfer.index');
        Route::post('unit-transfer', [UnitTransferController::class, 'store'])->name('unit-transfer.store');
        Route::patch('unit-transfer/{unitTransfer}/status', [UnitTransferController::class, 'updateStatus'])->name('unit-transfer.status');
        Route::delete('unit-transfer/{unitTransfer}', [UnitTransferController::class, 'destroy'])->name('unit-transfer.destroy');
    });

    Route::middleware(['role:products.manage'])->group(function () {
        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::post('products', [ProductController::class, 'store'])->name('products.store');
        Route::patch('products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
    });

    // Asset register. Who gets in is a per-user grant an admin ticks, not a
    // role, so AssetController does the checking itself.
    Route::get('assets', [AssetController::class, 'index'])->name('assets.index');
    Route::post('assets', [AssetController::class, 'store'])->name('assets.store');
    Route::patch('assets/{asset}', [AssetController::class, 'update'])->name('assets.update');
    Route::delete('assets/{asset}', [AssetController::class, 'destroy'])->name('assets.destroy');

    // Design page view: design users + sales (order processors) can see status
    Route::middleware(['role:design.manage,orders.process'])->group(function () {
        Route::get('design', [DesignController::class, 'index'])->name('design.index');
    });

    Route::middleware(['role:design.manage'])->group(function () {
        Route::post('design', [DesignController::class, 'store'])->name('design.store');
        Route::patch('design/{designOrder}', [DesignController::class, 'update'])->name('design.update');
        Route::post('design/{designOrder}/advance', [DesignController::class, 'advance'])->name('design.advance');
        Route::post('design/{designOrder}/set-stage', [DesignController::class, 'setStage'])->name('design.set-stage');
        Route::patch('design/{designOrder}/tracking', [DesignController::class, 'updateTracking'])->name('design.tracking');
        Route::delete('design/{designOrder}', [DesignController::class, 'destroy'])->name('design.destroy');
    });

    Route::middleware(['role:design.gallery.manage'])->group(function () {
        Route::get('design/gallery', [ProductPhotoController::class, 'index'])->name('design.gallery.index');
        Route::post('design/gallery/folders', [ProductPhotoController::class, 'storeFolder'])->name('design.gallery.folders.store');
        Route::post('design/gallery', [ProductPhotoController::class, 'store'])->name('design.gallery.store');
        Route::patch('design/gallery/{photo}', [ProductPhotoController::class, 'update'])->name('design.gallery.update');
        Route::delete('design/gallery/{photo}', [ProductPhotoController::class, 'destroy'])->name('design.gallery.destroy');
    });

    Route::middleware(['role:parties.manage'])->group(function () {
        Route::get('parties', [PartyController::class, 'index'])->name('parties.index');
        Route::post('parties', [PartyController::class, 'store'])->name('parties.store');
        Route::post('parties/import', [PartyController::class, 'import'])->name('parties.import');
        Route::patch('parties/{party}', [PartyController::class, 'update'])->name('parties.update');
        Route::delete('parties/{party}', [PartyController::class, 'destroy'])->name('parties.destroy');
        Route::post('parties/{party}/documents', [PartyController::class, 'uploadDocument'])->name('parties.documents.upload');
        Route::delete('parties/documents/{document}', [PartyController::class, 'deleteDocument'])->name('parties.documents.destroy');
        Route::post('parties/{party}/product-photo', [PartyController::class, 'storeProductPhoto'])->name('parties.product-photo.store');
        Route::post('parties/{party}/product-rates', [PartyController::class, 'storeProductRate'])->name('parties.product-rates.store');
        Route::patch('parties/product-rates/{productRate}', [PartyController::class, 'updateProductRate'])->name('parties.product-rates.update');
        Route::delete('parties/product-rates/{productRate}', [PartyController::class, 'destroyProductRate'])->name('parties.product-rates.destroy');
    });

    // Suppliers/vendors — sales users should not see supplier records, only admin manages them.
    Route::middleware(['role:suppliers.manage'])->group(function () {
        Route::get('suppliers', [PartyController::class, 'suppliersIndex'])->name('suppliers.index');
        Route::post('parties/{party}/notify-supplier', [PartyController::class, 'notifySupplier'])->name('parties.notify-supplier');
    });

    Route::middleware(['role:party-ledger.view'])->group(function () {
        Route::get('party-ledger', [PartyController::class, 'ledgerIndex'])->name('parties.ledger.index');
        Route::get('party-ledger/{party}', [PartyController::class, 'ledger'])->name('parties.ledger');
        Route::get('party-ledger/{party}/print', [PartyController::class, 'ledgerPrint'])->name('parties.ledger.print');
    });
});

require __DIR__ . '/settings.php';
