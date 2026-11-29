<?php

namespace App\Console\Commands;

use App\Models\Installation;
use Illuminate\Console\Command;

class PruneInstallations extends Command
{
    protected $signature = 'installations:prune';

    protected $description = 'Cancella le installazioni senza contatti da più di 180 giorni';

    public function handle(): int
    {
        // last_seen_on è una data (Y-m-d, UTC): il confronto tra stringhe segue l'ordine delle date.
        $limit = now('UTC')->subDays(180)->toDateString();

        $count = Installation::query()->where('last_seen_on', '<', $limit)->delete();

        $this->info("Installazioni cancellate: {$count}");

        return self::SUCCESS;
    }
}
