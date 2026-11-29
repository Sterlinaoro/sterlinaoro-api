# sterlinaoro-api

Servizio dell'app «SterlinaOro – Portafoglio oro» (N52). Progetto e piani nel workspace PXL:
`progetti/sterlinaoro.it/2026-11_app-portafoglio-oro/`.

- `wordpress/`: file lato WordPress (mu-plugin del catalogo, correzione dati, test, strumenti di rilascio).
- il resto: applicazione Laravel (dal Task 3 del Piano 1).

## Sviluppo

Requisiti: PHP 8.4, Composer.

    composer install
    cp .env.example .env && php artisan key:generate
    php artisan test

Configurazione del servizio in `config/sterlinaoro.php` (variabili `STO_*` in `.env`). Le rotte API sono sotto `/v1`.
