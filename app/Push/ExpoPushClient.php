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

    /** Errore sintetico: nessuna prova che Expo abbia valutato il messaggio (credenziali o progetto); la soglia resta. */
    public const NOT_SENT = 'NonInviato';

    private const MIXED_PROJECTS = 'PUSH_TOO_MANY_EXPERIENCE_IDS';

    /**
     * Segnaposto di un rifiuto (401/403 o altro 4xx con corpo Expo) su un gruppo o su un singolo messaggio: lo decide
     * a fine send() un solo punto, quando si sa se c'è almeno un ok.
     */
    private const REFUSAL_MARK = ['status' => 'error', 'details' => ['error' => '__refusal']];

    private int $groups = 0;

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
        $this->groups = 0;
        $tickets = [];
        $fellBack = false;

        foreach (array_chunk(array_values($messages), 100) as $chunk) {
            array_push($tickets, ...$this->sendGroup($chunk, true, $fellBack));
        }

        // Un rifiuto (401/403 o altro 4xx con corpo Expo, su un gruppo o su un singolo) vale come rifiuto del messaggio
        // solo se in questa stessa chiamata almeno un messaggio è stato consegnato; senza prova non si azzera nulla.
        $anyOk = false;
        foreach ($tickets as $t) {
            $anyOk = $anyOk || ($t['status'] ?? null) === 'ok';
        }
        $rejected = 0;
        $notSent = 0;
        foreach ($tickets as $i => $t) {
            if ($t === self::REFUSAL_MARK) {
                $tickets[$i] = $anyOk ? $this->rejectedTicket() : $this->notSentTicket();
            }
            $error = $tickets[$i]['details']['error'] ?? null;
            $rejected += $error === self::REJECTED ? 1 : 0;
            $notSent += $error === self::NOT_SENT ? 1 : 0;
        }

        if ($fellBack || $this->groups > 0 || $rejected > 0 || $notSent > 0) {
            Log::warning('Expo Push: blocchi rifiutati o non inviati', [
                'dimensione' => count($messages),
                'gruppi' => $this->groups,
                'rifiutati' => $rejected,
                'non_inviati' => $notSent,
            ]);
        }

        return $tickets;
    }

    /**
     * Invia un blocco (o un gruppo di un blocco) e restituisce i biglietti nell'ordine dei messaggi.
     *
     * @param  array<int, array<string, mixed>>  $chunk
     * @return array<int, array<string, mixed>>
     */
    private function sendGroup(array $chunk, bool $top, bool &$fellBack): array
    {
        $response = $this->post($chunk);
        $class = $this->classify($response);

        if ($class === 'auth') {
            // Blocco intero: credenziali o progetto, nessuna prova sui messaggi, nessun fallback.
            return array_fill(0, count($chunk), $top ? $this->notSentTicket() : self::REFUSAL_MARK);
        }

        if ($class === 'ok') {
            $data = $response->json('data');
            if (is_array($data) && count($data) === count($chunk)) {
                return array_values($data);
            }
            if (count($chunk) === 1) {
                throw new PushUnavailableException('Risposta Expo Push non valida');
            }
        } elseif (count($chunk) === 1) {
            return [self::REFUSAL_MARK];
        } elseif ($top && $response->status() === 400 && ($groups = $this->splitByProject($chunk, $response)) !== null) {
            $this->groups += count($groups);
            $tickets = [];
            foreach ($groups as $indexes) {
                $part = $this->sendGroup(array_map(fn ($i) => $chunk[$i], $indexes), false, $fellBack);
                foreach ($indexes as $k => $i) {
                    $tickets[$i] = $part[$k];
                }
            }
            ksort($tickets);

            return array_values($tickets);
        }

        // Blocco o gruppo rifiutato, o risposta anomala: si rinvia un messaggio alla volta.
        $fellBack = true;

        return array_map(fn ($message) => $this->singleTicket($this->post([$message])), $chunk);
    }

    /** @return array<string, mixed> */
    private function singleTicket(Response $single): array
    {
        return $this->classify($single) === 'ok' ? $this->okTicket($single) : self::REFUSAL_MARK;
    }

    /** @return array<string, mixed> */
    private function okTicket(Response $single): array
    {
        // 2xx senza esattamente un biglietto: è Expo che si comporta male, non il messaggio.
        $one = $single->json('data');
        if (! is_array($one) || count($one) !== 1) {
            throw new PushUnavailableException('Risposta Expo Push non valida');
        }

        return array_values($one)[0];
    }

    /**
     * Classificatore unico per blocco, gruppo e singolo: 'ok' (2xx), 'auth' (401/403 con risposta Expo) o 'reject'
     * (altro 4xx con risposta Expo). Un non-2xx il cui corpo non è una risposta Expo lancia l'eccezione.
     *
     * @throws PushUnavailableException
     */
    private function classify(Response $response): string
    {
        if ($response->successful()) {
            return 'ok';
        }
        if (! $this->isExpoBody($response)) {
            throw new PushUnavailableException('Risposta non Expo (HTTP '.$response->status().')');
        }

        return in_array($response->status(), [401, 403], true) ? 'auth' : 'reject';
    }

    /** @return array<string, mixed> */
    private function rejectedTicket(): array
    {
        return ['status' => 'error', 'details' => ['error' => self::REJECTED]];
    }

    /** @return array<string, mixed> */
    private function notSentTicket(): array
    {
        return ['status' => 'error', 'details' => ['error' => self::NOT_SENT]];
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
     * Una richiesta a Expo. Lancia solo se Expo è fuori servizio (connessione, 5xx, 429, 3xx); le altre risposte
     * le classifica il chiamante.
     *
     * @param  array<int, array<string, mixed>>  $body
     *
     * @throws PushUnavailableException
     */
    private function post(array $body): Response
    {
        $request = Http::acceptJson()->asJson()->timeout(10)->withoutRedirecting();
        $token = config('sterlinaoro.expo_access_token');
        if (! empty($token)) {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->post(self::URL, $body);
        } catch (ConnectionException $e) {
            throw new PushUnavailableException('Expo Push non raggiungibile', 0, $e);
        }

        // Un reindirizzamento non si segue (il token Bearer non deve andare altrove): Expo è da considerare non disponibile.
        if ($response->status() >= 500 || $response->status() === 429 || $response->redirect()) {
            throw new PushUnavailableException('Expo Push non disponibile (HTTP '.$response->status().')');
        }

        return $response;
    }
}
