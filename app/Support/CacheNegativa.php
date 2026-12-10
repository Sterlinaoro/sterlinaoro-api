<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Cache negativa delle chiamate a WordPress: dopo un errore (rete, timeout, risposta non riuscita) per 60 secondi
 * non si richiama. Un solo posto per la durata e per lo schema «controlla e scrivi».
 */
class CacheNegativa
{
    public const SECONDI = 60;

    /** Vero se la chiamata e' in pausa dopo un errore recente. */
    public static function attiva(string $chiave): bool
    {
        return Cache::has($chiave);
    }

    /** Mette la chiamata in pausa per SECONDI. */
    public static function segna(string $chiave): void
    {
        Cache::put($chiave, true, self::SECONDI);
    }
}
