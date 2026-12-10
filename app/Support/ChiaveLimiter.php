<?php

namespace App\Support;

/**
 * Chiave dei rate limiter: HMAC al posto del valore in chiaro. Le righe della tabella `cache` conservano solo
 * md5(nome.chiave): con email e IP in chiaro nella chiave sarebbero reversibili (dizionario, 2^32 IPv4);
 * con l'HMAC servirebbe anche APP_KEY.
 */
class ChiaveLimiter
{
    public static function per(string $tipo, string $valore): string
    {
        return hash_hmac('sha256', $tipo.':'.$valore, (string) config('app.key'));
    }
}
