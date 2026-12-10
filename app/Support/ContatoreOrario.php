<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Contatori atomici per ora di calendario (UTC), per tetti e allarmi globali. Chiave = nome + ora: allo scoccare
 * dell'ora si riparte da zero. `Cache::add` + `Cache::increment` sono atomici sia sulla cache `array` sia su `database`.
 */
class ContatoreOrario
{
    /**
     * Incrementa il contatore dell'ora corrente. Restituisce [nuovo valore, da segnalare]: da segnalare e' vero solo per
     * la prima richiesta dell'ora che porta il valore oltre $soglia (un solo avviso all'ora). L'ora si legge una volta
     * sola, quindi incremento e segnale stanno nella stessa ora anche a cavallo dello scoccare.
     *
     * @return array{0: int, 1: bool}
     */
    public static function incrementa(string $nome, int $soglia): array
    {
        $ora = now('UTC')->format('YmdH');
        $chiave = 'ora:'.$nome.':'.$ora;
        Cache::add($chiave, 0, 7200);
        $valore = (int) Cache::increment($chiave);

        return [$valore, $valore > $soglia && Cache::add('ora:'.$nome.':segnalato:'.$ora, 1, 7200)];
    }
}
