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
        $this->ensureSafeConfigInProduction();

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

        // Controllo di salute: 60 al minuto per IP (senza limite ogni richiesta con un campo vietato scriverebbe nel log).
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(60)->by(ChiaveLimiter::perIp($request->ip())));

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
     * In produzione il servizio non parte con una configurazione pericolosa.
     *
     * Mailer: con `log` l'email interna di quotazione (dati personali) finirebbe in laravel.log; con `array`
     * nessuna email partirebbe e la rete di sicurezza del 502 non scatterebbe mai; `failover`, `sendmail` e gli altri
     * possono ricadere su `log`: si accetta solo `smtp` (anche ZeptoMail passa da lì).
     * Debug acceso: le pagine di errore mostrerebbero configurazione e segreti. URL non https (WordPress, Zoho):
     * token e dati in chiaro. Token Expo vuoto: le push partirebbero senza autenticazione. Versione minima dell'app non x.y.z: il controllo si spegnerebbe in silenzio.
     * I messaggi nominano solo le variabili, mai i valori.
     */
    private function ensureSafeConfigInProduction(): void
    {
        if (! $this->app->environment('production')) {
            return;
        }

        if (config('mail.default') !== 'smtp') {
            throw new RuntimeException(
                'Mailer "'.config('mail.default').'" non ammesso in produzione: configurare MAIL_MAILER=smtp nel file .env.'
            );
        }

        if (config('app.debug')) {
            throw new RuntimeException('APP_DEBUG acceso non ammesso in produzione: configurare APP_DEBUG=false nel file .env.');
        }

        foreach ([
            'sterlinaoro.wp_base_url' => 'STO_WP_BASE_URL',
            'sterlinaoro.zoho.accounts_url' => 'STO_ZOHO_ACCOUNTS_URL',
            'sterlinaoro.zoho.api_domain' => 'STO_ZOHO_API_DOMAIN',
        ] as $chiave => $variabile) {
            if (! str_starts_with((string) config($chiave), 'https://')) {
                throw new RuntimeException("{$variabile} deve essere un indirizzo https:// in produzione.");
            }
        }

        if (blank(config('sterlinaoro.expo_access_token'))) {
            throw new RuntimeException('STO_EXPO_ACCESS_TOKEN vuoto non ammesso in produzione: configurarlo nel file .env.');
        }

        // Versione minima dell'app: un valore come 'v1.1.0' non verrebbe mai riconosciuto e spegnerebbe il controllo senza avvisi.
        $minima = (string) config('sterlinaoro.min_app_version');
        if ($minima !== '' && preg_match('/^\d+\.\d+\.\d+\z/', $minima) !== 1) {
            throw new RuntimeException('STO_MIN_APP_VERSION non valida: lasciarla vuota oppure scrivere x.y.z con soli numeri (ad esempio 1.2.0).');
        }
    }
}
