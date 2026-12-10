<?php

namespace App\Zoho;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ZohoLeadClient
{
    private const TOKEN_KEY = 'zoho.access_token';

    /** Crea il lead su Zoho CRM; restituisce l'id oppure null in caso di errore. */
    public function createLead(array $lead): ?string
    {
        $cfg = config('sterlinaoro.zoho');
        if (! $cfg['client_id'] || ! $cfg['client_secret'] || ! $cfg['refresh_token']) {
            Log::warning('Zoho: configurazione Zoho incompleta, lead non creato');

            return null;
        }

        try {
            $response = $this->post($lead, $this->token());
            if ($response?->status() === 401) {
                Cache::forget(self::TOKEN_KEY);
                $response = $this->post($lead, $this->token());
            }
        } catch (\Throwable $e) {
            Log::warning('Zoho: richiesta non riuscita ('.get_class($e).')');

            return null;
        }

        if ($response === null) {
            return null;
        }
        if (! $response->successful() || $response->json('data.0.code') !== 'SUCCESS') {
            Log::warning('Zoho: lead non creato, HTTP '.$response->status());

            return null;
        }

        return $response->json('data.0.details.id');
    }

    private function post(array $lead, ?string $token): ?Response
    {
        if ($token === null) {
            return null;
        }

        return Http::timeout(15)
            ->withoutRedirecting()
            ->withHeaders(['Authorization' => 'Zoho-oauthtoken '.$token])
            ->asJson()
            ->post(rtrim(config('sterlinaoro.zoho.api_domain'), '/').'/crm/v6/Leads', [
                'data' => [$lead],
                'trigger' => ['workflow'],
            ]);
    }

    private function token(): ?string
    {
        if ($cached = Cache::get(self::TOKEN_KEY)) {
            return $cached;
        }

        $cfg = config('sterlinaoro.zoho');
        $response = Http::timeout(15)->withoutRedirecting()->asForm()->post(rtrim($cfg['accounts_url'], '/').'/oauth/v2/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'refresh_token' => $cfg['refresh_token'],
        ]);

        $token = $response->successful() ? $response->json('access_token') : null;
        if (! $token) {
            Log::warning('Zoho: token non ottenuto, HTTP '.$response->status());

            return null;
        }
        Cache::put(self::TOKEN_KEY, $token, now()->addMinutes(55));

        return $token;
    }
}
