<?php

namespace App\Push;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExpoPushClient
{
    /** Errore sintetico: Expo ha rifiutato il singolo messaggio (es. codice di un altro progetto Expo). */
    public const REJECTED = 'MessaggioRifiutato';

    private const URL = 'https://exp.host/--/api/v2/push/send';

    private const RECEIPTS_URL = 'https://exp.host/--/api/v2/push/getReceipts';

    private const MIXED_PROJECTS = 'PUSH_TOO_MANY_EXPERIENCE_IDS';

    /** Esito della verifica delle credenziali per la chiamata corrente a send() (null = non ancora fatta). */
    private ?bool $credentialsOk = null;

    /** Contatori per il log (solo numeri) del blocco corrente. */
    private int $groups = 0;

    private int $rejected = 0;

    private bool $fellBack = false;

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
        $this->credentialsOk = null;
        $tickets = [];

        foreach (array_chunk(array_values($messages), 100) as $chunk) {
            $this->groups = 0;
            $this->rejected = 0;
            $this->fellBack = false;

            array_push($tickets, ...$this->sendGroup($chunk, true));

            if ($this->fellBack || $this->groups > 0) {
                Log::warning('Expo Push ha rifiutato un blocco, invio per gruppi o messaggio per messaggio', [
                    'dimensione' => count($chunk),
                    'gruppi' => $this->groups,
                    'rifiutati' => $this->rejected,
                ]);
            }
        }

        return $tickets;
    }

    /**
     * Invia un blocco (o un gruppo di un blocco) e restituisce i biglietti nell'ordine dei messaggi.
     *
     * @param  array<int, array<string, mixed>>  $chunk
     * @return array<int, array<string, mixed>>
     */
    private function sendGroup(array $chunk, bool $maySplit): array
    {
        $response = $this->post($chunk);

        // Un solo messaggio: la risposta è già quella dell'invio singolo, inutile rinviarlo.
        if (count($chunk) === 1) {
            return [$this->singleTicket($response)];
        }

        if ($response->successful()) {
            $data = $response->json('data');
            if (is_array($data) && count($data) === count($chunk)) {
                return array_values($data);
            }
        } elseif ($response->status() === 401) {
            // 401: credenziali nostre sbagliate (si ferma) oppure progetto estraneo con «push security» (si prosegue).
            if (! $this->credentialsValid()) {
                throw new PushUnavailableException('Credenziali Expo Push non valide');
            }
        } else {
            if (! $this->isExpoBody($response)) {
                throw new PushUnavailableException('Risposta non Expo (HTTP '.$response->status().')');
            }
            $groups = $maySplit && $response->status() === 400 ? $this->splitByProject($chunk, $response) : null;
            if ($groups !== null) {
                $this->groups = count($groups);
                $tickets = [];
                foreach ($groups as $indexes) {
                    $part = $this->sendGroup(array_map(fn ($i) => $chunk[$i], $indexes), false);
                    foreach ($indexes as $k => $i) {
                        $tickets[$i] = $part[$k];
                    }
                }
                ksort($tickets);

                return array_values($tickets);
            }
        }

        // Blocco rifiutato o risposta anomala: si rinvia un messaggio alla volta.
        $this->fellBack = true;

        return array_map(fn ($message) => $this->sendSingle($message), $chunk);
    }

    /** @return array<string, mixed> */
    private function sendSingle(array $message): array
    {
        return $this->singleTicket($this->post([$message]));
    }

    /** @return array<string, mixed> */
    private function singleTicket(Response $single): array
    {
        if ($single->successful()) {
            // 2xx senza esattamente un biglietto: è Expo che si comporta male, non il messaggio.
            $one = $single->json('data');
            if (! is_array($one) || count($one) !== 1) {
                throw new PushUnavailableException('Risposta Expo Push non valida');
            }

            return array_values($one)[0];
        }

        if ($single->status() === 401) {
            if (! $this->credentialsValid()) {
                throw new PushUnavailableException('Credenziali Expo Push non valide');
            }
        } elseif (! $this->isExpoBody($single)) {
            throw new PushUnavailableException('Risposta non Expo (HTTP '.$single->status().')');
        }

        // 4xx per il singolo messaggio (400, 401 di un altro progetto, 403, 413...): rifiutato.
        $this->fellBack = true;
        $this->rejected++;

        return ['status' => 'error', 'details' => ['error' => self::REJECTED]];
    }

    /**
     * Gruppi di indici per progetto secondo i dettagli di PUSH_TOO_MANY_EXPERIENCE_IDS; i messaggi senza progetto
     * indicato formano un gruppo a sé. Null se la risposta non è di questo tipo o se non divide il blocco.
     *
     * @param  array<int, array<string, mixed>>  $chunk
     * @return array<int, array<int, int>>|null
     */
    private function splitByProject(array $chunk, Response $response): ?array
    {
        $details = null;
        foreach ((array) $response->json('errors') as $error) {
            if (is_array($error) && ($error['code'] ?? null) === self::MIXED_PROJECTS && is_array($error['details'] ?? null)) {
                $details = $error['details'];
                break;
            }
        }
        if ($details === null) {
            return null;
        }

        $projectOf = [];
        foreach ($details as $project => $tokens) {
            foreach (is_array($tokens) ? $tokens : [] as $token) {
                if (is_string($token)) {
                    $projectOf[$token] = (string) $project;
                }
            }
        }

        $groups = [];
        foreach ($chunk as $i => $message) {
            $key = $projectOf[$message['to'] ?? ''] ?? '';
            $groups['p'.$key][] = $i;
        }

        return count($groups) > 1 ? array_values($groups) : null;
    }

    /** Un corpo è una risposta Expo solo se è JSON con `errors` (array) o `data`. */
    private function isExpoBody(Response $response): bool
    {
        $json = $response->json();

        return is_array($json) && (is_array($json['errors'] ?? null) || array_key_exists('data', $json));
    }

    /**
     * Verifica che il nostro access token sia accettato (getReceipts con elenco vuoto), al massimo una volta per send().
     * Passa con 2xx, o con un 4xx diverso da 401/403 con una risposta Expo. Mai eccezioni: un errore vale «non valida».
     */
    private function credentialsValid(): bool
    {
        if ($this->credentialsOk !== null) {
            return $this->credentialsOk;
        }

        try {
            $response = $this->request()->post(self::RECEIPTS_URL, ['ids' => []]);
            $status = $response->status();
            $this->credentialsOk = $response->successful()
                || ($status >= 400 && $status < 500 && ! in_array($status, [401, 403, 429], true) && $this->isExpoBody($response));
        } catch (ConnectionException) {
            $this->credentialsOk = false;
        }

        return $this->credentialsOk;
    }

    private function request(): PendingRequest
    {
        $request = Http::acceptJson()->asJson()->timeout(10);
        $token = config('sterlinaoro.expo_access_token');

        return empty($token) ? $request : $request->withToken($token);
    }

    /**
     * Una richiesta a Expo. Lancia solo se Expo è fuori servizio (connessione, 5xx, 429); le altre risposte
     * (401 compreso) le valuta il chiamante.
     *
     * @param  array<int, array<string, mixed>>  $body
     *
     * @throws PushUnavailableException
     */
    private function post(array $body): Response
    {
        try {
            $response = $this->request()->post(self::URL, $body);
        } catch (ConnectionException $e) {
            throw new PushUnavailableException('Expo Push non raggiungibile', 0, $e);
        }

        if ($response->status() >= 500 || $response->status() === 429) {
            throw new PushUnavailableException('Expo Push non disponibile (HTTP '.$response->status().')');
        }

        return $response;
    }
}
