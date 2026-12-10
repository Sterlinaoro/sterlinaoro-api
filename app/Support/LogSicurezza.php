<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Eventi di sicurezza (429, campi di portafoglio rifiutati): un warning ciascuno, con la rotta (il modello dell'URI,
 * mai il percorso reale) e l'IP solo come HMAC troncato a 16 caratteri, come `email_hmac`. Mai email, IP, token,
 * codici o valori ricevuti. Le 401 non si registrano una per una (token non indovinabili: solo rumore).
 */
class LogSicurezza
{
    public static function ipHmac(?string $ip): string
    {
        return substr(ChiaveLimiter::per('log-ip', $ip ?? 'sconosciuto'), 0, 16);
    }

    /**
     * Al massimo una riga al minuto per (messaggio, rotta, chiave di rete: IPv4, o /64 per IPv6, come ChiaveLimiter::perIp) e un tetto orario complessivo (STO_SECURITY_LOG_HOURLY_CAP):
     * un attacco non puo riempire il disco. Oltre il tetto niente righe, tranne una sola all'ora che lo dice (R47).
     */
    public static function avviso(string $messaggio, Request $request, array $contesto = []): void
    {
        $rotta = $request->route()?->uri() ?? 'sconosciuta';
        $ip = self::ipHmac($request->ip());

        // La deduplica usa la chiave di rete dei limitatori (IPv4, o /64 per IPv6): ruotare indirizzi nella stessa /64 non moltiplica le righe.
        $rete = ChiaveLimiter::perIp($request->ip());
        if (! Cache::add('log-sicurezza:'.hash('sha256', $messaggio.'|'.$rotta.'|'.$rete), 1, 60)) {
            return;
        }

        $tetto = (int) config('sterlinaoro.security_log_hourly_cap');
        [$scritte, $sospendi] = ContatoreOrario::incrementa('log-sicurezza', $tetto);
        if ($scritte > $tetto) {
            if ($sospendi) {
                Log::warning("Avvisi di sicurezza sospesi fino all'ora successiva", ['tetto' => $tetto]);
            }

            return;
        }

        Log::warning($messaggio, ['rotta' => $rotta, 'ip_hmac' => $ip] + $contesto);
    }
}
