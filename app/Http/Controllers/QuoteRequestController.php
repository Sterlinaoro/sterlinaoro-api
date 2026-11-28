<?php

namespace App\Http\Controllers;

use App\Quotes\QuoteLeadBuilder;
use App\Quotes\QuoteNotificationMail;
use App\Zoho\ZohoLeadClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class QuoteRequestController extends Controller
{
    public function store(Request $request, ZohoLeadClient $zoho): JsonResponse
    {
        $data = $request->validate([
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
        ]);
        $data['voci'] = $data['voci'] ?? [];

        if ($data['voci'] === [] && trim((string) ($data['testo_libero'] ?? '')) === '') {
            return response()->json([
                'message' => 'Servono almeno le voci o il testo libero.',
                'errors' => ['voci' => ['Servono almeno le voci o il testo libero.']],
            ], 422);
        }

        $user = $request->user();
        $leadId = $zoho->createLead(QuoteLeadBuilder::build($data, $user->email));

        try {
            Mail::to(config('sterlinaoro.quote_notify_to'))
                ->send(new QuoteNotificationMail($data, $user->email, $leadId));
        } catch (\Throwable $e) {
            if ($leadId === null) {
                Log::error('Richiesta di quotazione: né lead né email ('.get_class($e).')');

                return response()->json(['error' => 'invio_non_riuscito'], 502);
            }
            Log::warning('Richiesta di quotazione: email di notifica non inviata ('.get_class($e).')');
        }

        $user->quoteRequests()->create([
            'status' => $leadId ? 'lead_creato' : 'lead_non_creato',
            'zoho_lead_id' => $leadId,
            'created_at' => now(),
        ]);

        return response()->json(['stato' => 'ricevuta'], 201);
    }
}
