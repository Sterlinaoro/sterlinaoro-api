<?php

namespace App\Push;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class ExpoPushClient
{
    private const URL = 'https://exp.host/--/api/v2/push/send';

    /**
     * Invia i messaggi a blocchi da 100 e restituisce i biglietti nello stesso ordine.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     *
     * @throws PushUnavailableException
     */
    public function send(array $messages): array
    {
        $tickets = [];

        foreach (array_chunk(array_values($messages), 100) as $chunk) {
            $request = Http::acceptJson()->asJson()->timeout(10);
            $token = config('sterlinaoro.expo_access_token');
            if (! empty($token)) {
                $request = $request->withToken($token);
            }

            try {
                $response = $request->post(self::URL, $chunk);
            } catch (ConnectionException $e) {
                throw new PushUnavailableException('Expo Push non raggiungibile', 0, $e);
            }

            if ($response->status() >= 500 || $response->status() === 429) {
                throw new PushUnavailableException('Expo Push non disponibile (HTTP '.$response->status().')');
            }

            $data = $response->json('data');
            if (! is_array($data)) {
                throw new PushUnavailableException('Risposta Expo Push non valida');
            }

            array_push($tickets, ...array_values($data));
        }

        return $tickets;
    }
}
