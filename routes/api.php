<?php

use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ReceiptController;
use App\Http\Controllers\Api\V1\StockController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Public basic health check (tanpa informasi sensitif server/DB)
    Route::middleware('throttle:api')->get('/health', fn () => response()->json([
        'status' => 'ok',
        'timestamp' => now()->toISOString(),
    ]));

    // Public login endpoint (rate-limited)
    Route::prefix('auth')->group(function (): void {
        Route::middleware('throttle:auth-login')->post('/login', [AuthController::class, 'login']);
    });

    // Seluruh endpoint operasional wajib autentikasi Sanctum + akun aktif
    Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function (): void {
        Route::prefix('auth')->group(function (): void {
            Route::middleware(['owner', 'throttle:auth-register'])->post('/register', [AuthController::class, 'register']);
            Route::get('/me', [AuthController::class, 'me']);
            Route::put('/profile', [AuthController::class, 'updateProfile']);
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::post('/logout-all', [AuthController::class, 'logoutAll']);
        });

        // Dashboard Ringkasan Inventaris
        Route::get('/dashboard/summary', [DashboardController::class, 'summary']);

        // Master Kategori
        Route::apiResource('categories', CategoryController::class);

        // Import Excel hanya dapat dijalankan oleh owner aktif
        Route::middleware('owner')->post('/products/import', [ProductController::class, 'import']);

        // Katalog & Pencarian Produk
        Route::get('/products/lookup', [ProductController::class, 'lookup']);
        Route::get('/backup', [ProductController::class, 'backupIndex']);
        Route::middleware('owner')->post('/products/{id}/restore', [ProductController::class, 'restore']);
        Route::middleware('owner')->delete('/products/{id}/force', [ProductController::class, 'forceDestroy']);
        Route::apiResource('products', ProductController::class);

        // Pergerakan & Riwayat Stok (IN / OUT / OPNAME)
        Route::post('/products/{product}/stock', [StockController::class, 'adjust']);
        Route::get('/products/{product}/stock-logs', [StockController::class, 'productLogs']);
        Route::get('/stock-logs', [StockController::class, 'index']);
        Route::middleware('owner')->put('/stock-logs/{stockLog}', [StockController::class, 'updateLog']);
        Route::middleware('owner')->delete('/stock-logs/{stockLog}', [StockController::class, 'destroyLog']);
        Route::middleware('owner')->post('/stock-logs/{id}/restore', [StockController::class, 'restoreLog']);
        Route::middleware('owner')->delete('/stock-logs/{id}/force', [StockController::class, 'forceDestroyLog']);

        // Scan Faktur -> Cek Duplikasi & Terima Stok Massal
        Route::get('/receipts/exists', [ReceiptController::class, 'exists']);
        Route::middleware('owner')->post('/stock/receive', [ReceiptController::class, 'receive']);

        // Integrasi Layanan AI (FastAPI ML & Gen AI)
        Route::prefix('ai')->group(function (): void {
            Route::middleware('throttle:ai')->post('/classify', [AiController::class, 'classify']);
            Route::middleware('throttle:ai')->post('/generate-description', [AiController::class, 'generateDescription']);
            Route::middleware('throttle:ai')->post('/extract-receipt', [AiController::class, 'extractReceipt']);
            Route::get('/logs', [AiController::class, 'logs']);
        });
    });
});
