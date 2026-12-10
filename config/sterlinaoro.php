<?php

return [
    'wp_base_url' => env('STO_WP_BASE_URL'),
    'wp_catalog_key' => env('STO_WP_CATALOG_KEY'),
    // Fuso dell'ora con cui WordPress salva i prezzi (current_time('mysql') = ora locale del sito).
    'wp_timezone' => env('STO_WP_TIMEZONE') ?: 'Europe/Rome',

    'zoho' => [
        'client_id' => env('STO_ZOHO_CLIENT_ID'),
        'client_secret' => env('STO_ZOHO_CLIENT_SECRET'),
        'refresh_token' => env('STO_ZOHO_REFRESH_TOKEN'),
        'accounts_url' => env('STO_ZOHO_ACCOUNTS_URL') ?: 'https://accounts.zoho.eu',
        'api_domain' => env('STO_ZOHO_API_DOMAIN') ?: 'https://www.zohoapis.eu',
    ],

    'expo_access_token' => env('STO_EXPO_ACCESS_TOKEN'),
    'quote_notify_to' => env('STO_QUOTE_NOTIFY_TO') ?: 'servizioclienti@sterlinaoro.it',
    // Accesso dei revisori degli store: spento se uno dei due valori e' vuoto. L'hash e' password_hash(codice, PASSWORD_BCRYPT).
    'review_email' => env('STO_REVIEW_EMAIL'),
    'review_code_hash' => env('STO_REVIEW_CODE_HASH'),
    // Accesso scaduto dopo questi giorni senza uso del token (S1). Il default vale se la variabile e' vuota o non numerica.
    'token_idle_days' => (int) (env('STO_TOKEN_IDLE_DAYS') ?: 180),
    // Tetto orario complessivo di email con codice (accesso e cancellazione, esclusa l'email dei revisori), R41.
    'code_mail_hourly_cap' => (int) (env('STO_CODE_MAIL_HOURLY_CAP') ?: 100),
    // Allarme: codici sbagliati in un'ora (accesso e cancellazione) oltre i quali si registra un solo errore all'ora.
    'verify_fail_alert' => (int) (env('STO_VERIFY_FAIL_ALERT') ?: 200),
    'lead_source' => env('STO_LEAD_SOURCE') ?: 'App',
    // Aggiornamento obbligatorio dell'app (R38): versione minima x.y.z accettata; vuoto = controllo spento.
    'min_app_version' => env('STO_MIN_APP_VERSION') ?: '',
    // Solo HTTPS (S6): l'API risponde 403 e la pagina di cancellazione reindirizza. Default: acceso in produzione.
    // Prima di accenderlo su un server verificare che dietro al proxy $request->secure() sia vero (docs/rilascio.md).
    'require_https' => (bool) env('STO_REQUIRE_HTTPS', env('APP_ENV') === 'production'),
];
