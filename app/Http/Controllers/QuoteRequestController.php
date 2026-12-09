<?php

namespace App\Http\Controllers;

use App\Models\QuoteRequest;
use App\Models\User;
use App\Quotes\QuoteLeadBuilder;
use App\Quotes\QuoteNotificationMail;
use App\Zoho\ZohoLeadClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class QuoteRequestController extends Controller
{
    public function store(Request $request, ZohoLeadClient $zoho): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        // Un'intestazione presente ma vuota o di soli spazi e una chiave non valida (non "assente").
        $request->merge(['idempotency_key' => $key !== null && trim($key) === '' ? 'vuota' : $key]);

        $data = $request->validate([
            'idempotency_key' => ['nullable', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i'],
            'tipo' => ['required', 'in:vendo,compro'],
            'voci' => ['nullable', 'array', 'max:30'],
            'voci.*.descrizione' => ['required', 'string', 'max:120'],
            'voci.*.quantita' => ['required', 'integer', 'min:1', 'max:10000'],
            'voci.*.fino_g' => ['nullable', 'numeric', 'min:0'],
            'testo_libero' => ['nullable', 'string', 'max:1000'],
            'nome' => ['required', 'string', 'max:60'],
            'cognome' => ['required', 'string', 'max:60'],
            'telefono' => ['required', 'regex:/^[0-9 +]{6,20}$/'],
            'citta' => ['required', 'string', 'max:60'],
            'consenso' => ['accepted'],
        ], [
            'idempotency_key.regex' => 'La chiave della richiesta non è valida.',
        ]);
        unset($data['idempotency_key']);
        $data['voci'] = $data['voci'] ?? [];

        if ($data['voci'] === [] && trim((string) ($data['testo_libero'] ?? '')) === '') {
            return response()->json([
                'message' => 'Servono almeno le voci o il testo libero.',
                'errors' => ['voci' => ['Servono almeno le voci o il testo libero.']],
            ], 422);
        }

        $user = $request->user();

        // Correzione del Piano 3 al §5.2 della spec: la colonna contiene solo l'impronta SHA-256 di un numero
        // casuale generato dall'app, mai alcun contenuto della richiesta.
        $hash = $key === null ? null : hash('sha256', strtolower($key));

        // La riga si inserisce PRIMA di Zoho: l'indice unico (user_id, hash) impedisce i doppi invii.
        $row = $this->claim($user, $hash);
        if ($row === 'in_corso') {
            // La prima richiesta e ancora in corso: l'app tiene la stessa chiave e riprova piu tardi.
            return response()->json(['stato' => 'in_corso'], 409);
        }
        if ($row === null) {
            return response()->json(['stato' => 'ricevuta', 'ripetuta' => true], 200);
        }

        $leadId = $zoho->createLead(QuoteLeadBuilder::build($data, $user->email));

        try {
            Mail::to(config('sterlinaoro.quote_notify_to'))
                ->send(new QuoteNotificationMail($data, $user->email, $leadId));
        } catch (\Throwable $e) {
            if ($leadId === null) {
                Log::error('Richiesta di quotazione: né lead né email ('.get_class($e).')');
                $row->delete(); // così un nuovo tentativo con la stessa chiave può ripartire

                return response()->json(['error' => 'invio_non_riuscito'], 502);
            }
            Log::warning('Richiesta di quotazione: email di notifica non inviata ('.get_class($e).')');
        }

        $row->update([
            'status' => $leadId ? 'lead_creato' : 'lead_non_creato',
            'zoho_lead_id' => $leadId,
        ]);

        return response()->json(['stato' => 'ricevuta'], 201);
    }

    /**
     * Inserisce la riga "in_corso". Restituisce null se la stessa chiave e gia stata completata (ripetuta),
     * la stringa 'in_corso' se un'altra richiesta con la stessa chiave e ancora in corso da meno di 10 minuti.
     */
    private function claim(User $user, ?string $hash): QuoteRequest|string|null
    {
        $attrs = ['status' => 'in_corso', 'idempotency_key_hash' => $hash, 'created_at' => now()];

        try {
            return $user->quoteRequests()->create($attrs);
        } catch (UniqueConstraintViolationException) {
            $existing = $user->quoteRequests()->where('idempotency_key_hash', $hash)->first();
            $stale = $existing !== null && $existing->status === 'in_corso' && $existing->created_at->lt(now()->subMinutes(10));
            if ($existing !== null && ! $stale) {
                return $existing->status === 'in_corso' ? 'in_corso' : null;
            }

            // Riga rimasta "in_corso" da oltre 10 minuti (processo interrotto): si libera e si ritenta una volta.
            $existing?->delete();
            try {
                return $user->quoteRequests()->create($attrs);
            } catch (UniqueConstraintViolationException) {
                $again = $user->quoteRequests()->where('idempotency_key_hash', $hash)->first();

                return $again !== null && $again->status !== 'in_corso' ? null : 'in_corso';
            }
        }
    }
}
