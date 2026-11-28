<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/health', HealthController::class);

    Route::post('/auth/code', [AuthController::class, 'code'])->middleware('throttle:auth-code');
    Route::post('/auth/verify', [AuthController::class, 'verify']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/account', [AccountController::class, 'show']);
        Route::delete('/account', [AccountController::class, 'destroy']);
        Route::post('/auth/logout', [AccountController::class, 'logout']);
    });
});
