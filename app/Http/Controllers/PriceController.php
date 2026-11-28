<?php

namespace App\Http\Controllers;

use App\Models\Price;
use App\Prices\PriceHistory;
use App\Prices\PricePoint;
use App\Prices\WordPressPriceClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PriceController extends Controller
{
    private const TTL_SECONDS = ['24h' => 120, '1w' => 900, '1m' => 3600, '1y' => 21600];

    public function latest(): JsonResponse
    {
        $price = Price::query()->orderByDesc('recorded_at')->first();
        if ($price === null) {
            return response()->json(['error' => 'prezzo_non_disponibile'], 503);
        }

        return response()->json([
            'eur_g' => round((float) $price->eur_g, 2),
            'eur_oz' => round((float) $price->eur_oz, 2),
            'rilevato_il' => $price->recorded_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'ritardo_minuti' => 5,
        ]);
    }

    public function history(Request $request, WordPressPriceClient $client): JsonResponse
    {
        $period = $request->validate([
            'period' => ['required', 'string', 'in:'.implode(',', array_keys(self::TTL_SECONDS))],
        ])['period'];

        $key = "prezzi.storico.$period";
        $punti = Cache::get($key);

        if ($punti === null) {
            $points = PriceHistory::downsample($client->history($period));
            if ($points === []) {
                return response()->json(['error' => 'storico_non_disponibile'], 503);
            }
            $punti = array_map(fn (PricePoint $p) => [
                $p->at->utc()->format('Y-m-d\TH:i:s\Z'),
                round($p->eurG, 2),
            ], $points);
            Cache::put($key, $punti, self::TTL_SECONDS[$period]);
        }

        return response()->json(['period' => $period, 'punti' => $punti]);
    }
}
