<?php

namespace App\Support;

use RuntimeException;

/**
 * Chiave dei rate limiter: HMAC al posto del valore in chiaro. Le righe della tabella `cache` conservano solo
 * md5(nome.chiave): con email e IP in chiaro nella chiave sarebbero reversibili (dizionario, 2^32 IPv4);
 * con l'HMAC servirebbe anche APP_KEY.
 */
class ChiaveLimiter
{
    public static function per(string $tipo, string $valore): string
    {
        $chiave = (string) config('app.key');

        // Senza chiave l'HMAC tornerebbe reversibile: meglio fermarsi.
        if ($chiave === '') {
            throw new RuntimeException('APP_KEY vuota: impossibile calcolare le chiavi dei limiter.');
        }

        return hash_hmac('sha256', $tipo.':'.$valore, $chiave);
    }

    /**
     * Chiave per IP: IPv4 intero, IPv6 raggruppato per /64 (un solo host ha di norma un /64 intero a disposizione,
     * quindi per indirizzo singolo il limite sarebbe aggirabile). Gli IPv6 mappati su IPv4 contano come l'IPv4.
     */
    public static function perIp(?string $ip): string
    {
        return self::per('ip', self::rete($ip));
    }

    /**
     * Secondo livello per le reti IPv6 grandi: chiave sulla /48 (un'organizzazione ha di norma una /48 con 65536 /64).
     * IPv4, IPv6 mappati su IPv4 e indirizzi non validi non hanno un secondo livello: null.
     */
    public static function perIp48(?string $ip): ?string
    {
        $binario = $ip === null ? false : @inet_pton($ip);

        if ($binario === false || strlen($binario) !== 16 || str_starts_with($binario, str_repeat("\0", 10)."\xff\xff")) {
            return null;
        }

        return self::per('ip48', inet_ntop(substr($binario, 0, 6).str_repeat("\0", 10)).'/48');
    }

    private static function rete(?string $ip): string
    {
        $binario = $ip === null ? false : @inet_pton($ip);

        if ($binario === false) {
            return 'sconosciuto';
        }

        if (strlen($binario) === 4) {
            return inet_ntop($binario);
        }

        // ::ffff:a.b.c.d
        if (str_starts_with($binario, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop(substr($binario, 12));
        }

        return inet_ntop(substr($binario, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
