<?php

namespace App\Alerts;

use App\Models\Installation;
use App\Models\Threshold;
use App\Push\ExpoPushClient;
use App\Push\PushUnavailableException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

class ThresholdChecker
{
    private const BODIES = [
        'max' => 'Il tuo oro ha raggiunto la soglia massima che hai impostato. Apri l\'app per vedere il valore.',
        'min' => 'Il tuo oro è sceso sotto la soglia minima che hai impostato. Apri l\'app per vedere il valore.',
    ];

    public function __construct(private ExpoPushClient $push) {}

    /** Restituisce quante soglie sono state segnate come scattate. Non lancia mai. */
    public function run(float $eurG): int
    {
        $count = 0;

        try {
            $this->process($eurG, $count);
        } catch (Throwable $e) {
            // Eccezioni del database: solo la classe. Il messaggio di una QueryException contiene i valori dei binding
            // (codici push, id): non finiscono nel log.
            $database = $e instanceof QueryException || $e instanceof \PDOException;
            Log::warning('Controllo soglie interrotto', ['error' => $database ? $e::class : $e::class.': '.$e->getMessage()]);
        }

        return $count;
    }

    private function process(float $eurG, int &$count): void
    {
        $price = self::cents($eurG);

        $triggered = Threshold::query()
            ->where('active', true)
            ->with('installation')
            ->orderBy('installation_id')
            ->orderBy('kind')
            ->get()
            ->filter(fn (Threshold $t) => $t->kind === 'max'
                ? $price >= self::cents((float) $t->price_eur_g)
                : $price <= self::cents((float) $t->price_eur_g));

        $toSend = [];
        foreach ($triggered as $threshold) {
            $token = $threshold->installation?->push_token;
            if (empty($token)) {
                $this->markTriggered($threshold);
                $count++;

                continue;
            }
            $toSend[] = ['threshold' => $threshold, 'message' => [
                'to' => $token,
                'title' => 'SterlinaOro',
                'body' => self::BODIES[$threshold->kind],
                'data' => ['tipo' => 'soglia', 'soglia' => $threshold->kind],
                'sound' => 'default',
                'priority' => 'high',
                'channelId' => 'avvisi',
            ]];
        }

        $chunks = array_chunk($toSend, 100);
        foreach ($chunks as $index => $chunk) {
            $tickets = null;
            try {
                $tickets = $this->push->send(array_column($chunk, 'message'));
                if (count($tickets) !== count($chunk)) {
                    throw new PushUnavailableException('numero di biglietti diverso dai messaggi');
                }
            } catch (PushUnavailableException $e) {
                $left = count($toSend) - $index * 100;
                Log::warning('Expo Push non disponibile, soglie lasciate attive', [
                    'error' => $e->getMessage(),
                    'soglie_attive' => $left,
                ]);

                return;
            }

            foreach ($chunk as $i => $item) {
                $count += $this->applyTicket($item['threshold'], $tickets[$i]);
            }
        }
    }

    private function applyTicket(Threshold $threshold, mixed $ticket): int
    {
        $ticket = is_array($ticket) ? $ticket : [];
        $status = $ticket['status'] ?? null;
        $error = $ticket['details']['error'] ?? null;

        if ($status === 'ok') {
            $this->markTriggered($threshold);

            return 1;
        }
        if ($status === 'error' && in_array($error, ['DeviceNotRegistered', ExpoPushClient::REJECTED], true)) {
            // Solo se il codice è ancora quello appena rifiutato (nel frattempo l'app può averne inviato uno nuovo).
            Installation::query()
                ->whereKey($threshold->installation_id)
                ->where('push_token', $threshold->installation->push_token)
                ->update(['push_token' => null]);
            $this->markTriggered($threshold);

            return 1;
        }

        // NonInviato: nessuna prova sul messaggio (credenziali o progetto); soglia e codice restano, il riepilogo sta nel client.
        if ($status === 'error' && $error === ExpoPushClient::NOT_SENT) {
            return 0;
        }

        Log::warning('Notifica soglia non inviata', [
            'error' => is_string($error) ? $error : ($status ?? 'ticket non valido'),
        ]);

        return 0;
    }

    /**
     * Chiave composta: aggiornamento per query su installation_id + kind, e solo se nel frattempo l'utente non ha
     * cambiato il valore della soglia (una soglia nuova resta attiva).
     */
    private function markTriggered(Threshold $threshold): void
    {
        Threshold::query()
            ->where('installation_id', $threshold->installation_id)
            ->where('kind', $threshold->kind)
            ->where('price_eur_g', $threshold->price_eur_g)
            ->update(['active' => false, 'triggered_at' => now()]);
    }

    private static function cents(float $value): int
    {
        return (int) round($value * 100);
    }
}
