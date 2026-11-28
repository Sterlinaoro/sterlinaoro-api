<?php

namespace App\Alerts;

use App\Models\Threshold;
use App\Push\ExpoPushClient;
use App\Push\PushUnavailableException;
use Illuminate\Support\Facades\Log;

class ThresholdChecker
{
    private const BODIES = [
        'max' => 'Il tuo oro ha raggiunto la soglia massima che hai impostato. Apri l\'app per vedere il valore.',
        'min' => 'Il tuo oro è sceso sotto la soglia minima che hai impostato. Apri l\'app per vedere il valore.',
    ];

    public function __construct(private ExpoPushClient $push) {}

    /** Restituisce quante soglie sono state segnate come scattate. */
    public function run(float $eurG): int
    {
        $price = self::cents($eurG);

        $triggered = Threshold::query()
            ->where('active', true)
            ->with('installation')
            ->get()
            ->filter(fn (Threshold $t) => $t->kind === 'max'
                ? $price >= self::cents((float) $t->price_eur_g)
                : $price <= self::cents((float) $t->price_eur_g));

        $count = 0;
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

        if ($toSend === []) {
            return $count;
        }

        try {
            $tickets = $this->push->send(array_column($toSend, 'message'));
        } catch (PushUnavailableException $e) {
            Log::warning('Expo Push non disponibile, soglie lasciate attive', ['error' => $e->getMessage()]);

            return $count;
        }

        foreach ($toSend as $i => $item) {
            /** @var Threshold $threshold */
            $threshold = $item['threshold'];
            $ticket = $tickets[$i] ?? null;
            $status = $ticket['status'] ?? null;
            $error = $ticket['details']['error'] ?? null;

            if ($status === 'ok') {
                $this->markTriggered($threshold);
                $count++;
            } elseif ($status === 'error' && $error === 'DeviceNotRegistered') {
                $threshold->installation->update(['push_token' => null]);
                $this->markTriggered($threshold);
                $count++;
            } else {
                Log::warning('Notifica soglia non inviata', [
                    'installation' => $threshold->installation_id,
                    'error' => $error ?? $status ?? 'ticket mancante',
                ]);
            }
        }

        return $count;
    }

    private function markTriggered(Threshold $threshold): void
    {
        $threshold->update(['active' => false, 'triggered_at' => now()]);
    }

    private static function cents(float $value): int
    {
        return (int) round($value * 100);
    }
}
