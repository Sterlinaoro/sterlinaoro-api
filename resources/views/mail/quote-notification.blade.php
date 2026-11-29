Nuova richiesta di quotazione ricevuta dall'app.

─────────────────────────────────
Nome:              {!! $req['nome'] !!} {!! $req['cognome'] !!}
Telefono:          {!! $req['telefono'] !!}
Email:             {!! $email !!}
Località:          {!! $req['citta'] !!}
Operazione:        {!! $operation !!}
Quantità/Tipo:     {!! $items !== '' ? $items : 'Non specificata' !!}
Note:              {!! trim((string) ($req['testo_libero'] ?? '')) !== '' ? $req['testo_libero'] : '—' !!}
─────────────────────────────────
@if ($leadId)
Lead Zoho CRM ID:  {!! $leadId !!}
Apri in Zoho:      https://crm.zoho.eu/crm/org/tab/Leads/{!! $leadId !!}
@else
⚠️  Lead NON creato su Zoho CRM: inserirlo a mano dai dati qui sopra.
@endif

— SterlinaOro App
