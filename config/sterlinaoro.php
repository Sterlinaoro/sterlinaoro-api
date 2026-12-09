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
    'lead_source' => env('STO_LEAD_SOURCE') ?: 'App',
];
