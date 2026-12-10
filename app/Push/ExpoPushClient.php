<?php

namespace App\Push;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExpoPushClient
{
    /** Errore sintetico: Expo ha rifiutato il singolo messaggio (es. codice di un altro progetto Expo). */
    public const REJECTED = 'MessaggioRifiutato';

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
            $response = $this->post($chunk);

            $data = $response->successful() ? $response->json('data') : null;
            if (is_array($data) && count($data) === count($chunk)) {
                array_push($tickets, ...array_values($data));

                continue;
            }

            // Blocco rifiutato (4xx o risposta non valida): un solo messaggio estraneo o malformato non deve
            // fermare gli altri, quindi si rinvia un messaggio alla volta.
            $rejected = 0;
            foreach ($chunk as $message) {
                $single = $this->post([$message]);
                if ($single->successful()) {
                    // 2xx senza esattamente un biglietto: e Expo che si comporta male, non il messaggio.
                    $one = $single->json('data');
                    if (! is_array($one) || count($one) !== 1) {
                        throw new PushUnavailableException('Risposta Expo Push non valida');
                    }
                    $tickets[] = array_values($one)[0];
                } else {
                    // Altri 4xx (400, 403, 413...): rifiuto del singolo messaggio.
                    $tickets[] = ['status' => 'error', 'details' => ['error' => self::REJECTED]];
                    $rejected++;
                }
            }
            Log::warning('Expo Push ha rifiutato un blocco, invio messaggio per messaggio', [
                'dimensione' => count($chunk),
                'rifiutati' => $rejected,
            ]);
        }

        return $tickets;
    }

    /**
     * Una richiesta a Expo. Lancia solo se Expo è fuori servizio (connessione, 5xx, 429, 401: credenziali nostre non valide); le altre risposte
     * le valuta il chiamante.
     *
     * @param  array<int, array<string, mixed>>  $body
     *
     * @throws PushUnavailableException
     */
    private function post(array $body): Response
    {
        $request = Http::acceptJson()->asJson()->timeout(10);
        $token = config('sterlinaoro.expo_access_token');
        if (! empty($token)) {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->post(self::URL, $body);
        } catch (ConnectionException $e) {
            throw new PushUnavailableException('Expo Push non raggiungibile', 0, $e);
        }

        if ($response->status() >= 500 || in_array($response->status(), [401, 429], true)) {
            throw new PushUnavailableException('Expo Push non disponibile (HTTP '.$response->status().')');
        }

        return $response;
    }
}
