<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\MasterController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\ProductController;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'success' => true,
        'app' => 'Optik Arjuna & May Way API',
        'status' => 'ok',
        'timestamp' => now()->toIso8601String(),
    ]);
});

// Autentikasi Pengguna
Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);

// Rute yang membutuhkan Bearer Token
Route::middleware('api.token')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/me/company', [AuthController::class, 'updateCompany']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Konfirmasi Pendaftaran User Baru (Admin)
    Route::get('/users/pending', [AuthController::class, 'pendingUsers']);
    Route::post('/users/{id}/approve', [AuthController::class, 'approveUser']);
    Route::delete('/users/{id}/reject', [AuthController::class, 'rejectUser']);

    // 1. Dashboard Monitoring & Analitik
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);
    Route::get('/dashboard/report', [DashboardController::class, 'report']);

    // 2. Master Data & Opsi Visus
    Route::get('/companies', [MasterController::class, 'companies']);
    Route::post('/companies', [MasterController::class, 'storeCompany']);
    Route::put('/companies/{id}', [MasterController::class, 'updateCompany']);
    Route::delete('/companies/{id}', [MasterController::class, 'destroyCompany']);
    Route::get('/master/all', [MasterController::class, 'index']);
    Route::post('/master/suppliers', [MasterController::class, 'storeSupplier']);
    Route::put('/master/suppliers/{id}', [MasterController::class, 'updateSupplier']);
    Route::delete('/master/suppliers/{id}', [MasterController::class, 'destroySupplier']);
    Route::post('/master/categories', [MasterController::class, 'storeCategory']);
    Route::put('/master/categories/{id}', [MasterController::class, 'updateCategory']);
    Route::delete('/master/categories/{id}', [MasterController::class, 'destroyCategory']);
    Route::get('/master/lens-visus-options', [MasterController::class, 'lensVisusOptions']);

    // 3. Manajemen Produk & Inventori
    Route::apiResource('products', ProductController::class);

    // 4. Data Pasien / Pelanggan
    Route::apiResource('customers', CustomerController::class);

    // 5. Kasir POS & Transaksi
    Route::get('/pos/orders', [PosController::class, 'orders']);
    Route::get('/pos/orders/{id}', [PosController::class, 'show']);
    Route::post('/pos/checkout', [PosController::class, 'checkout']);
    Route::put('/pos/orders/{id}', [PosController::class, 'update']);
    Route::delete('/pos/orders/{id}', [PosController::class, 'destroy']);
    Route::post('/pos/orders/{id}/settle', [PosController::class, 'settlePayment']);
    Route::post('/pos/orders/{id}/rating', [PosController::class, 'rateCustomer']);
    Route::put('/pos/orders/{id}/status', [PosController::class, 'updateStatus']);

    // 6. Inventori (IN Penerimaan Barang, Kartu Stok, dan STO)
    Route::get('/inventory/goods-receipts', [InventoryController::class, 'goodsReceipts']);
    Route::post('/inventory/goods-receipts', [InventoryController::class, 'createGoodsReceipt']);
    Route::put('/inventory/goods-receipts/{id}', [InventoryController::class, 'updateGoodsReceipt']);
    Route::delete('/inventory/goods-receipts/{id}', [InventoryController::class, 'destroyGoodsReceipt']);
    Route::get('/inventory/stock-cards/{product_id?}', [InventoryController::class, 'stockCard']);
    Route::get('/inventory/stock-opnames', [InventoryController::class, 'stockOpnames']);
    Route::post('/inventory/stock-opnames', [InventoryController::class, 'createStockOpname']);
    Route::post('/inventory/stock-opnames/{id}/approve', [InventoryController::class, 'approveStockOpname']);
    Route::delete('/inventory/stock-opnames/{id}', [InventoryController::class, 'destroyStockOpname']);
});
