<?php

namespace App\Support;

/**
 * Parametro anti-cache per le chiamate a WordPress. In produzione la cache di SiteGround serve gli indirizzi senza
 * parametri anche per oltre un'ora, nonostante Cache-Control max-age=180 (16/12: ultimo prezzo fermo mentre il sito ne
 * salvava uno ogni 2 minuti). Un valore diverso a ogni chiamata, come il JS del sito (?_=Date.now()), arriva sempre a
 * WordPress. Le rotte di WordPress ignorano i parametri che non dichiarano.
 */
final class AntiCache
{
    /** @return array{_: string} millisecondi correnti (orologio reale, non quello dei test) */
    public static function parametro(): array
    {
        return ['_' => (string) (int) (microtime(true) * 1000)];
    }
}
