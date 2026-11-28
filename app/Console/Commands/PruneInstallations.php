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
        $limit = now()->subDays(180);

        $count = Installation::query()
            ->where(fn ($q) => $q->where('last_seen_at', '<', $limit)
                ->orWhere(fn ($q) => $q->whereNull('last_seen_at')->where('created_at', '<', $limit)))
            ->delete();

        $this->info("Installazioni cancellate: {$count}");

        return self::SUCCESS;
    }
}
