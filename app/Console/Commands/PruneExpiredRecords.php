<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneExpiredRecords extends Command
{
    protected $signature = 'expired-records:prune';

    protected $description = 'Cancella le righe scadute di cache (limiter), lock e sessioni';

    public function handle(): int
    {
        // Lo store `database` cancella una riga scaduta solo quando la stessa chiave viene riletta: senza questo
        // comando le righe dei limiter (derivate da email e IP) resterebbero per sempre. Le sessioni scadute si
        // cancellano altrimenti solo con la lotteria del 2% sulle richieste web.
        $adesso = now()->timestamp;
        $inizioSessioni = now()->subMinutes((int) config('session.lifetime'))->timestamp;

        $cache = DB::table(config('cache.stores.database.table', 'cache'))->where('expiration', '<', $adesso)->delete();
        $lock = DB::table(config('cache.stores.database.lock_table') ?? 'cache_locks')->where('expiration', '<', $adesso)->delete();
        $sessioni = DB::table(config('session.table', 'sessions'))->where('last_activity', '<', $inizioSessioni)->delete();

        $this->info("Righe di cache cancellate: {$cache}");
        $this->info("Lock scaduti cancellati: {$lock}");
        $this->info("Sessioni scadute cancellate: {$sessioni}");

        return self::SUCCESS;
    }
}
