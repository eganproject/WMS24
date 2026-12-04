<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\AttendanceFingerprintWebhookController;
use App\Http\Controllers\AttendanceAdmsController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\ItemStockController;
use App\Http\Controllers\Admin\InboundController;
use App\Http\Controllers\Admin\InboundScanWorkbenchController;
use App\Http\Controllers\Admin\OutboundController;
use App\Http\Controllers\Admin\OutboundManualQcController;
use App\Http\Controllers\Admin\DeliveryNoteController;
use App\Http\Controllers\Admin\StockMutationController;
use App\Http\Controllers\Admin\StockOpnameController;
use App\Http\Controllers\Admin\StockAdjustmentController;
use App\Http\Controllers\Admin\DamagedGoodsController;
use App\Http\Controllers\Admin\DamagedAllocationController;
use App\Http\Controllers\Admin\ReworkRecipeController;
use App\Http\Controllers\Admin\GoodReworkController;
use App\Http\Controllers\Admin\ResiImportController;
use App\Http\Controllers\Admin\CustomerReturnController;
use App\Http\Controllers\Admin\PickingListController;
use App\Http\Controllers\Admin\QcHistoryController;
use App\Http\Controllers\Admin\TransitQcController;
use App\Http\Controllers\Admin\QcScanWorkbenchController;
use App\Http\Controllers\Admin\QcScanExceptionController;
use App\Http\Controllers\Admin\ScanOutWorkbenchController;
use App\Http\Controllers\Admin\ScanOutHistoryController;
use App\Http\Controllers\Admin\ScanOutReportController;
use App\Http\Controllers\Admin\QcScanReportController;
use App\Http\Controllers\Admin\PickerAccuracyReportController;
use App\Http\Controllers\Admin\InboundLeadTimeReportController;
use App\Http\Controllers\Admin\LowStockReportController;
use App\Http\Controllers\Admin\LowStockSnapshotController;
use App\Http\Controllers\Admin\DailyStockForecastController;
use App\Http\Controllers\Admin\StockRunoutForecastController;
use App\Http\Controllers\Admin\ReturnReportController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\AttendanceReportController;
use App\Http\Controllers\Admin\KpiController;
use App\Http\Controllers\Admin\KpiScoreReportController;
use App\Http\Controllers\Admin\StockOpnameReportController;
use App\Http\Controllers\Admin\ReplenishmentReportController;
use App\Http\Controllers\Admin\DisplayReceiptReportController;
use App\Http\Controllers\Admin\StockTransferReportController;
use App\Http\Controllers\Admin\GbKoliReportController;
use App\Http\Controllers\Admin\StockBalanceReportController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\MenuController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\AreaController;
use App\Http\Controllers\Admin\LocationController;
use App\Http\Controllers\Admin\KurirController;
use App\Http\Controllers\Admin\ChannelController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\EmployeeUserAuditController;
use App\Http\Controllers\Admin\StockApiAllowedIpController;
use App\Http\Controllers\Mobile\StockOpnameMobileController;
use App\Http\Controllers\Mobile\MobileDashboardController;
use App\Http\Controllers\Mobile\InboundScanController;
use App\Http\Controllers\Mobile\ScanOutController;
use App\Http\Controllers\Mobile\QcScanController;
use App\Http\Controllers\Mobile\PickingListMobileController;
use App\Http\Controllers\EmployeeAttendancePerformanceController;
use App\Http\Controllers\EmployeeLeaveRequestController;
use Illuminate\Support\Facades\Route;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

Route::get('/', function () {
    return redirect()->route('login');
});

// Basic health check route for debugging blank page on '/'
Route::get('/healthz', function () {
    return response('OK', 200);
});

Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->name('telegram.webhook');

Route::post('/attendance/fingerprint/webhook', AttendanceFingerprintWebhookController::class)
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->name('attendance.fingerprint.webhook');

// ADMS (ZKTeco/Solution push protocol) endpoints — called directly by the attendance machine
Route::withoutMiddleware([ValidateCsrfToken::class])->group(function () {
    Route::match(['GET', 'POST'], '/iclock/cdata', [AttendanceAdmsController::class, 'cdata'])
        ->name('adms.cdata');
    Route::match(['GET', 'POST'], '/iclock/getrequest', [AttendanceAdmsController::class, 'getrequest'])
        ->name('adms.getrequest');
    Route::post('/iclock/devicecmd', [AttendanceAdmsController::class, 'devicecmd'])
        ->name('adms.devicecmd');
});

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/my/attendance-performance', [EmployeeAttendancePerformanceController::class, 'index'])->name('employee.attendance-performance');
    Route::get('/my/leave-requests', [EmployeeLeaveRequestController::class, 'index'])->name('employee.leave-requests.index');
    Route::post('/my/leave-requests', [EmployeeLeaveRequestController::class, 'store'])->name('employee.leave-requests.store');
    Route::get('/my/leave-requests/{leave}/proof-image', [EmployeeLeaveRequestController::class, 'proofImage'])->name('employee.leave-requests.proof-image');
});

Route::middleware('auth')->prefix('mobile')->as('mobile.')->group(function () {
    Route::get('/dashboard', [MobileDashboardController::class, 'index'])->name('dashboard');
    Route::get('/inbound-scan', [InboundScanController::class, 'index'])->name('inbound-scan.index');
    Route::get('/inbound-scan/transactions', [InboundScanController::class, 'transactions'])->name('inbound-scan.transactions');
    Route::post('/inbound-scan/open', [InboundScanController::class, 'open'])->name('inbound-scan.open');
    Route::post('/inbound-scan/scan-sku', [InboundScanController::class, 'scanSku'])->name('inbound-scan.scan-sku');
    Route::post('/inbound-scan/complete', [InboundScanController::class, 'complete'])->name('inbound-scan.complete');
    Route::post('/inbound-scan/reset', [InboundScanController::class, 'reset'])->name('inbound-scan.reset');
    Route::get('/qc', [QcScanController::class, 'index'])->name('qc.index');
    Route::post('/qc/scan', [QcScanController::class, 'scanResi'])->name('qc.scan')->middleware('db.short-lock');
    Route::post('/qc/scan-sku', [QcScanController::class, 'scanSku'])->name('qc.scan-sku')->middleware('db.short-lock');
    Route::post('/qc/hold', [QcScanController::class, 'hold'])->name('qc.hold')->middleware('db.short-lock');
    Route::post('/qc/complete', [QcScanController::class, 'complete'])->name('qc.complete')->middleware('db.short-lock');
    Route::post('/qc/reset', [QcScanController::class, 'reset'])->name('qc.reset')->middleware('db.short-lock');
    Route::get('/scan-out', [ScanOutController::class, 'index'])->name('scan-out.index');
    Route::post('/scan-out/scan', [ScanOutController::class, 'scan'])->name('scan-out.scan');
    Route::get('/scan-out/history', [ScanOutController::class, 'history'])->name('scan-out.history');
    Route::get('/scan-out/history/data', [ScanOutController::class, 'historyData'])->name('scan-out.history-data');
    Route::get('/picking-list', [PickingListMobileController::class, 'index'])->name('picking-list.index');
    Route::get('/picking-list/data', [PickingListMobileController::class, 'data'])->name('picking-list.data');
});

Route::middleware('auth')->prefix('opname')->as('opname.')->group(function () {
    Route::get('/', [StockOpnameMobileController::class, 'index'])->name('index');
    Route::post('/batch', [StockOpnameMobileController::class, 'createBatch'])->name('batch.create');
    Route::get('/batch/{code}', [StockOpnameMobileController::class, 'showBatch'])->name('batch.show');
    Route::post('/batch/{code}/complete', [StockOpnameMobileController::class, 'completeBatch'])->name('batch.complete');
    Route::get('/items/search', [StockOpnameMobileController::class, 'searchItems'])->name('items.search');
    Route::post('/batch/{code}/items', [StockOpnameMobileController::class, 'storeItem'])->name('items.store');
    Route::put('/batch/{code}/items/{id}', [StockOpnameMobileController::class, 'updateItem'])->name('items.update');
    Route::delete('/batch/{code}/items/{id}', [StockOpnameMobileController::class, 'destroyItem'])->name('items.destroy');
});

require __DIR__.'/auth.php';

// Admin area
Route::middleware(['auth', 'verified', 'menu.permission'])->prefix('admin')->as('admin.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/kurir-detail', [DashboardController::class, 'kurirDetail'])->name('dashboard.kurir-detail');
    Route::get('/dashboard/scan-out-discrepancy', [DashboardController::class, 'scanOutDiscrepancy'])->name('dashboard.scan-out-discrepancy');
    Route::get('/dashboard/resi-report', [DashboardController::class, 'resiReport'])->name('dashboard.resi-report');

    Route::prefix('masterdata')->as('masterdata.')->group(function () {
        Route::get('/stock-api-access',[StockApiAllowedIpController::class,'index'])->name('stock-api-access.index');
        Route::post('/stock-api-access',[StockApiAllowedIpController::class,'store'])->name('stock-api-access.store');
        Route::put('/stock-api-access/{stockApiAllowedIp}',[StockApiAllowedIpController::class,'update'])->name('stock-api-access.update');
        Route::delete('/stock-api-access/{stockApiAllowedIp}',[StockApiAllowedIpController::class,'destroy'])->name('stock-api-access.destroy');
        // Users DataTables
        Route::get('/users/data', [AdminUserController::class, 'data'])->name('users.data');
        Route::post('/users/import', [AdminUserController::class, 'import'])->name('users.import');
        // Users CRUD
        Route::resource('users', AdminUserController::class)->except(['show'])->names('users');

        // User & employee relation audit
        Route::get('/employee-user-audit', [EmployeeUserAuditController::class, 'index'])->name('employee-user-audit.index');
        Route::get('/employee-user-audit/data', [EmployeeUserAuditController::class, 'data'])->name('employee-user-audit.data');

        // Roles DataTables
        Route::get('/roles/data', [RoleController::class, 'data'])->name('roles.data');
        // Roles CRUD
        Route::resource('roles', RoleController::class)->except(['show'])->names('roles');

        // Areas
        Route::get('/areas/data', [AreaController::class, 'data'])->name('areas.data');
        Route::resource('areas', AreaController::class)->except(['create','show','edit'])->names('areas');

        // Locations
        Route::get('/locations/data', [LocationController::class, 'data'])->name('locations.data');
        Route::resource('locations', LocationController::class)->except(['create','show','edit'])->names('locations');

        // Kurir
        Route::get('/kurir/data', [KurirController::class, 'data'])->name('kurir.data');
        Route::resource('kurir', KurirController::class)->except(['create','show','edit'])->names('kurir');

        // Supplier
        Route::get('/suppliers/data', [SupplierController::class, 'data'])->name('suppliers.data');
        Route::resource('suppliers', SupplierController::class)->except(['create','show','edit'])->names('suppliers');

        // Menus DataTables
        Route::get('/menus/data', [MenuController::class, 'data'])->name('menus.data');
        // Menus CRUD
        Route::resource('menus', MenuController::class)->except(['show'])->names('menus');

        // Categories (inheritance via parent)
        Route::get('/categories/data', [\App\Http\Controllers\Admin\CategoryController::class, 'data'])->name('categories.data');
        Route::resource('categories', \App\Http\Controllers\Admin\CategoryController::class)->except(['create','show','edit'])->names('categories');

        // Items
        Route::get('/items/data', [\App\Http\Controllers\Admin\ItemController::class, 'data'])->name('items.data');
        Route::get('/items/export', [\App\Http\Controllers\Admin\ItemController::class, 'export'])->name('items.export');
        Route::get('/items/template', [\App\Http\Controllers\Admin\ItemController::class, 'template'])->name('items.template');
        Route::get('/items/update-template', [\App\Http\Controllers\Admin\ItemController::class, 'updateTemplate'])->name('items.update-template');
        Route::post('/items/update-import', [\App\Http\Controllers\Admin\ItemController::class, 'updateImport'])->name('items.update-import');
        Route::get('/items/barcode-template', [\App\Http\Controllers\Admin\ItemController::class, 'barcodeTemplate'])->name('items.barcode-template');
        Route::post('/items/barcode-import', [\App\Http\Controllers\Admin\ItemController::class, 'barcodeImport'])->name('items.barcode-import');
        Route::get('/items/barcode-misses/data', [\App\Http\Controllers\Admin\ItemController::class, 'barcodeMissesData'])->name('items.barcode-misses.data');
        Route::post('/items/barcode-misses/{miss}/resolve', [\App\Http\Controllers\Admin\ItemController::class, 'resolveBarcodeMiss'])->name('items.barcode-misses.resolve');
        Route::get('/items/bundle-template', [\App\Http\Controllers\Admin\ItemController::class, 'bundleTemplate'])->name('items.bundle-template');
        Route::get('/items/{item}/qr-code', [\App\Http\Controllers\Admin\ItemController::class, 'qrCode'])->name('items.qr-code');
        Route::resource('items', \App\Http\Controllers\Admin\ItemController::class)->names('items');
        Route::post('/items/import', [\App\Http\Controllers\Admin\ItemController::class, 'import'])->name('items.import');
        Route::post('/items/bundle-import', [\App\Http\Controllers\Admin\ItemController::class, 'bundleImport'])->name('items.bundle-import');

        // Stores
        Route::get('/stores/data', [\App\Http\Controllers\Admin\StoreController::class, 'data'])->name('stores.data');
        Route::resource('stores', \App\Http\Controllers\Admin\StoreController::class)->except(['create','show','edit'])->names('stores');
        Route::get('/stores-channels/data', [ChannelController::class, 'data'])->name('stores.channels.data');
        Route::post('/stores-channels', [ChannelController::class, 'store'])->name('stores.channels.store');
        Route::put('/stores-channels/{channel}', [ChannelController::class, 'update'])->name('stores.channels.update');
        Route::delete('/stores-channels/{channel}', [ChannelController::class, 'destroy'])->name('stores.channels.destroy');

        // Permissions management
        Route::get('/permissions', [PermissionController::class, 'index'])->name('permissions.index');
        Route::get('/permissions/{role}/edit', [PermissionController::class, 'edit'])->name('permissions.edit');
        Route::put('/permissions/{role}', [PermissionController::class, 'update'])->name('permissions.update');
    });

    Route::prefix('inventory')->as('inventory.')->group(function () {
        // Item Stocks
        Route::get('/item-stocks', [ItemStockController::class, 'index'])->name('item-stocks.index');
        Route::get('/item-stocks/data', [ItemStockController::class, 'data'])->name('item-stocks.data');
        Route::get('/item-stocks/export', [ItemStockController::class, 'export'])->name('item-stocks.export');
        Route::post('/item-stocks/update-safety', [ItemStockController::class, 'updateSafety'])->name('item-stocks.update-safety');
        Route::post('/item-stocks/bulk-update', [ItemStockController::class, 'bulkUpdate'])->name('item-stocks.update');

        // Stock Mutations
        Route::get('/stock-mutations', [StockMutationController::class, 'index'])->name('stock-mutations.index');
        Route::get('/stock-mutations/data', [StockMutationController::class, 'data'])->name('stock-mutations.data');
        Route::get('/stock-mutations/export', [StockMutationController::class, 'export'])->name('stock-mutations.export');
        Route::get('/stock-mutations/{id}', [StockMutationController::class, 'show'])->name('stock-mutations.show');

        // Stock Transfers
        Route::get('/stock-transfers', [\App\Http\Controllers\Admin\StockTransferController::class, 'index'])->name('stock-transfers.index');
        Route::get('/stock-transfers/data', [\App\Http\Controllers\Admin\StockTransferController::class, 'data'])->name('stock-transfers.data');
        Route::get('/stock-transfers/export', [\App\Http\Controllers\Admin\StockTransferController::class, 'export'])->name('stock-transfers.export');
        Route::post('/stock-transfers', [\App\Http\Controllers\Admin\StockTransferController::class, 'store'])->name('stock-transfers.store');
        Route::get('/stock-transfers/{id}', [\App\Http\Controllers\Admin\StockTransferController::class, 'show'])->name('stock-transfers.show');
        Route::get('/stock-transfers/{id}/detail/export', [\App\Http\Controllers\Admin\StockTransferController::class, 'exportDetail'])->name('stock-transfers.detail.export');
        Route::get('/stock-transfers/{id}/detail', [\App\Http\Controllers\Admin\StockTransferController::class, 'detail'])->name('stock-transfers.detail');
        Route::post('/stock-transfers/{id}/scan-koli', [\App\Http\Controllers\Admin\StockTransferController::class, 'scanKoli'])->name('stock-transfers.scan-koli');
        Route::post('/stock-transfers/{id}/qc', [\App\Http\Controllers\Admin\StockTransferController::class, 'qc'])->name('stock-transfers.qc');
        Route::post('/stock-transfers/{id}/cancel', [\App\Http\Controllers\Admin\StockTransferController::class, 'cancel'])->name('stock-transfers.cancel');

        // Stock Opname
        Route::get('/stock-opname', [StockOpnameController::class, 'index'])->name('stock-opname.index');
        Route::get('/stock-opname/data', [StockOpnameController::class, 'data'])->name('stock-opname.data');
        Route::get('/stock-opname/items', [StockOpnameController::class, 'items'])->name('stock-opname.items');
        Route::post('/stock-opname', [StockOpnameController::class, 'store'])->name('stock-opname.store');
        Route::get('/stock-opname/{id}/detail', [StockOpnameController::class, 'detail'])->name('stock-opname.detail');
        Route::get('/stock-opname/{id}', [StockOpnameController::class, 'show'])->name('stock-opname.show');
        Route::get('/stock-opname/{id}/export', [StockOpnameController::class, 'export'])->name('stock-opname.export');
        Route::post('/stock-opname/{id}/approve', [StockOpnameController::class, 'approve'])->name('stock-opname.approve');
        Route::delete('/stock-opname/{id}', [StockOpnameController::class, 'destroy'])->name('stock-opname.destroy');

        // Stock Adjustments
        Route::get('/stock-adjustments', [StockAdjustmentController::class, 'index'])->name('stock-adjustments.index');
        Route::get('/stock-adjustments/data', [StockAdjustmentController::class, 'data'])->name('stock-adjustments.data');
        Route::post('/stock-adjustments', [StockAdjustmentController::class, 'store'])->name('stock-adjustments.store');
        Route::post('/stock-adjustments/import', [StockAdjustmentController::class, 'import'])->name('stock-adjustments.import');
        Route::get('/stock-adjustments/template', [StockAdjustmentController::class, 'template'])->name('stock-adjustments.template');
        Route::get('/stock-adjustments/{id}/detail', [StockAdjustmentController::class, 'detail'])->name('stock-adjustments.detail');
        Route::get('/stock-adjustments/{id}', [StockAdjustmentController::class, 'show'])->name('stock-adjustments.show');
        Route::put('/stock-adjustments/{id}', [StockAdjustmentController::class, 'update'])->name('stock-adjustments.update');
        Route::delete('/stock-adjustments/{id}', [StockAdjustmentController::class, 'destroy'])->name('stock-adjustments.destroy');
        Route::post('/stock-adjustments/{id}/approve', [StockAdjustmentController::class, 'approve'])->name('stock-adjustments.approve');

        // Damaged Goods
        Route::get('/damaged-goods', [DamagedGoodsController::class, 'index'])->name('damaged-goods.index');
        Route::get('/damaged-goods/data', [DamagedGoodsController::class, 'data'])->name('damaged-goods.data');
        Route::get('/damaged-goods/summary-by-sku', [DamagedGoodsController::class, 'summaryBySku'])->name('damaged-goods.summary-by-sku');
        Route::get('/damaged-goods/aging-summary', [DamagedGoodsController::class, 'agingSummary'])->name('damaged-goods.aging-summary');
        Route::get('/damaged-goods/export', [DamagedGoodsController::class, 'export'])->name('damaged-goods.export');
        Route::post('/damaged-goods', [DamagedGoodsController::class, 'store'])->name('damaged-goods.store');
        Route::get('/damaged-goods/{id}', [DamagedGoodsController::class, 'show'])->name('damaged-goods.show');
        Route::put('/damaged-goods/{id}', [DamagedGoodsController::class, 'update'])->name('damaged-goods.update');
        Route::delete('/damaged-goods/{id}', [DamagedGoodsController::class, 'destroy'])->name('damaged-goods.destroy');
        Route::post('/damaged-goods/{id}/approve', [DamagedGoodsController::class, 'approve'])->name('damaged-goods.approve');

        // Damaged Goods Allocations
        Route::get('/damaged-allocations', [DamagedAllocationController::class, 'index'])->name('damaged-allocations.index');
        Route::get('/damaged-allocations/data', [DamagedAllocationController::class, 'data'])->name('damaged-allocations.data');
        Route::get('/damaged-allocations/source-items', [DamagedAllocationController::class, 'sourceItems'])->name('damaged-allocations.source-items');
        Route::post('/damaged-allocations', [DamagedAllocationController::class, 'store'])->name('damaged-allocations.store');
        Route::get('/damaged-allocations/{id}', [DamagedAllocationController::class, 'show'])->name('damaged-allocations.show');
        Route::put('/damaged-allocations/{id}', [DamagedAllocationController::class, 'update'])->name('damaged-allocations.update');
        Route::delete('/damaged-allocations/{id}', [DamagedAllocationController::class, 'destroy'])->name('damaged-allocations.destroy');
        Route::post('/damaged-allocations/{id}/approve', [DamagedAllocationController::class, 'approve'])->name('damaged-allocations.approve');

        // Rework Barang Bagus
        Route::get('/good-reworks', [GoodReworkController::class, 'index'])->name('good-reworks.index');
        Route::get('/good-reworks/data', [GoodReworkController::class, 'data'])->name('good-reworks.data');
        Route::post('/good-reworks', [GoodReworkController::class, 'store'])->name('good-reworks.store');
        Route::get('/good-reworks/{id}', [GoodReworkController::class, 'show'])->name('good-reworks.show');
        Route::put('/good-reworks/{id}', [GoodReworkController::class, 'update'])->name('good-reworks.update');
        Route::delete('/good-reworks/{id}', [GoodReworkController::class, 'destroy'])->name('good-reworks.destroy');
        Route::post('/good-reworks/{id}/approve', [GoodReworkController::class, 'approve'])->name('good-reworks.approve');

        // Rework Recipes
        Route::get('/rework-recipes', [ReworkRecipeController::class, 'index'])->name('rework-recipes.index');
        Route::get('/rework-recipes/data', [ReworkRecipeController::class, 'data'])->name('rework-recipes.data');
        Route::get('/rework-recipes/options', [ReworkRecipeController::class, 'options'])->name('rework-recipes.options');
        Route::post('/rework-recipes', [ReworkRecipeController::class, 'store'])->name('rework-recipes.store');
        Route::get('/rework-recipes/{id}', [ReworkRecipeController::class, 'show'])->name('rework-recipes.show');
        Route::put('/rework-recipes/{id}', [ReworkRecipeController::class, 'update'])->name('rework-recipes.update');
        Route::delete('/rework-recipes/{id}', [ReworkRecipeController::class, 'destroy'])->name('rework-recipes.destroy');

        // Resi Import
        Route::get('/resi-import', [ResiImportController::class, 'index'])->name('resi-import.index');
        Route::get('/resi-import/data', [ResiImportController::class, 'data'])->name('resi-import.data');
        Route::get('/resi-import/summary', [ResiImportController::class, 'summary'])->name('resi-import.summary');
        Route::get('/resi-import/buyer-notes', [ResiImportController::class, 'buyerNotes'])->name('resi-import.buyer-notes');
        Route::post('/resi-import/import', [ResiImportController::class, 'import'])->name('resi-import.import');
        Route::post('/resi-import/cancel', [ResiImportController::class, 'cancel'])->name('resi-import.cancel');
        Route::post('/resi-import/cancel-after-qc', [ResiImportController::class, 'cancelAfterQc'])->name('resi-import.cancel-after-qc');
        Route::post('/resi-import/cancel-after-ship', [ResiImportController::class, 'cancelAfterShip'])->name('resi-import.cancel-after-ship');
        Route::post('/resi-import/uncancel', [ResiImportController::class, 'uncancel'])->name('resi-import.uncancel');
        Route::delete('/resi-import/{id}', [ResiImportController::class, 'destroy'])->name('resi-import.destroy');

        // Customer Returns
        Route::get('/customer-returns', [CustomerReturnController::class, 'index'])->name('customer-returns.index');
        Route::get('/customer-returns/create', [CustomerReturnController::class, 'create'])->name('customer-returns.create');
        Route::get('/customer-returns/data', [CustomerReturnController::class, 'data'])->name('customer-returns.data');
        Route::get('/customer-returns/export', [CustomerReturnController::class, 'export'])->name('customer-returns.export');
        Route::get('/customer-returns/lookup', [CustomerReturnController::class, 'lookup'])->name('customer-returns.lookup');
        Route::post('/customer-returns', [CustomerReturnController::class, 'store'])->name('customer-returns.store');
        Route::post('/customer-returns/finalize', [CustomerReturnController::class, 'finalize'])->name('customer-returns.finalize');
        Route::get('/customer-returns/{id}/item-image', [CustomerReturnController::class, 'itemImage'])->name('customer-returns.item-image');
        Route::get('/customer-returns/{id}/edit', [CustomerReturnController::class, 'edit'])->name('customer-returns.edit');
        Route::get('/customer-returns/{id}', [CustomerReturnController::class, 'show'])->name('customer-returns.show');
        Route::put('/customer-returns/{id}', [CustomerReturnController::class, 'update'])->name('customer-returns.update');
        Route::delete('/customer-returns/{id}', [CustomerReturnController::class, 'destroy'])->name('customer-returns.destroy');

        // Picking List
        Route::get('/picking-list', [PickingListController::class, 'index'])->name('picking-list.index');
        Route::get('/picking-list/data', [PickingListController::class, 'data'])->name('picking-list.data');
        Route::get('/picking-list/exceptions', [PickingListController::class, 'dataExceptions'])->name('picking-list.exceptions');
        Route::get('/picking-list/export', [PickingListController::class, 'export'])->name('picking-list.export');
        Route::get('/picking-list/print', [PickingListController::class, 'print'])->name('picking-list.print');
        Route::post('/picking-list/add-qty', [PickingListController::class, 'storeQty'])->name('picking-list.store-qty');
        Route::post('/picking-list/recalculate', [PickingListController::class, 'recalculate'])->name('picking-list.recalculate');
        Route::post('/picking-list/exception-return', [PickingListController::class, 'returnException'])->name('picking-list.exception-return');
    });

    Route::prefix('inbound')->as('inbound.')->group(function () {
        Route::get('/scan', [InboundScanWorkbenchController::class, 'index'])->name('scan.index');
        Route::get('/scan/transactions', [InboundScanWorkbenchController::class, 'transactions'])->name('scan.transactions');
        Route::post('/scan/open', [InboundScanWorkbenchController::class, 'open'])->name('scan.open');
        Route::post('/scan/scan-sku', [InboundScanWorkbenchController::class, 'scanSku'])->name('scan.scan-sku');
        Route::post('/scan/complete', [InboundScanWorkbenchController::class, 'complete'])->name('scan.complete');
        Route::post('/scan/reset', [InboundScanWorkbenchController::class, 'reset'])->name('scan.reset');

        Route::get('/receipts', [InboundController::class, 'receipts'])->name('receipts.index');
        Route::get('/receipts/data', [InboundController::class, 'receiptsData'])->name('receipts.data');
        Route::post('/receipts', [InboundController::class, 'receiptsStore'])->name('receipts.store');
        Route::post('/receipts/import', [InboundController::class, 'receiptsImport'])->name('receipts.import');
        Route::post('/receipts/items-import', [InboundController::class, 'receiptsItemsImport'])->name('receipts.items-import');
        Route::get('/receipts/template', [InboundController::class, 'receiptsTemplate'])->name('receipts.template');
        Route::get('/receipts/export', [InboundController::class, 'receiptsExport'])->name('receipts.export');
        Route::get('/surat-jalan-image/{id}', [InboundController::class, 'suratJalanImage'])->name('surat-jalan-image');
        Route::get('/receipts/create', [InboundController::class, 'receiptsCreate'])->name('receipts.create');
        Route::get('/receipts/{id}', [InboundController::class, 'receiptsShow'])->name('receipts.show');
        Route::get('/receipts/{id}/edit', [InboundController::class, 'receiptsEdit'])->name('receipts.edit');
        Route::get('/receipts/{id}/qr-preview', [InboundController::class, 'receiptsQrPreview'])->name('receipts.qr-preview');
        Route::get('/receipts/{id}/qr-pdf', [InboundController::class, 'receiptsQrPdf'])->name('receipts.qr-pdf');
        Route::put('/receipts/{id}', [InboundController::class, 'receiptsUpdate'])->name('receipts.update');
        Route::delete('/receipts/{id}', [InboundController::class, 'receiptsDestroy'])->name('receipts.destroy');
        Route::get('/receipts/{id}/detail', [InboundController::class, 'receiptsDetail'])->name('receipts.detail');
        Route::post('/receipts/{id}/approve', [InboundController::class, 'receiptsApprove'])->name('receipts.approve');

        Route::get('/returns', [InboundController::class, 'returns'])->name('returns.index');
        Route::get('/returns/data', [InboundController::class, 'returnsData'])->name('returns.data');
        Route::post('/returns', [InboundController::class, 'returnsStore'])->name('returns.store');
        Route::post('/returns/import', [InboundController::class, 'returnsImport'])->name('returns.import');
        Route::post('/returns/items-import', [InboundController::class, 'returnsItemsImport'])->name('returns.items-import');
        Route::get('/returns/template', [InboundController::class, 'returnsTemplate'])->name('returns.template');
        Route::get('/returns/items-template', [InboundController::class, 'returnsItemsTemplate'])->name('returns.items-template');
        Route::get('/returns/{id}', [InboundController::class, 'returnsShow'])->name('returns.show');
        Route::put('/returns/{id}', [InboundController::class, 'returnsUpdate'])->name('returns.update');
        Route::delete('/returns/{id}', [InboundController::class, 'returnsDestroy'])->name('returns.destroy');
        Route::get('/returns/{id}/detail', [InboundController::class, 'returnsDetail'])->name('returns.detail');
        Route::post('/returns/{id}/approve', [InboundController::class, 'returnsApprove'])->name('returns.approve');

        Route::get('/manuals', [InboundController::class, 'manuals'])->name('manuals.index');
        Route::get('/manuals/data', [InboundController::class, 'manualsData'])->name('manuals.data');
        Route::post('/manuals', [InboundController::class, 'manualsStore'])->name('manuals.store');
        Route::post('/manuals/import', [InboundController::class, 'manualsImport'])->name('manuals.import');
        Route::post('/manuals/items-import', [InboundController::class, 'manualsItemsImport'])->name('manuals.items-import');
        Route::get('/manuals/template', [InboundController::class, 'manualsTemplate'])->name('manuals.template');
        Route::get('/manuals/{id}', [InboundController::class, 'manualsShow'])->name('manuals.show');
        Route::put('/manuals/{id}', [InboundController::class, 'manualsUpdate'])->name('manuals.update');
        Route::delete('/manuals/{id}', [InboundController::class, 'manualsDestroy'])->name('manuals.destroy');
        Route::get('/manuals/{id}/detail', [InboundController::class, 'manualsDetail'])->name('manuals.detail');
        Route::post('/manuals/{id}/approve', [InboundController::class, 'manualsApprove'])->name('manuals.approve');
    });

    Route::prefix('outbound')->as('outbound.')->group(function () {
        Route::get('/delivery-notes', [DeliveryNoteController::class, 'index'])->name('delivery-notes.index');
        Route::get('/delivery-notes/data', [DeliveryNoteController::class, 'data'])->name('delivery-notes.data');
        Route::get('/delivery-notes/{id}', [DeliveryNoteController::class, 'show'])->name('delivery-notes.show');
        Route::get('/delivery-notes/{id}/print', [DeliveryNoteController::class, 'print'])->name('delivery-notes.print');

        Route::get('/pickers', [OutboundController::class, 'pickers'])->name('pickers.index');
        Route::get('/pickers/data', [OutboundController::class, 'pickersData'])->name('pickers.data');
        Route::post('/pickers', [OutboundController::class, 'pickersStore'])->name('pickers.store');
        Route::get('/pickers/{id}', [OutboundController::class, 'pickersShow'])->name('pickers.show');
        Route::put('/pickers/{id}', [OutboundController::class, 'pickersUpdate'])->name('pickers.update');
        Route::delete('/pickers/{id}', [OutboundController::class, 'pickersDestroy'])->name('pickers.destroy');
        Route::get('/pickers/{id}/detail', [OutboundController::class, 'pickersDetail'])->name('pickers.detail');
        Route::post('/pickers/{id}/approve', [OutboundController::class, 'pickersApprove'])->name('pickers.approve');

        Route::get('/manuals', [OutboundController::class, 'manuals'])->name('manuals.index');
        Route::get('/manuals/data', [OutboundController::class, 'manualsData'])->name('manuals.data');
        Route::get('/manuals/export', [OutboundController::class, 'manualsExport'])->name('manuals.export');
        Route::post('/manuals', [OutboundController::class, 'manualsStore'])->name('manuals.store');
        Route::post('/manuals/import', [OutboundController::class, 'manualsImport'])->name('manuals.import');
        Route::get('/manuals/template', [OutboundController::class, 'manualsTemplate'])->name('manuals.template');
        Route::get('/manuals/create', [OutboundController::class, 'manualsCreate'])->name('manuals.create');
        Route::get('/manuals/{id}', [OutboundController::class, 'manualsShow'])->name('manuals.show');
        Route::get('/manuals/{id}/edit', [OutboundController::class, 'manualsEdit'])->name('manuals.edit');
        Route::put('/manuals/{id}', [OutboundController::class, 'manualsUpdate'])->name('manuals.update');
        Route::delete('/manuals/{id}', [OutboundController::class, 'manualsDestroy'])->name('manuals.destroy');
        Route::get('/manuals/{id}/detail', [OutboundController::class, 'manualsDetail'])->name('manuals.detail');
        Route::post('/manuals/{id}/approve', [OutboundController::class, 'manualsApprove'])->name('manuals.approve');

        Route::get('/manual-qc', [OutboundManualQcController::class, 'index'])->name('manual-qc.index');
        Route::get('/manual-qc/transactions', [OutboundManualQcController::class, 'transactions'])->name('manual-qc.transactions');
        Route::post('/manual-qc/open', [OutboundManualQcController::class, 'open'])->name('manual-qc.open');
        Route::post('/manual-qc/scan-sku', [OutboundManualQcController::class, 'scanSku'])->name('manual-qc.scan-sku');
        Route::post('/manual-qc/complete', [OutboundManualQcController::class, 'complete'])->name('manual-qc.complete');
        Route::post('/manual-qc/reset', [OutboundManualQcController::class, 'reset'])->name('manual-qc.reset');

        Route::get('/returns', [OutboundController::class, 'returns'])->name('returns.index');
        Route::get('/returns/data', [OutboundController::class, 'returnsData'])->name('returns.data');
        Route::post('/returns', [OutboundController::class, 'returnsStore'])->name('returns.store');
        Route::post('/returns/import', [OutboundController::class, 'returnsImport'])->name('returns.import');
        Route::get('/returns/template', [OutboundController::class, 'returnsTemplate'])->name('returns.template');
        Route::get('/returns/{id}', [OutboundController::class, 'returnsShow'])->name('returns.show');
        Route::put('/returns/{id}', [OutboundController::class, 'returnsUpdate'])->name('returns.update');
        Route::delete('/returns/{id}', [OutboundController::class, 'returnsDestroy'])->name('returns.destroy');
        Route::get('/returns/{id}/detail', [OutboundController::class, 'returnsDetail'])->name('returns.detail');
        Route::post('/returns/{id}/approve', [OutboundController::class, 'returnsApprove'])->name('returns.approve');

        Route::get('/qc-scan', [QcScanWorkbenchController::class, 'index'])->name('qc-scan.index');
        Route::post('/qc-scan/scan', [QcScanWorkbenchController::class, 'scanResi'])->name('qc-scan.scan')->middleware('db.short-lock');
        Route::post('/qc-scan/scan-sku', [QcScanWorkbenchController::class, 'scanSku'])->name('qc-scan.scan-sku')->middleware('db.short-lock');
        Route::post('/qc-scan/substitute', [QcScanWorkbenchController::class, 'substitute'])->name('qc-scan.substitute')->middleware('db.short-lock');
        Route::post('/qc-scan/hold', [QcScanWorkbenchController::class, 'hold'])->name('qc-scan.hold')->middleware('db.short-lock');
        Route::post('/qc-scan/complete', [QcScanWorkbenchController::class, 'complete'])->name('qc-scan.complete')->middleware('db.short-lock');
        Route::post('/qc-scan/reset', [QcScanWorkbenchController::class, 'reset'])->name('qc-scan.reset')->middleware('db.short-lock');
        Route::get('/scan-out', [ScanOutWorkbenchController::class, 'index'])->name('scan-out.index');
        Route::post('/scan-out/scan', [ScanOutWorkbenchController::class, 'scan'])->name('scan-out.scan');
        Route::get('/scan-out/recent', [ScanOutWorkbenchController::class, 'recent'])->name('scan-out.recent');
        Route::get('/qc-history', [QcHistoryController::class, 'index'])->name('qc-history.index');
        Route::get('/qc-history/data', [QcHistoryController::class, 'data'])->name('qc-history.data');
        Route::get('/qc-history/duplicates/data', [QcHistoryController::class, 'duplicateData'])->name('qc-history.duplicates.data');
        Route::get('/qc-substitutions', [QcHistoryController::class, 'substitutionsIndex'])->name('qc-substitutions.index');
        Route::get('/qc-substitutions/data', [QcHistoryController::class, 'substitutionsData'])->name('qc-substitutions.data');
        Route::get('/transit-qc', [TransitQcController::class, 'index'])->name('transit-qc.index');
        Route::get('/transit-qc/data', [TransitQcController::class, 'data'])->name('transit-qc.data');
        Route::get('/scan-out-history', [ScanOutHistoryController::class, 'index'])->name('scan-out-history.index');
        Route::get('/scan-out-history/data', [ScanOutHistoryController::class, 'data'])->name('scan-out-history.data');
        Route::get('/scan-out-history/failed-attempts/data', [ScanOutHistoryController::class, 'failedAttemptsData'])->name('scan-out-history.failed-attempts.data');
        Route::get('/qc-scan-exceptions', [QcScanExceptionController::class, 'index'])->name('qc-scan-exceptions.index');
        Route::get('/qc-scan-exceptions/data', [QcScanExceptionController::class, 'data'])->name('qc-scan-exceptions.data');
        Route::post('/qc-scan-exceptions', [QcScanExceptionController::class, 'store'])->name('qc-scan-exceptions.store');
        Route::put('/qc-scan-exceptions/{exception}', [QcScanExceptionController::class, 'update'])->name('qc-scan-exceptions.update');
        Route::delete('/qc-scan-exceptions/{exception}', [QcScanExceptionController::class, 'destroy'])->name('qc-scan-exceptions.destroy');
    });

    Route::prefix('reports')->as('reports.')->group(function () {
        Route::get('/activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');
        Route::get('/activity-logs/data', [ActivityLogController::class, 'data'])->name('activity-logs.data');
        Route::get('/activity-logs/{id}', [ActivityLogController::class, 'show'])->name('activity-logs.show');
        Route::get('/kpi', [KpiController::class, 'index'])->name('kpi.index');
        Route::get('/kpi/definitions/data', [KpiController::class, 'definitionsData'])->name('kpi.definitions.data');
        Route::get('/kpi/definitions/export', [KpiController::class, 'exportDefinitions'])->name('kpi.definitions.export');
        Route::post('/kpi/definitions', [KpiController::class, 'storeDefinition'])->name('kpi.definitions.store');
        Route::put('/kpi/definitions/{definition}', [KpiController::class, 'updateDefinition'])->name('kpi.definitions.update');
        Route::delete('/kpi/definitions/{definition}', [KpiController::class, 'destroyDefinition'])->name('kpi.definitions.destroy');
        Route::get('/kpi/assignments/data', [KpiController::class, 'assignmentsData'])->name('kpi.assignments.data');
        Route::post('/kpi/assignments', [KpiController::class, 'storeAssignment'])->name('kpi.assignments.store');
        Route::put('/kpi/assignments/{assignment}', [KpiController::class, 'updateAssignment'])->name('kpi.assignments.update');
        Route::delete('/kpi/assignments/{assignment}', [KpiController::class, 'destroyAssignment'])->name('kpi.assignments.destroy');
        Route::get('/kpi/snapshots/data', [KpiController::class, 'snapshotsData'])->name('kpi.snapshots.data');
        Route::post('/kpi/snapshots', [KpiController::class, 'storeSnapshot'])->name('kpi.snapshots.store');
        Route::get('/kpi/snapshots/{snapshot}/items', [KpiController::class, 'scoreItemsData'])->name('kpi.snapshots.items');
        Route::post('/kpi/snapshots/{snapshot}/lock', [KpiController::class, 'lockSnapshot'])->name('kpi.snapshots.lock');
        Route::post('/kpi/snapshots/{snapshot}/recalculate', [KpiController::class, 'recalculateSnapshot'])->name('kpi.snapshots.recalculate');
        Route::put('/kpi/score-items/{item}', [KpiController::class, 'updateScoreItem'])->name('kpi.score-items.update');
        Route::get('/kpi-score', [KpiScoreReportController::class, 'index'])->name('kpi-score.index');
        Route::get('/kpi-score/data', [KpiScoreReportController::class, 'data'])->name('kpi-score.data');
        Route::get('/kpi-score/summary', [KpiScoreReportController::class, 'summary'])->name('kpi-score.summary');
        Route::get('/kpi-score/export', [KpiScoreReportController::class, 'export'])->name('kpi-score.export');
        Route::get('/scan-out-reports', [ScanOutReportController::class, 'index'])->name('scan-out-reports.index');
        Route::get('/scan-out-reports/data', [ScanOutReportController::class, 'data'])->name('scan-out-reports.data');
        Route::get('/scan-out-reports/export', [ScanOutReportController::class, 'export'])->name('scan-out-reports.export');
        Route::get('/qc-scan', [QcScanReportController::class, 'index'])->name('qc-scan.index');
        Route::get('/qc-scan/data', [QcScanReportController::class, 'data'])->name('qc-scan.data');
        Route::get('/qc-scan/export', [QcScanReportController::class, 'export'])->name('qc-scan.export');
        Route::get('/picker-accuracy', [PickerAccuracyReportController::class, 'index'])->name('picker-accuracy.index');
        Route::get('/picker-accuracy/data', [PickerAccuracyReportController::class, 'data'])->name('picker-accuracy.data');
        Route::get('/picker-accuracy/export', [PickerAccuracyReportController::class, 'export'])->name('picker-accuracy.export');
        Route::get('/inbound-lead-time', [InboundLeadTimeReportController::class, 'index'])->name('inbound-lead-time.index');
        Route::get('/inbound-lead-time/data', [InboundLeadTimeReportController::class, 'data'])->name('inbound-lead-time.data');
        Route::get('/inbound-lead-time/export', [InboundLeadTimeReportController::class, 'export'])->name('inbound-lead-time.export');
        Route::get('/low-stock', [LowStockReportController::class, 'index'])->name('low-stock.index');
        Route::get('/low-stock/data', [LowStockReportController::class, 'data'])->name('low-stock.data');
        Route::get('/daily-stock-forecast', [DailyStockForecastController::class, 'index'])->name('daily-stock-forecast.index');
        Route::get('/daily-stock-forecast/data', [DailyStockForecastController::class, 'data'])->name('daily-stock-forecast.data');
        Route::get('/stock-runout-forecast', [StockRunoutForecastController::class, 'index'])->name('stock-runout-forecast.index');
        Route::get('/stock-runout-forecast/data', [StockRunoutForecastController::class, 'data'])->name('stock-runout-forecast.data');
        Route::get('/stock-runout-forecast/export', [StockRunoutForecastController::class, 'export'])->name('stock-runout-forecast.export');
        Route::get('/low-stock-snapshots', [LowStockSnapshotController::class, 'index'])->name('low-stock-snapshots.index');
        Route::get('/low-stock-snapshots/data', [LowStockSnapshotController::class, 'data'])->name('low-stock-snapshots.data');
        Route::post('/low-stock-snapshots', [LowStockSnapshotController::class, 'store'])->name('low-stock-snapshots.store');
        Route::get('/low-stock-snapshots/{snapshot}/items', [LowStockSnapshotController::class, 'items'])->name('low-stock-snapshots.items');
        Route::get('/returns', [ReturnReportController::class, 'index'])->name('returns.index');
        Route::get('/returns/data', [ReturnReportController::class, 'data'])->name('returns.data');
        Route::get('/returns/export', [ReturnReportController::class, 'export'])->name('returns.export');
        Route::get('/attendance', [AttendanceReportController::class, 'index'])->name('attendance.index');
        Route::get('/attendance/data', [AttendanceReportController::class, 'data'])->name('attendance.data');
        Route::get('/attendance/export', [AttendanceReportController::class, 'export'])->name('attendance.export');
        Route::get('/replenishment', [ReplenishmentReportController::class, 'index'])->name('replenishment.index');
        Route::get('/replenishment/data', [ReplenishmentReportController::class, 'data'])->name('replenishment.data');
        Route::get('/display-receipts', [DisplayReceiptReportController::class, 'index'])->name('display-receipts.index');
        Route::get('/display-receipts/data', [DisplayReceiptReportController::class, 'data'])->name('display-receipts.data');
        Route::get('/stock-transfers', [StockTransferReportController::class, 'index'])->name('stock-transfers.index');
        Route::get('/stock-transfers/data', [StockTransferReportController::class, 'data'])->name('stock-transfers.data');
        Route::get('/stock-transfers/chart-data', [StockTransferReportController::class, 'chartData'])->name('stock-transfers.chart-data');
        Route::get('/gb-koli', [GbKoliReportController::class, 'index'])->name('gb-koli.index');
        Route::get('/gb-koli/data', [GbKoliReportController::class, 'data'])->name('gb-koli.data');
        Route::get('/gb-koli/items/{item}/units', [GbKoliReportController::class, 'units'])->name('gb-koli.units');
        Route::post('/gb-koli/units', [GbKoliReportController::class, 'update'])->name('gb-koli.update');
        Route::get('/stock-balance', [StockBalanceReportController::class, 'index'])->name('stock-balance.index');
        Route::get('/stock-balance/data', [StockBalanceReportController::class, 'data'])->name('stock-balance.data');
        Route::get('/stock-balance/export', [StockBalanceReportController::class, 'export'])->name('stock-balance.export');
        Route::get('/stock-opname', [StockOpnameReportController::class, 'index'])->name('stock-opname.index');
        Route::get('/stock-opname/data', [StockOpnameReportController::class, 'data'])->name('stock-opname.data');
        Route::get('/stock-opname/sku-diff', [StockOpnameReportController::class, 'diffSku'])->name('stock-opname.diff-sku');
        Route::get('/stock-opname/export', [StockOpnameReportController::class, 'export'])->name('stock-opname.export');
    });

    Route::prefix('attendance')->as('attendance.')->group(function () {
        Route::get('/', [AttendanceController::class, 'index'])->name('index');
        Route::get('/employees', [AttendanceController::class, 'sectionPage'])->defaults('section', 'employees')->name('employees.index');
        Route::get('/devices', [AttendanceController::class, 'sectionPage'])->defaults('section', 'devices')->name('devices.index');
        Route::get('/fingerprints', [AttendanceController::class, 'sectionPage'])->defaults('section', 'fingerprints')->name('fingerprints.index');
        Route::get('/shifts', [AttendanceController::class, 'sectionPage'])->defaults('section', 'shifts')->name('shifts.index');
        Route::get('/schedules', [AttendanceController::class, 'sectionPage'])->defaults('section', 'schedules')->name('schedules.index');
        Route::get('/holidays', [AttendanceController::class, 'sectionPage'])->defaults('section', 'holidays')->name('holidays.index');
        Route::get('/templates', [AttendanceController::class, 'sectionPage'])->defaults('section', 'templates')->name('templates.index');
        Route::get('/leaves', [AttendanceController::class, 'sectionPage'])->defaults('section', 'leaves')->name('leaves.index');
        Route::get('/raw-logs', [AttendanceController::class, 'sectionPage'])->defaults('section', 'raw_logs')->name('raw-logs.index');
        Route::get('/attendances', [AttendanceController::class, 'sectionPage'])->defaults('section', 'attendances')->name('attendances.index');
        Route::get('/overtime', [AttendanceController::class, 'overtimeIndex'])->name('overtime.index');
        Route::get('/overtime/data', [AttendanceController::class, 'overtimeData'])->name('overtime.data');
        Route::post('/overtime/bulk-approve', [AttendanceController::class, 'bulkApproveOvertime'])->name('overtime.bulk-approve');
        Route::post('/overtime/bulk-reject', [AttendanceController::class, 'bulkRejectOvertime'])->name('overtime.bulk-reject');
        Route::get('/live-display', [AttendanceController::class, 'liveDisplay'])->name('live-display.index');
        Route::get('/live-display/feed', [AttendanceController::class, 'liveDisplayFeed'])->name('live-display.feed');
        Route::get('/absences', [AttendanceController::class, 'absencesIndex'])->name('absences.index');
        Route::get('/absences/data', [AttendanceController::class, 'absencesData'])->name('absences.data');
        Route::get('/absences/export', [AttendanceController::class, 'exportAbsences'])->name('absences.export');
        Route::get('/employee-schedule', [AttendanceController::class, 'employeeSchedule'])->name('employee-schedule.index');
        Route::get('/employees/data', [AttendanceController::class, 'employeesData'])->name('employees.data');
        Route::get('/employees/export', [AttendanceController::class, 'exportEmployees'])->name('employees.export');
        Route::get('/employees/import-template', [AttendanceController::class, 'downloadEmployeesImportTemplate'])->name('employees.import-template');
        Route::post('/employees', [AttendanceController::class, 'storeEmployee'])->name('employees.store');
        Route::post('/employees/import', [AttendanceController::class, 'importEmployees'])->name('employees.import');
        Route::put('/employees/{employee}', [AttendanceController::class, 'updateEmployee'])->name('employees.update');
        Route::delete('/employees/{employee}', [AttendanceController::class, 'destroyEmployee'])->name('employees.destroy');
        Route::get('/positions/data', [AttendanceController::class, 'positionsData'])->name('positions.data');
        Route::post('/positions', [AttendanceController::class, 'storePosition'])->name('positions.store');
        Route::put('/positions/{position}', [AttendanceController::class, 'updatePosition'])->name('positions.update');
        Route::delete('/positions/{position}', [AttendanceController::class, 'destroyPosition'])->name('positions.destroy');
        Route::get('/devices/data', [AttendanceController::class, 'devicesData'])->name('devices.data');
        Route::post('/devices', [AttendanceController::class, 'storeDevice'])->name('devices.store');
        Route::put('/devices/{device}', [AttendanceController::class, 'updateDevice'])->name('devices.update');
        Route::delete('/devices/{device}', [AttendanceController::class, 'destroyDevice'])->name('devices.destroy');
        Route::get('/fingerprints/data', [AttendanceController::class, 'fingerprintsData'])->name('fingerprints.data');
        Route::post('/fingerprints', [AttendanceController::class, 'storeFingerprint'])->name('fingerprints.store');
        Route::put('/fingerprints/{fingerprint}', [AttendanceController::class, 'updateFingerprint'])->name('fingerprints.update');
        Route::delete('/fingerprints/{fingerprint}', [AttendanceController::class, 'destroyFingerprint'])->name('fingerprints.destroy');
        Route::get('/shifts/data', [AttendanceController::class, 'shiftsData'])->name('shifts.data');
        Route::get('/shifts/export', [AttendanceController::class, 'exportShifts'])->name('shifts.export');
        Route::post('/shifts', [AttendanceController::class, 'storeShift'])->name('shifts.store');
        Route::post('/shifts/import', [AttendanceController::class, 'importShifts'])->name('shifts.import');
        Route::put('/shifts/{shift}', [AttendanceController::class, 'updateShift'])->name('shifts.update');
        Route::delete('/shifts/{shift}', [AttendanceController::class, 'destroyShift'])->name('shifts.destroy');
        Route::get('/schedules/data', [AttendanceController::class, 'schedulesData'])->name('schedules.data');
        Route::get('/schedules/export', [AttendanceController::class, 'exportSchedules'])->name('schedules.export');
        Route::get('/schedules/import-template', [AttendanceController::class, 'downloadSchedulesImportTemplate'])->name('schedules.import-template');
        Route::get('/schedules/calendar-events', [AttendanceController::class, 'calendarEvents'])->name('schedules.calendar-events');
        Route::post('/schedules', [AttendanceController::class, 'storeSchedule'])->name('schedules.store');
        Route::post('/schedules/import', [AttendanceController::class, 'importSchedules'])->name('schedules.import');
        Route::put('/schedules/{schedule}', [AttendanceController::class, 'updateSchedule'])->name('schedules.update');
        Route::delete('/schedules/{schedule}', [AttendanceController::class, 'destroySchedule'])->name('schedules.destroy');
        Route::get('/holidays/data', [AttendanceController::class, 'holidaysData'])->name('holidays.data');
        Route::post('/holidays', [AttendanceController::class, 'storeHoliday'])->name('holidays.store');
        Route::put('/holidays/{holiday}', [AttendanceController::class, 'updateHoliday'])->name('holidays.update');
        Route::delete('/holidays/{holiday}', [AttendanceController::class, 'destroyHoliday'])->name('holidays.destroy');
        Route::get('/templates/data', [AttendanceController::class, 'templatesData'])->name('templates.data');
        Route::get('/templates/export', [AttendanceController::class, 'exportTemplates'])->name('templates.export');
        Route::post('/templates', [AttendanceController::class, 'storeTemplate'])->name('templates.store');
        Route::post('/templates/import', [AttendanceController::class, 'importTemplates'])->name('templates.import');
        Route::put('/templates/{template}', [AttendanceController::class, 'updateTemplate'])->name('templates.update');
        Route::delete('/templates/{template}', [AttendanceController::class, 'destroyTemplate'])->name('templates.destroy');
        Route::post('/templates/assign', [AttendanceController::class, 'assignTemplate'])->name('templates.assign');
        Route::get('/leaves/data', [AttendanceController::class, 'leavesData'])->name('leaves.data');
        Route::post('/leaves', [AttendanceController::class, 'storeLeave'])->name('leaves.store');
        Route::get('/leaves/{leave}/proof-image', [AttendanceController::class, 'leaveProofImage'])->name('leaves.proof-image');
        Route::post('/leaves/{leave}/approve', [AttendanceController::class, 'approveLeave'])->name('leaves.approve');
        Route::post('/leaves/{leave}/reject', [AttendanceController::class, 'rejectLeave'])->name('leaves.reject');
        Route::put('/leaves/{leave}', [AttendanceController::class, 'updateLeave'])->name('leaves.update');
        Route::delete('/leaves/{leave}', [AttendanceController::class, 'destroyLeave'])->name('leaves.destroy');
        Route::get('/raw-logs/data', [AttendanceController::class, 'rawLogsData'])->name('raw-logs.data');
        Route::post('/raw-logs', [AttendanceController::class, 'storeRawLog'])->name('raw-logs.store');
        Route::put('/raw-logs/{rawLog}', [AttendanceController::class, 'updateRawLog'])->name('raw-logs.update');
        Route::delete('/raw-logs/{rawLog}', [AttendanceController::class, 'destroyRawLog'])->name('raw-logs.destroy');
        Route::get('/attendances/data', [AttendanceController::class, 'attendancesData'])->name('attendances.data');
        Route::get('/attendances/export', [AttendanceController::class, 'exportAttendances'])->name('attendances.export');
        Route::post('/attendances/{attendance}/overtime/approve', [AttendanceController::class, 'approveOvertime'])->name('attendances.overtime.approve');
        Route::post('/attendances/{attendance}/overtime/reject', [AttendanceController::class, 'rejectOvertime'])->name('attendances.overtime.reject');
        Route::put('/attendances/{attendance}', [AttendanceController::class, 'updateAttendance'])->name('attendances.update');
        Route::delete('/attendances/{attendance}', [AttendanceController::class, 'destroyAttendance'])->name('attendances.destroy');
        Route::get('/machine-logs', [AttendanceController::class, 'machineLogsIndex'])->name('machine-logs.index');
        Route::get('/machine-logs/summary', [AttendanceController::class, 'machineLogsSummary'])->name('machine-logs.summary');
        Route::get('/machine-logs/data', [AttendanceController::class, 'machineLogsData'])->name('machine-logs.data');
    });
});
