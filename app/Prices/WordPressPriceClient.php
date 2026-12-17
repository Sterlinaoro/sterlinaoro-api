<?php

namespace App\Prices;

use App\Support\AntiCache;
use App\Support\CacheNegativa;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WordPressPriceClient
{
    private const FUTURE_TOLERANCE_MINUTES = 5;

    /** Chiave della cache negativa dello storico: dopo un errore di WordPress la chiamata sta in pausa (CacheNegativa). */
    private const HISTORY_NEGATIVE_KEY = 'wp.errore.storico';

    public function latest(): ?PricePoint
    {
        $json = $this->get('/wp-json/gold-prices/v1/latest/eur', null);
        $r = is_array($json) ? ($json['results'] ?? null) : null;
        $point = is_array($r) ? $this->point($r['time'] ?? null, $r['eur'] ?? null) : null;

        if (($json['success'] ?? null) !== true || $point === null) {
            Log::warning('prezzo non valido dalla risposta di WordPress (ultimo prezzo)');

            return null;
        }

        return $point;
    }

    /**
     * @return array<int, PricePoint> vuoto se la risposta non è valida
     */
    public function history(string $period): array
    {
        // In pausa dopo un errore: WordPress non si chiama e non si registra altro (l'errore e' gia nel log).
        if (CacheNegativa::attiva(self::HISTORY_NEGATIVE_KEY)) {
            return [];
        }

        $json = $this->get('/wp-json/gold-prices/v1/minute/eur/'.rawurlencode($period), self::HISTORY_NEGATIVE_KEY);
        $rows = is_array($json) ? ($json['results'] ?? null) : null;

        if (($json['success'] ?? null) !== true || ! is_array($rows)) {
            Log::warning('prezzo non valido dalla risposta di WordPress (storico)', ['period' => $period]);

            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $p = is_array($row) ? $this->point($row[0] ?? null, $row[1] ?? null) : null;
            if ($p !== null) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /** @param  string|null  $negativeKey chiave della cache negativa di questo tipo di chiamata (null: nessuna) */
    private function get(string $path, ?string $negativeKey): ?array
    {
        $base = rtrim((string) config('sterlinaoro.wp_base_url'), '/');

        try {
            $response = $this->http()->get($base.$path, AntiCache::parametro());
            $json = $response->successful() ? $response->json() : null;
        } catch (Throwable $e) {
            Log::warning('prezzo non valido: richiesta a WordPress fallita', ['errore' => $e::class]);
            if ($negativeKey !== null) {
                CacheNegativa::segna($negativeKey);
            }

            return null;
        }

        if (! $response->successful() && $negativeKey !== null) {
            CacheNegativa::segna($negativeKey);
        }

        return is_array($json) ? $json : null;
    }

    private function http(): PendingRequest
    {
        return Http::timeout(10)->withoutRedirecting()->withHeaders(['User-Agent' => 'sterlinaoro-api/1.0'])->acceptJson();
    }

    /**
     * WordPress salva l'ora locale del sito (current_time('mysql'), fuso sterlinaoro.wp_timezone), non UTC:
     * qui si converte in UTC. Scartati valori non finiti o non positivi e orari oltre 5 minuti nel futuro.
     */
    private function point(mixed $time, mixed $eur): ?PricePoint
    {
        if (! is_string($time) || ! is_numeric($eur) || ! is_finite((float) $eur) || (float) $eur <= 0) {
            return null;
        }
        try {
            $at = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $time, (string) config('sterlinaoro.wp_timezone'))->utc();
        } catch (Throwable) {
            return null;
        }
        if ($at->gt(CarbonImmutable::now('UTC')->addMinutes(self::FUTURE_TOLERANCE_MINUTES))) {
            return null;
        }

        return PricePoint::fromOunce($at, (float) $eur);
    }
}
