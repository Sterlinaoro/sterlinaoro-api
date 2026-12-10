<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Contatori atomici per ora di calendario (UTC), per tetti e allarmi globali. Chiave = nome + ora: allo scoccare
 * dell'ora si riparte da zero. `Cache::add` + `Cache::increment` sono atomici sia sulla cache `array` sia su `database`.
 */
class ContatoreOrario
{
    /** Incrementa il contatore dell'ora corrente e restituisce il nuovo valore. */
    public static function incrementa(string $nome): int
    {
        $chiave = self::chiave($nome);
        Cache::add($chiave, 0, 7200);

        return (int) Cache::increment($chiave);
    }

    /** Vero per la prima richiesta dell'ora per questo nome: serve a registrare un evento al massimo una volta all'ora. */
    public static function primaVoltaInquestOra(string $nome): bool
    {
        return Cache::add(self::chiave($nome.':segnalato'), 1, 7200);
    }

    private static function chiave(string $nome): string
    {
        return 'ora:'.$nome.':'.now('UTC')->format('YmdH');
    }
}
