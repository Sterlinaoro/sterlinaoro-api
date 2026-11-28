<?php

namespace App\Console\Commands;

use App\Models\Price;
use Illuminate\Console\Command;

class PrunePrices extends Command
{
    protected $signature = 'prices:prune';

    protected $description = 'Cancella i prezzi copiati da più di 30 giorni (lo storico si legge da WordPress)';

    public function handle(): int
    {
        $count = Price::query()->where('recorded_at', '<', now()->subDays(30))->delete();

        $this->info("Prezzi cancellati: {$count}");

        return self::SUCCESS;
    }
}
