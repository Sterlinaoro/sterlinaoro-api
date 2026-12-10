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
    /**
     * S9 (R42): nessun carattere di controllo (a capo compreso) nei campi su una riga; nel testo libero resta ammesso
     * solo \n (0x0A). \z e non $: in PCRE $ accetta anche un \n finale. Regola `regex` e non `not_regex`: il messaggio generico di `regex` e' gia in lang/it/validation.php.
     */
    private const UNA_RIGA = '/^[^\x00-\x1F\x7F]*\z/';

    private const SOLO_A_CAPO = '/^[^\x00-\x09\x0B-\x1F\x7F]*\z/';

    public function store(Request $request, ZohoLeadClient $zoho): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        // Un'intestazione presente ma vuota o di soli spazi e una chiave non valida (non "assente").
        $request->merge(['idempotency_key' => $key !== null && trim($key) === '' ? 'vuota' : $key]);

        // S9: a capo uniformi (\r\n e \r diventano \n) prima della convalida; così il testo arriva uguale a CRM ed email.
        if (is_string($request->input('testo_libero'))) {
            $request->merge(['testo_libero' => str_replace(["\r\n", "\r"], "\n", $request->input('testo_libero'))]);
        }

        $data = $request->validate([
            'idempotency_key' => ['nullable', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i'],
            'tipo' => ['required', 'in:vendo,compro'],
            'voci' => ['nullable', 'array', 'max:30'],
            'voci.*.descrizione' => ['required', 'string', 'max:120', 'regex:'.self::UNA_RIGA],
            'voci.*.quantita' => ['required', 'integer', 'min:1', 'max:10000'],
            // Massimo di peso di un lingotto: stesso valore dell'app (PESO_MAX_G = 100000 in src/portfolio/quoteDraft.ts, testo A-141).
            'voci.*.fino_g' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'testo_libero' => ['nullable', 'string', 'max:1000', 'regex:'.self::SOLO_A_CAPO],
            'nome' => ['required', 'string', 'max:60', 'regex:'.self::UNA_RIGA],
            'cognome' => ['required', 'string', 'max:60', 'regex:'.self::UNA_RIGA],
            'telefono' => ['required', 'regex:/^[0-9 +]{6,20}\z/'],
            'citta' => ['required', 'string', 'max:60', 'regex:'.self::UNA_RIGA],
            'consenso' => ['accepted'],
        ], [
            'idempotency_key.regex' => 'La chiave della richiesta non è valida.',
            // Testi del servizio approvati il 9/12 (S-21..S-26). Gli altri messaggi sono in lang/it/validation.php.
            'tipo.required' => 'Scegli se vuoi vendere o comprare.',
            'tipo.in' => 'Scegli se vuoi vendere o comprare.',
            'voci.max' => 'Puoi inviare al massimo 30 voci per richiesta.',
            'voci.*.quantita.integer' => $quantita = 'La quantità deve essere un numero intero da 1 a 10000.',
            'voci.*.quantita.min' => $quantita,
            'voci.*.quantita.max' => $quantita,
            'testo_libero.max' => 'Il testo non può superare 1000 caratteri.',
            'telefono.regex' => 'Il telefono non è valido: usa solo cifre, spazi e +, da 6 a 20 caratteri.',
            'consenso.accepted' => 'Devi accettare l\'informativa sulla privacy per continuare.',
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
