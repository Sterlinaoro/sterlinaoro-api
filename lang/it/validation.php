<?php

// Solo le regole usate dal servizio.
return [
    'accepted' => 'Il campo :attribute deve essere accettato.',
    'array' => 'Il campo :attribute deve essere un elenco.',
    'email' => 'Il campo :attribute deve essere un indirizzo email valido.',
    'in' => 'Il valore selezionato per :attribute non è valido.',
    'integer' => 'Il campo :attribute deve essere un numero intero.',
    'max' => [
        'array' => 'Il campo :attribute non può contenere più di :max elementi.',
        'numeric' => 'Il campo :attribute non può essere maggiore di :max.',
        'string' => 'Il campo :attribute non può superare :max caratteri.',
    ],
    'min' => [
        'array' => 'Il campo :attribute deve contenere almeno :min elementi.',
        'numeric' => 'Il campo :attribute deve essere almeno :min.',
        'string' => 'Il campo :attribute deve contenere almeno :min caratteri.',
    ],
    'numeric' => 'Il campo :attribute deve essere un numero.',
    'present' => 'Il campo :attribute deve essere presente.',
    'regex' => 'Il formato del campo :attribute non è valido.',
    'required' => 'Il campo :attribute è obbligatorio.',
    'string' => 'Il campo :attribute deve essere un testo.',

    'attributes' => [
        'idempotency_key' => 'chiave della richiesta',
        'tipo' => 'tipo',
        'voci' => 'voci',
        'voci.*.descrizione' => 'descrizione',
        'voci.*.quantita' => 'quantità',
        'voci.*.fino_g' => 'fino (g)',
        'testo_libero' => 'testo libero',
        'nome' => 'nome',
        'cognome' => 'cognome',
        'telefono' => 'telefono',
        'citta' => 'città',
        'consenso' => 'consenso',
        'email' => 'email',
        'codice' => 'codice',
        'platform' => 'piattaforma',
        'push_token' => 'token push',
        'period' => 'periodo',
        'min_eur_g' => 'soglia minima',
        'max_eur_g' => 'soglia massima',
    ],
];
