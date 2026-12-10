<?php

namespace App\Catalog;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WordPressCatalogClient
{
    /** Dopo un errore di WordPress (rete, timeout, risposta non riuscita) per 60 secondi non lo si richiama. */
    private const NEGATIVE_KEY = 'wp.errore.catalogo';

    private const NEGATIVE_TTL_SECONDS = 60;

    /**
     * @return array<string, mixed>|null il payload validato, null se la risposta non è valida
     */
    public function fetch(): ?array
    {
        $key = (string) config('sterlinaoro.wp_catalog_key');
        if ($key === '') {
            Log::warning('catalogo: chiave WordPress non configurata');

            return null;
        }

        if (Cache::has(self::NEGATIVE_KEY)) {
            return null;
        }

        $base = rtrim((string) config('sterlinaoro.wp_base_url'), '/');

        try {
            $response = $this->http($key)->get($base.'/wp-json/sto-app/v1/catalogo');
        } catch (Throwable $e) {
            Log::warning('catalogo: richiesta a WordPress fallita', ['errore' => $e::class]);
            Cache::put(self::NEGATIVE_KEY, true, self::NEGATIVE_TTL_SECONDS);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('catalogo: risposta di WordPress non riuscita', ['status' => $response->status()]);
            Cache::put(self::NEGATIVE_KEY, true, self::NEGATIVE_TTL_SECONDS);

            return null;
        }

        try {
            $json = $response->json();
        } catch (Throwable) {
            $json = null;
        }

        if (! $this->valid($json)) {
            Log::warning('catalogo: risposta di WordPress non valida');

            return null;
        }

        return $json;
    }

    private function http(string $key): PendingRequest
    {
        return Http::timeout(10)
            ->withHeaders(['User-Agent' => 'sterlinaoro-api/1.0', 'X-STO-App-Key' => $key])
            ->withoutRedirecting()
            ->acceptJson();
    }

    private function valid(mixed $json): bool
    {
        if (! is_array($json) || ! is_string($json['versione'] ?? null)
            || ! is_array($json['monete'] ?? null) || $json['monete'] === []) {
            return false;
        }

        foreach ($json['monete'] as $m) {
            if (! is_array($m) || ! is_string($m['pkey'] ?? null) || ! is_string($m['nome'] ?? null)
                || ! is_numeric($m['fino_g'] ?? null) || (float) $m['fino_g'] <= 0) {
                return false;
            }
        }

        return true;
    }
}
