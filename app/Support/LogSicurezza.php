<?php

namespace App\Support;

use Illuminate\Http\Request;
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

    public static function avviso(string $messaggio, Request $request, array $contesto = []): void
    {
        Log::warning($messaggio, [
            'rotta' => $request->route()?->uri() ?? 'sconosciuta',
            'ip_hmac' => self::ipHmac($request->ip()),
        ] + $contesto);
    }
}
