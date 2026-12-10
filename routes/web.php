<?php

use App\Http\Controllers\AccountDeletionPageController;
use Illuminate\Support\Facades\Route;

// Pagina pubblica di cancellazione account (richiesta da Google Play). Il servizio e' per il resto solo API.
Route::get('/cancella-account', [AccountDeletionPageController::class, 'show'])->name('account-deletion.show');
Route::post('/cancella-account/codice', [AccountDeletionPageController::class, 'sendCode'])
    ->middleware('throttle:auth-code')->name('account-deletion.code');
Route::post('/cancella-account/conferma', [AccountDeletionPageController::class, 'confirm'])
    ->middleware('throttle:auth-verify')->name('account-deletion.confirm');
