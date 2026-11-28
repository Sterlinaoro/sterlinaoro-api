<?php

namespace App\Providers;

use App\Auth\LoginCodeService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Richiesta del codice di accesso: 5 all'ora per email e 20 all'ora per IP.
        RateLimiter::for('auth-code', fn (Request $request) => [
            Limit::perHour(5)->by('email:'.LoginCodeService::normalize($request->input('email'))),
            Limit::perHour(20)->by('ip:'.$request->ip()),
        ]);

        // Creazione di installazioni anonime: 10 all'ora per IP.
        RateLimiter::for('installations', fn (Request $request) => Limit::perHour(10)->by('ip:'.$request->ip()));

        // Richieste di quotazione: 5 all'ora per utente.
        RateLimiter::for('quotes', fn (Request $request) => Limit::perHour(5)->by('user:'.$request->user()?->id));
    }
}
