<?php

namespace App\Console\Commands;

use App\Alerts\ThresholdChecker;
use App\Models\Price;
use App\Prices\WordPressPriceClient;
use Illuminate\Console\Command;

class ImportPrices extends Command
{
    protected $signature = 'prices:import';

    protected $description = 'Copia dal sito WordPress l\'ultimo prezzo dell\'oro';

    public function handle(WordPressPriceClient $client, ThresholdChecker $checker): int
    {
        $point = $client->latest();
        if ($point === null) {
            // Il warning è già nel log; successo per non far scattare allarmi dello scheduler.
            return self::SUCCESS;
        }

        $price = Price::firstOrCreate(
            ['recorded_at' => $point->at],
            ['eur_oz' => round($point->eurOz, 4), 'eur_g' => round($point->eurG, 4)],
        );

        $this->info($price->wasRecentlyCreated ? 'Prezzo salvato' : 'Prezzo già presente');

        if ($price->wasRecentlyCreated) {
            $checker->run($point->eurG);
        }

        return self::SUCCESS;
    }
}
