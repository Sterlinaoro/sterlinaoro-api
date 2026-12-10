<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InstallationController;
use App\Http\Controllers\PriceController;
use App\Http\Controllers\QuoteRequestController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/health', HealthController::class)->middleware('throttle:health');

    Route::post('/auth/code', [AuthController::class, 'code'])->middleware('throttle:auth-code');
    Route::post('/auth/verify', [AuthController::class, 'verify'])->middleware('throttle:auth-verify');

    Route::post('/installations', [InstallationController::class, 'store'])
        ->middleware('throttle:installations')->name('installations.store');

    // Limite per IP prima dell'autenticazione: frena anche i tentativi con credenziali sbagliate.
    Route::middleware(['throttle:installation-api', 'auth.installation'])->group(function () {
        Route::delete('/installation', [InstallationController::class, 'destroy']);
        Route::put('/installation/push-token', [InstallationController::class, 'pushToken']);
        Route::get('/installation/thresholds', [InstallationController::class, 'showThresholds']);
        Route::put('/installation/thresholds', [InstallationController::class, 'updateThresholds']);
    });

    Route::middleware(['auth:sanctum', 'throttle:account-api'])->group(function () {
        Route::get('/account', [AccountController::class, 'show']);
        Route::delete('/account', [AccountController::class, 'destroy']);
        Route::post('/auth/logout', [AccountController::class, 'logout']);

        Route::get('/prices/latest', [PriceController::class, 'latest']);
        Route::get('/prices/history', [PriceController::class, 'history']);

        Route::get('/catalog', [CatalogController::class, 'show'])->name('catalog.show');

        // Unica rotta che può ricevere dati di portafoglio (esente da reject.portfolio).
        Route::post('/quote-requests', [QuoteRequestController::class, 'store'])
            ->middleware('throttle:quotes')->name('quote-requests.store');
    });
});
