<?php

namespace App\Http\Controllers;

use App\Models\Installation;
use App\Models\Threshold;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class InstallationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        // Nessuna richiesta porta insieme le due credenziali (spec §6.3): la creazione non ne accetta alcuna.
        if ($request->headers->has('Authorization')) {
            return response()->json(['error' => 'credenziali_non_ammesse'], 401);
        }

        $data = $request->validate(['platform' => ['required', 'in:ios,android']]);

        $secret = bin2hex(random_bytes(32));
        // id casuale e last_seen_on (data di oggi) li assegna il modello.
        $installation = Installation::create([
            'platform' => $data['platform'],
            'secret_hash' => hash('sha256', $secret),
        ]);

        return response()->json(['installation_id' => $installation->id, 'segreto' => $secret], 201);
    }

    public function pushToken(Request $request): Response
    {
        $data = $request->validate([
            'push_token' => ['required', 'string', 'max:255', 'regex:/^(ExponentPushToken|ExpoPushToken)\[[A-Za-z0-9_-]+\]$/'],
        ]);

        $installation = $request->attributes->get('installation');

        // Un codice push appartiene a una sola installazione: lo si toglie alle altre (che restano, con le loro
        // soglie) e poi lo si assegna a questa. Fino a 3 tentativi per i deadlock; se due richieste corrono insieme
        // e la seconda urta l'indice unico, si ripete la transazione una volta sola, poi l'errore passa.
        $move = fn () => DB::transaction(function () use ($installation, $data) {
            Installation::query()
                ->where('push_token', $data['push_token'])
                ->where('id', '!=', $installation->id)
                ->update(['push_token' => null]);

            $installation->update(['push_token' => $data['push_token']]);
        }, 3);

        try {
            $move();
        } catch (UniqueConstraintViolationException) {
            $move();
        }

        return response()->noContent();
    }

    public function showThresholds(Request $request): JsonResponse
    {
        return response()->json($this->payload($request->attributes->get('installation')));
    }

    public function updateThresholds(Request $request): JsonResponse
    {
        $rule = function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null) {
                return;
            }
            if (! is_numeric($value) || $value < 10 || $value > 1000 || ((int) round($value * 100)) % 50 !== 0) {
                $fail('Soglia non valida: da 10 a 1000 €/g, a multipli di 0,50.');
            }
        };

        $data = Validator::make($request->all(), [
            'min_eur_g' => ['present', 'nullable', $rule],
            'max_eur_g' => ['present', 'nullable', $rule],
        ])->after(function ($validator) use ($request) {
            $min = $request->input('min_eur_g');
            $max = $request->input('max_eur_g');
            if (! $validator->errors()->any() && $min !== null && $max !== null && (int) round($min * 100) >= (int) round($max * 100)) {
                $validator->errors()->add('min_eur_g', 'La soglia minima deve essere inferiore alla massima.');
            }
        })->validate();

        $installation = $request->attributes->get('installation');

        // Chiave composta (installation_id, kind): solo query, mai save() sull'istanza. Prima l'inserimento, ignorato
        // se la soglia esiste già (due PUT in parallelo non danno errore), poi l'aggiornamento solo se il valore è
        // cambiato: una soglia già scattata con lo stesso valore resta scattata, con un valore nuovo torna attiva.
        DB::transaction(function () use ($installation, $data) {
            foreach (['min' => $data['min_eur_g'], 'max' => $data['max_eur_g']] as $kind => $value) {
                $row = fn () => Threshold::query()->where('installation_id', $installation->id)->where('kind', $kind);

                if ($value === null) {
                    $row()->delete();

                    continue;
                }

                $price = number_format(((int) round($value * 100)) / 100, 2, '.', '');

                Threshold::query()->insertOrIgnore([
                    'installation_id' => $installation->id,
                    'kind' => $kind,
                    'price_eur_g' => $price,
                    'active' => true,
                    'triggered_at' => null,
                ]);
                $row()->where('price_eur_g', '!=', $price)
                    ->update(['price_eur_g' => $price, 'active' => true, 'triggered_at' => null]);
            }
        }, 3); // fino a 3 tentativi: un deadlock tra due PUT concorrenti non deve dare 500

        return response()->json($this->payload($installation));
    }

    public function destroy(Request $request): Response
    {
        $request->attributes->get('installation')->delete();

        return response()->noContent();
    }

    private function payload(Installation $installation): array
    {
        $rows = $installation->thresholds()->get()->keyBy('kind');
        $format = fn (?Threshold $t) => $t === null ? null : [
            'eur_g' => (float) $t->price_eur_g,
            'attiva' => $t->active,
            'scattata_il' => $t->triggered_at?->utc()->format('Y-m-d\TH:i:s\Z'),
        ];

        return ['min' => $format($rows->get('min')), 'max' => $format($rows->get('max'))];
    }
}
