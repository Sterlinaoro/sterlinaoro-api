<?php

namespace App\Providers;

use App\Auth\LoginCodeService;
use App\Auth\TokenIdle;
use App\Support\ChiaveLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Numeri brevi nel JSON (107.44, non 107.4399999…) qualunque sia l'impostazione dell'hosting: SiteGround usa
        // serialize_precision = 100 invece del valore predefinito di PHP (-1).
        ini_set('serialize_precision', '-1');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->ensureRealMailerInProduction();

        // S1: il token vale solo se usato (o creato) negli ultimi STO_TOKEN_IDLE_DAYS giorni. Sanctum aggiorna
        // last_used_at a ogni uso (config 'sanctum.last_used_at' non impostata = attivo), dopo questo controllo.
        Sanctum::authenticateAccessTokensUsing(fn ($token, bool $valido) => $valido && TokenIdle::isActive($token));

        // Richiesta del codice di accesso: 5 all'ora per email e 20 all'ora per IP (IPv6 per /64); per IPv6 anche
        // 80 all'ora sulla /48 (4 volte la /64). IPv4: nessun livello in piu.
        RateLimiter::for('auth-code', fn (Request $request) => array_filter([
            Limit::perHour(5)->by(ChiaveLimiter::per('email', LoginCodeService::normalize($request->input('email')))),
            Limit::perHour(20)->by(ChiaveLimiter::perIp($request->ip())),
            ($rete = ChiaveLimiter::perIp48($request->ip())) ? Limit::perHour(80)->by($rete) : null,
        ]));

        // Verifica del codice (API e pagina di cancellazione): 30 all'ora per IP (IPv6 per /64) e, per IPv6, 120 all'ora
        // sulla /48.
        RateLimiter::for('auth-verify', fn (Request $request) => array_filter([
            Limit::perHour(30)->by(ChiaveLimiter::perIp($request->ip())),
            ($rete = ChiaveLimiter::perIp48($request->ip())) ? Limit::perHour(120)->by($rete) : null,
        ]));

        // Creazione di installazioni anonime: 10 all'ora per IP.
        RateLimiter::for('installations', fn (Request $request) => Limit::perHour(10)->by(ChiaveLimiter::perIp($request->ip())));

        // Rotte dell'installazione (soglie, codice push, cancellazione): 60 al minuto per IP. Solo per IP: una chiave
        // per installazione o per utente legherebbe le richieste a un'identità.
        RateLimiter::for('installation-api', fn (Request $request) => Limit::perMinute(60)->by(ChiaveLimiter::perIp($request->ip())));

        // Rotte con il token dell'account (Sanctum): 60 al minuto per utente. Frena l'amplificazione verso WordPress.
        RateLimiter::for('account-api', fn (Request $request) => Limit::perMinute(60)->by(ChiaveLimiter::per('user', (string) $request->user()?->id)));

        // Richieste di quotazione: 5 all'ora per utente.
        RateLimiter::for('quotes', fn (Request $request) => Limit::perHour(5)->by(ChiaveLimiter::per('user', (string) $request->user()?->id)));
    }

    /**
     * Con il mailer `log` l'email interna di quotazione (dati personali) finirebbe in laravel.log; con `array`
     * nessuna email partirebbe e la rete di sicurezza del 502 non scatterebbe mai; `failover`, `sendmail` e gli altri
     * possono ricadere su `log`: in produzione si accetta solo `smtp` (anche ZeptoMail passa da lì).
     */
    private function ensureRealMailerInProduction(): void
    {
        if ($this->app->environment('production') && config('mail.default') !== 'smtp') {
            throw new RuntimeException(
                'Mailer "'.config('mail.default').'" non ammesso in produzione: configurare MAIL_MAILER=smtp nel file .env.'
            );
        }
    }
}
