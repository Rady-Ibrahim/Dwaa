<?php

use App\Http\Controllers\Api\ActivationController;
use App\Http\Controllers\Api\Admin\ActivationCodeController;
use App\Http\Controllers\Api\Admin\AnalyticsController;
use App\Http\Controllers\Api\Admin\MappingController;
use App\Http\Controllers\Api\Admin\SearchLogsController;
use App\Http\Controllers\Api\Admin\SupplierController;
use App\Http\Controllers\Api\Admin\UploadController;
use App\Http\Controllers\Api\Admin\UserAdminController;
use App\Http\Controllers\Api\Admin\UserDevicesController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClientExcelSearchController;
use App\Http\Controllers\Api\ClientFileCompareController;
use App\Http\Controllers\Api\ClientPlatformCompareController;
use App\Http\Controllers\Api\ClientProductsController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\PasswordController;
use App\Http\Controllers\Api\RankingController;
use App\Http\Controllers\Api\SavedComparisonController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SuppliersTodayController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:api/login');

Route::middleware(['auth:sanctum', 'token.usage'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('throttle:60,1');
    Route::get('/me', [AuthController::class, 'me']);

    Route::middleware(['is_active'])->group(function () {
        Route::post('/password', [PasswordController::class, 'update']);
    });

    Route::middleware(['role:client'])->group(function () {
        Route::post('/activate', [ActivationController::class, 'activate']);
    });

    Route::middleware(['is_active', 'role:client', 'subscription_valid'])->group(function () {
        Route::get('/search', [SearchController::class, 'index'])->middleware('throttle:api/search');
        Route::post('/search/from-excel', ClientExcelSearchController::class);
        Route::get('/favorites', [FavoriteController::class, 'index']);
        Route::post('/favorites', [FavoriteController::class, 'store']);
        Route::delete('/favorites/{product}', [FavoriteController::class, 'destroy']);

        Route::post('/compare-files', ClientFileCompareController::class);
        Route::post('/compare-platform-file', ClientPlatformCompareController::class);
        Route::get('/compare-platform-uploads', [ClientPlatformCompareController::class, 'uploads']);
        Route::post('/compare-file-to-upload', [ClientPlatformCompareController::class, 'fileToUpload']);
        Route::post('/compare-uploads', [ClientPlatformCompareController::class, 'uploadsCompare']);
        Route::post('/compare-platform-export', [ClientPlatformCompareController::class, 'exportExcel']);
        Route::get('/saved-comparisons', [SavedComparisonController::class, 'index']);
        Route::post('/saved-comparisons', [SavedComparisonController::class, 'store']);
        Route::get('/saved-comparisons/{saved_comparison}', [SavedComparisonController::class, 'show']);
        Route::get('/saved-comparisons/{saved_comparison}/export', [SavedComparisonController::class, 'export']);
        Route::delete('/saved-comparisons/{saved_comparison}', [SavedComparisonController::class, 'destroy']);

        Route::get('/products', [ClientProductsController::class, 'index'])->middleware('throttle:api/products');

        Route::get('/ranking', [RankingController::class, 'index']);
        Route::post('/ranking/refresh', [RankingController::class, 'refresh']);
        Route::get('/suppliers/today', [SuppliersTodayController::class, 'index']);
    });

    Route::middleware(['is_active', 'role:admin'])->prefix('admin')->group(function () {
        Route::get('/users', [UserAdminController::class, 'index']);
        Route::post('/users', [UserAdminController::class, 'store']);
        Route::put('/users/{user}', [UserAdminController::class, 'update']);
        Route::delete('/users/{user}', [UserAdminController::class, 'destroy']);

        // إدارة أجهزة المستخدمين
        Route::get('/users/{user}/devices', [UserDevicesController::class, 'index']);
        Route::delete('/users/{user}/devices', [UserDevicesController::class, 'destroyAll']);
        Route::delete('/users/{user}/devices/{device}', [UserDevicesController::class, 'destroy']);

        Route::get('/suppliers', [SupplierController::class, 'index']);
        Route::post('/suppliers', [SupplierController::class, 'store']);
        Route::put('/suppliers/{supplier}', [SupplierController::class, 'update']);
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy']);

        Route::post('/uploads', [UploadController::class, 'store']);
        Route::get('/uploads/{upload}', [UploadController::class, 'show']);

        Route::get('/mapping', [MappingController::class, 'index']);
        Route::get('/mapping/products/search', [MappingController::class, 'productSearch']);
        Route::post('/mapping/{unmatched_product}/link', [MappingController::class, 'link']);
        Route::post('/mapping/{unmatched_product}/create', [MappingController::class, 'create']);
        Route::post('/mapping/{unmatched_product}/ignore', [MappingController::class, 'ignore']);
        Route::post('/mapping/bulk-link', [MappingController::class, 'bulkLink']);
        Route::post('/mapping/bulk-ignore', [MappingController::class, 'bulkIgnore']);

        Route::get('/activation-codes', [ActivationCodeController::class, 'index']);
        Route::post('/activation-codes', [ActivationCodeController::class, 'store']);

        Route::get('/analytics/most-searched', [AnalyticsController::class, 'mostSearched']);
        Route::get('/analytics/search-by-user', [AnalyticsController::class, 'searchVolumeByUser']);
        Route::get('/analytics/popular-products', [AnalyticsController::class, 'popularProducts']);
        Route::get('/analytics/searches-no-results', [AnalyticsController::class, 'searchesNoResults']);
        Route::get('/analytics/searches-no-offers', [AnalyticsController::class, 'searchesNoOffers']);
        Route::get('/analytics/comparisons-by-user', [AnalyticsController::class, 'comparisonsByUser']);
        Route::get('/analytics/search-logs', [SearchLogsController::class, 'index']);
        Route::get('/analytics/users/{user}/search-logs', [SearchLogsController::class, 'userHistory']);
    });
});
