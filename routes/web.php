<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogImportController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CoverageMapController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PosTerminalController;
use App\Http\Controllers\PricingRuleController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseReceiptController;
use App\Http\Controllers\RestockController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SupervisorController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ZoneOrderController;
use Illuminate\Support\Facades\Route;

// Autenticación (Etapa 4A)
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/profile/offline-pin', [UserController::class, 'updateOwnPin'])->name('profile.offline-pin');

    // Administración de usuarios, roles, sucursales y PIN offline (Admin del Sistema y Gerente General)
    Route::middleware('role:admin|gerente_general')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    });

    // Panel Supervisor global / por sucursal + estadísticas ABC y sugerencia a proveedores
    Route::middleware('role:admin|gerente_general|gerente_sucursal|estadisticas_pedidos|compras')->group(function () {
        Route::get('/supervisor', [SupervisorController::class, 'index'])->name('supervisor.index');
    });

    Route::get('/locations', [LocationController::class, 'index'])->name('locations.index');
    Route::post('/locations', [LocationController::class, 'store'])->middleware('role:admin|gerente_general')->name('locations.store');
    Route::post('/suppliers', [LocationController::class, 'storeSupplier'])->middleware('role:admin|gerente_general|estadisticas_pedidos|compras')->name('suppliers.store');
    Route::post('/vehicles', [LocationController::class, 'storeVehicle'])->middleware('role:admin|gerente_general|almacen_jefe')->name('vehicles.store');

    Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

    Route::get('/products', [ProductController::class, 'index'])->name('products.index');
    Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
    Route::post('/products', [ProductController::class, 'store'])->name('products.store');
    Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
    Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
    Route::post('/products/{product}/master-cost', [ProductController::class, 'updateMasterCost'])->name('products.master-cost');
    Route::get('/catalog/barcode-lookup', [ProductController::class, 'barcodeLookup'])->name('catalog.barcode-lookup');

    Route::get('/catalog/import', [CatalogImportController::class, 'index'])->name('catalog.import.index');
    Route::get('/catalog/import/template', [CatalogImportController::class, 'downloadTemplate'])->name('catalog.import.template');
    Route::post('/catalog/import/preview', [CatalogImportController::class, 'preview'])->name('catalog.import.preview');
    Route::post('/catalog/import/select-table', [CatalogImportController::class, 'selectTable'])->name('catalog.import.select-table');
    Route::post('/catalog/import/execute', [CatalogImportController::class, 'execute'])->name('catalog.import.execute');

    Route::get('/pricing-rules', [PricingRuleController::class, 'index'])->name('pricing-rules.index');
    Route::post('/pricing-rules', [PricingRuleController::class, 'saveRule'])->name('pricing-rules.save');
    Route::delete('/pricing-rules/category/{category}', [PricingRuleController::class, 'deleteCategoryRule'])->name('pricing-rules.category.delete');
    Route::post('/pricing-rules/apply-bulk', [PricingRuleController::class, 'applyBulk'])->name('pricing-rules.apply-bulk');

    Route::get('/purchases', [PurchaseReceiptController::class, 'index'])->name('purchases.index');
    Route::post('/purchases', [PurchaseReceiptController::class, 'store'])->name('purchases.store');
    Route::post('/purchases/parse-invoice', [PurchaseReceiptController::class, 'parseInvoice'])->name('purchases.parse-invoice');

    Route::get('/transfers', [StockTransferController::class, 'index'])->name('transfers.index');
    Route::post('/transfers', [StockTransferController::class, 'store'])->name('transfers.store');
    Route::post('/transfers/{transfer}/dispatch', [StockTransferController::class, 'dispatch'])->name('transfers.dispatch');
    Route::post('/transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->name('transfers.receive');

    Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
    Route::post('/inventory/adjust', [InventoryController::class, 'adjust'])->name('inventory.adjust');

    // Etapa 2: Vendedores de Zona (Offline), Surtido en Almacén, Clientes, Pagos y Entregas
    Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
    Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
    Route::put('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
    Route::post('/zones', [CustomerController::class, 'storeZone'])->name('zones.store');

    Route::get('/zona', [ZoneOrderController::class, 'zonaApp'])->name('zona.app');
    Route::post('/zona/orders', [ZoneOrderController::class, 'storeOrder'])->name('zona.orders.store');

    Route::get('/coverage-map', [CoverageMapController::class, 'index'])->name('coverage-map.index');

    Route::get('/warehouse/fulfillment', [ZoneOrderController::class, 'fulfillment'])->name('warehouse.fulfillment');
    Route::get('/orders', [ZoneOrderController::class, 'orders'])->name('orders.index');
    Route::get('/collections', [ZoneOrderController::class, 'collections'])->name('collections.index');

    Route::post('/orders/{order}/start-picking', [ZoneOrderController::class, 'startPicking'])->name('orders.start-picking');
    Route::post('/orders/{order}/complete-picking', [ZoneOrderController::class, 'completePicking'])->name('orders.complete-picking');
    Route::post('/orders/{order}/dispatch', [ZoneOrderController::class, 'dispatchOrder'])->name('orders.dispatch');
    Route::post('/orders/{order}/deliver', [ZoneOrderController::class, 'deliverOrder'])->name('orders.deliver');
    Route::post('/orders/{order}/payments', [ZoneOrderController::class, 'recordPayment'])->name('orders.payments.store');
    Route::post('/orders/{order}/cancel', [ZoneOrderController::class, 'cancelOrder'])->name('orders.cancel');

    // Etapa 3 + 4B/4E: Punto de Venta (POS), Terminales, Monitor Online/Offline y Verificación de Pagos
    Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
    Route::get('/pos/product-lookup', [PosController::class, 'productLookup'])->name('pos.product-lookup');
    Route::post('/pos/open', [PosController::class, 'openSession'])->name('pos.open');
    Route::post('/pos/sales', [PosController::class, 'storeSale'])->name('pos.sales.store');
    Route::post('/pos/sales/{sale}/flag-discrepancy', [PosController::class, 'flagStockDiscrepancy'])->name('pos.sales.flag-discrepancy');
    Route::post('/pos/sessions/{session}/close', [PosController::class, 'closeSession'])->name('pos.sessions.close');

    Route::get('/pos/terminals', [PosTerminalController::class, 'index'])->name('pos.terminals.index');
    Route::post('/pos/terminals', [PosTerminalController::class, 'store'])->name('pos.terminals.store');
    Route::put('/pos/terminals/{terminal}', [PosTerminalController::class, 'update'])->name('pos.terminals.update');
    Route::post('/pos/terminals/{terminal}/bind-device', [PosTerminalController::class, 'bindDevice'])->name('pos.terminals.bind-device');
    Route::post('/pos/terminals/{terminal}/unbind-device', [PosTerminalController::class, 'unbindDevice'])->name('pos.terminals.unbind-device');
    Route::post('/pos/sales/{sale}/verify-transfer', [PosTerminalController::class, 'verifyTransfer'])->name('pos.sales.verify-transfer');

    // Etapa 4D: Resurtido Sucursal ↔ Matriz, Min/Max y Recomendaciones
    Route::get('/restock', [RestockController::class, 'index'])->name('restock.index');
    Route::post('/restock/min-max', [RestockController::class, 'updateMinMax'])->name('restock.min-max');
    Route::post('/restock/request', [RestockController::class, 'requestToMatriz'])->name('restock.request');
    Route::post('/restock/transfers/{transfer}/dispatch', [RestockController::class, 'dispatchPartial'])->name('restock.dispatch');
});
