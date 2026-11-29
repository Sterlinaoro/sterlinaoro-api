<?php

namespace App\Console\Commands;

use App\Alerts\ThresholdChecker;
use App\Models\Price;
use App\Prices\WordPressPriceClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ImportPrices extends Command
{
    /** Oltre questa variazione rispetto al prezzo precedente il dato è sospetto: niente controllo soglie. */
    private const MAX_CHANGE = 0.10;

    protected $signature = 'prices:import';

    protected $description = 'Copia dal sito WordPress l\'ultimo prezzo dell\'oro';

    public function handle(WordPressPriceClient $client, ThresholdChecker $checker): int
    {
        $point = $client->latest();
        if ($point === null) {
            // Il warning è già nel log; successo per non far scattare allarmi dello scheduler.
            return self::SUCCESS;
        }

        $previous = Price::query()->orderByDesc('recorded_at')->value('eur_g');

        $price = Price::firstOrCreate(
            ['recorded_at' => $point->at],
            ['eur_oz' => round($point->eurOz, 4), 'eur_g' => round($point->eurG, 4)],
        );

        $this->info($price->wasRecentlyCreated ? 'Prezzo salvato' : 'Prezzo già presente');

        if (! $price->wasRecentlyCreated) {
            return self::SUCCESS;
        }

        // Un solo prezzo errato farebbe scattare le soglie di tutti: si salva, ma il controllo salta.
        if ($previous !== null && abs($point->eurG - (float) $previous) > self::MAX_CHANGE * (float) $previous) {
            Log::warning('variazione anomala del prezzo: controllo soglie saltato', [
                'precedente_eur_g' => round((float) $previous, 2),
                'nuovo_eur_g' => round($point->eurG, 2),
            ]);

            return self::SUCCESS;
        }

        $checker->run($point->eurG);

        return self::SUCCESS;
    }
}
