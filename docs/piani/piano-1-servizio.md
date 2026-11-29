# N52 Piano 1 — Servizio «api» e catalogo — piano di lavoro

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Obiettivo:** il servizio «api» funziona sull'ambiente di prova `api-prova.sterlinaoro.it`:
- accesso con codice via email;
- installazioni anonime con soglie e notifiche push;
- prezzi e catalogo presi da WordPress;
- richieste di quotazione verso Zoho.

Il catalogo monete del sito è corretto, e su staging27 c'è l'endpoint del catalogo per l'app.

**Architettura:** un'applicazione Laravel separata da WordPress, sullo stesso hosting SiteGround, con un database
MySQL proprio. Legge prezzi e catalogo dal WordPress del sito tramite HTTP. Conserva solo email, installazioni anonime
con soglie €/g e metadati delle richieste. Le tabelle dell'installazione non hanno legami con gli account.

**Stack:**
- PHP 8.4, Laravel 13 (12 se PHP 8.4 non si può usare da riga di comando: regola in F0.4);
- Laravel Sanctum per i token, PHPUnit per i test, MySQL 8.4 in prova e SQLite in memoria nei test;
- WordPress con mu-plugin per il catalogo; test WordPress con `wp eval-file` (stile N46).

**Spec:** [progetto-esecutivo.md](progetto-esecutivo.md), approvato da Enzo il 2026-11-28. Chi esegue legge
entrambi.

## Piani del progetto N52

| Piano | Contenuto | Quando |
|---|---|---|
| **1 (questo)** | Prerequisiti, correzione del catalogo, servizio «api» in prova, endpoint del catalogo sullo staging | Ora |
| 2 | App Expo (F2) e prove interne (F3) | Si scrive a metà del Piano 1, quando le interfacce sono provate |
| 3 | Testi legali e degli store, pagina di presentazione, revisione di sicurezza, servizio e mu-plugin in produzione, pubblicazione (F4–F5) | Si scrive dopo il Piano 2 |

## Vincoli globali

Valori copiati dal progetto esecutivo. Valgono per ogni task.

- Il server non riceve mai quantità, grammi, valori o composizione del portafoglio. Unica eccezione:
  `POST /v1/quote-requests` (§2, §9).
- `installations` e `thresholds` non hanno colonne verso `users`. Nessuna richiesta porta insieme il token dell'account
  e la credenziale dell'installazione (§5.2, §6.3).
- Gli avvisi arrivano solo con notifica push, mai via email (§2 G4).
- Le soglie sono in €/g, multipli di 0,50 (§6.3).
- Codice di accesso: 6 cifre, valido 10 minuti, al massimo 5 tentativi. La risposta a `POST /v1/auth/code` è sempre
  «inviato» (§6.1, §9).
- Le installazioni senza contatti da 180 giorni si cancellano (§5.2).
- Prezzi solo dal WordPress del sito, mai da MetalPriceAPI. Prezzi, storico e catalogo solo con il token dell'account
  (§3, §9).
- Grafico: periodi `24h`, `1w`, `1m`, `1y`, al massimo circa 300 punti (§2 G2, §6.2). 1 oncia = 31,1035 g.
- Lead Zoho con la stessa struttura di `SterlinaOro_Zoho_CRM::build_lead_data()` e `Lead_Source = "App"`. Notifica
  interna a `servizioclienti@sterlinaoro.it`, nello stesso formato di `sterlinaoro_send_notification_email()` (§5.1).
- Notifiche push con Expo Push Service, con i testi del §6.4 (bozza: la versione finale la approva Enzo nel Piano 3).
- Nei log niente email in chiaro: vanno mascherate (§5.2).
- HTTPS con HSTS. Segreti solo nel `.env` del server, copiato in 1Password, mai nel repository (§3, §9).
- Il codice sta in `C:\Users\abyss\dev\sterlinaoro-api` (fuori da OneDrive), con copia remota nell'organizzazione
  GitHub aziendale di KPM (§3, §11.6).
- Produzione di sterlinaoro.it e DNS: si toccano solo con l'ok esplicito di Enzo, sempre dopo la prova sullo staging
  (CLAUDE.md).
- Testi per il pubblico (email del codice, pagina di cancellazione): in questo piano sono provvisori, li approva Enzo
  prima della pubblicazione (Piano 3).

## Punti critici da controllare

Situazioni che la spec non nomina ma che toccano chi userà il servizio. Ognuna ha un test nel task indicato.

1. **WordPress risponde con la pagina dell'anti-bot** (HTML con codice 200) o con un JSON senza prezzo. L'importazione
   non salva niente, scrive un avviso nel log e `/v1/health` segnala il prezzo vecchio dopo 15 minuti → Task 7.
2. **Email scritta in modo diverso** (« Mario@Example.IT »): è sempre lo stesso account, perché l'email si normalizza
   togliendo gli spazi e passando alle minuscole → Task 4.
3. **Soglia uguale al prezzo** o soglia minima ≥ massima. Il prezzo uguale alla soglia la fa scattare (≥ e ≤); minima
   ≥ massima dà 422 → Task 6 e Task 8.
4. **Expo non raggiungibile** (HTTP 5xx o timeout): la soglia resta attiva e riprova al ciclo successivo. Con
   `DeviceNotRegistered` il codice push si azzera e la soglia si considera scattata → Task 8.
5. **Zoho non risponde o rifiuta**: l'email interna parte comunque, con «LEAD NON IN ZOHO», e l'app riceve 201. Solo
   se falliscono sia Zoho sia l'email l'app riceve 502 → Task 10.

---

## Fase 0 — Prerequisiti (azioni di Enzo e verifiche)

Non sono task di codice. Ognuno ha un esito da annotare in
`Sterlinaoro.it\Sviluppo\N52-app\progress.md` (registro del progetto, come per la N46).

- [ ] **F0.1 GitHub (Enzo).**
  - Crea l'organizzazione GitHub aziendale intestata a KPM, con proprietari Enzo e Alessio e verifica in due passaggi
    obbligatoria.
  - Crea il repository privato `sterlinaoro-api`.
  - Dà a Claude il permesso di scrittura, come preferisce: Git Credential Manager sul PC oppure una chiave SSH dedicata.
- [ ] **F0.2 PHP sul PC (Claude).** Installa PHP 8.4 NTS x64 da ZIP in `C:\Users\abyss\php84` e `composer.phar` nella
  stessa cartella, con l'installazione per utente usata per Node.
  - Estensioni da attivare in `php.ini`: `curl`, `fileinfo`, `intl`, `mbstring`, `openssl`, `pdo_sqlite`, `sodium`,
    `zip`.
  - Verifica: `/c/Users/abyss/php84/php.exe -m` le elenca tutte.
- [ ] **F0.3 Sito di prova su SiteGround (Enzo, con Claude).**
  - Crea il sito `api-prova.sterlinaoro.it` come nuovo sito in Site Tools, con PHP 8.4, SSL attivo e un database MySQL
    con il suo utente.
  - La modifica DNS del sottodominio richiede l'ok di Enzo, già dato con questo passo.
- [ ] **F0.4 PHP da riga di comando sul server (Claude).** Va trovato come lanciare PHP 8.4 in SSH per `artisan` e
  `composer`. Il 28/11 `/usr/local/php84/bin/php` è la versione CGI e non accetta `-r`.
  - Si prova `php -v` dentro la cartella del sito appena creato e `/usr/local/php84/bin/php -q`.
  - **Regola:** se PHP ≥ 8.3 funziona da riga di comando con `composer` e `artisan`, si usa Laravel 13. Altrimenti si
    usa Laravel 12 su PHP 8.2, e si annota l'aggiornamento a Laravel 13 prima di febbraio 2027, quando Laravel 12 esce
    dal supporto di sicurezza.
- [ ] **F0.5 Anti-bot (Claude).** Si pubblica una pagina statica di prova su `api-prova` e la si richiama con
  `curl -A "okhttp/4.12.0"` e con `curl -A "Expo/2.0 CFNetwork"`. Atteso: risposta 200 con il contenuto, non la pagina
  `sgcaptcha`.
  - Se arriva la pagina captcha: si chiede all'assistenza SiteGround di escludere il sottodominio.
  - Se l'assistenza non risolve: si decide con Alessio (§11.8) e il piano si ferma qui.
- [ ] **F0.6 Zoho (Enzo o Alessio, nell'account condiviso).**
  - Crea un Self Client con il permesso `ZohoCRM.modules.leads.CREATE` e genera il refresh token. I dati vanno in
    1Password e nel `.env`, mai in chat.
  - Aggiunge il valore «App» all'elenco «Lead Source» del modulo Lead.
- [ ] **F0.7 Expo (Enzo).** Crea l'account Expo dell'azienda e il token di accesso per le notifiche (Access token, con
  «Enhanced security for push» attivo).
- [ ] **F0.8 Posta (Enzo).** Crea la casella `app@sterlinaoro.it` su SiteGround. I dati SMTP vanno in 1Password.
- [ ] **F0.9 Cron (Enzo).** In Site Tools aggiunge per `api-prova` il cron
  `* * * * * <php CLI di F0.4> /home/customer/www/api-prova.sterlinaoro.it/app/artisan schedule:run`. Se l'intervallo
  di un minuto non è disponibile, ogni 2 minuti: lo scheduler regge entrambi.

- [ ] **F0.10 Certificato dello staging (Enzo), aggiunto il 28/11 durante l'esecuzione.** Il certificato attuale
  copre `*.sterlinaoro.it` ma non `www.staging27.sterlinaoro.it`, e il server rimanda sempre al www. Così il servizio
  di prova non può leggere prezzi e catalogo dallo staging senza aggirare TLS, cosa vietata.
  - In Site Tools dello staging va installato un certificato Let's Encrypt che copra `www.staging27.sterlinaoro.it`.
  - Il Task 12 ne dipende.

## Struttura dei file

**Repository `sterlinaoro-api`** (Laravel; sono elencati solo i file del progetto):

```
config/sterlinaoro.php                    configurazione da .env (WP, Zoho, Expo, notifiche)
routes/api.php                            tutte le rotte /v1 (apiPrefix '' in bootstrap/app.php)
routes/web.php                            pagina di cancellazione account
routes/console.php                        pianificazione dei comandi
app/Http/Middleware/AuthInstallation.php  credenziale «Installation <id>:<segreto>»
app/Http/Middleware/RejectPortfolioFields.php
app/Http/Middleware/SecurityHeaders.php   HSTS e intestazioni di base
app/Logging/MaskEmails.php                processore Monolog che maschera le email
app/Auth/LoginCodeService.php             emissione e verifica dei codici
app/Http/Controllers/{AuthController,AccountController,InstallationController,PriceController,CatalogController,QuoteRequestController,HealthController,AccountDeletionPageController}.php
app/Prices/{PricePoint,WordPressPriceClient,PriceHistory}.php
app/Push/ExpoPushClient.php
app/Alerts/ThresholdChecker.php
app/Catalog/WordPressCatalogClient.php
app/Zoho/ZohoLeadClient.php
app/Quotes/{QuoteLeadBuilder,QuoteNotificationMail}.php
app/Mail/LoginCodeMail.php
app/Console/Commands/{ImportPrices,PruneInstallations}.php
app/Models/{User,LoginCode,Installation,Threshold,Price,QuoteRequest}.php
database/migrations/…                     una migrazione per tabella (§5.2)
resources/views/mail/{login-code,quote-notification}.blade.php
resources/views/cancella-account.blade.php
tests/Feature/…  tests/Unit/…             un file per task, nomi nei task
deploy/deploy.sh                          rilascio via SSH (Task 12)
```

**Lato WordPress** in `Sterlinaoro.it\Sviluppo\N52-app\` (OneDrive va bene: sono file piccoli, senza dipendenze):

```
wp-content/mu-plugins/sto-app-catalogo.php
dati/n52-d1-catalogo.php                  correzione del catalogo (dry-run e apply)
test/_lib.php                             copiato dalla N46
test/test-d1-catalogo.php  test/test-d2-catalogo-endpoint.php
deploy/sto-n52-deploy.sh  deploy/mkmanifest.sh   copiati dalla N46 (vedi Task 2)
progress.md
```

---

### Task 1: Correzione dei dati del catalogo monete (WordPress)

**Files:**
- Create: `N52-app/dati/n52-d1-catalogo.php`, `N52-app/test/test-d1-catalogo.php`, `N52-app/test/_lib.php` (copia di
  `N46-newsletter/test/_lib.php`)

**Interfaces:**
- Produces: l'opzione `sterlinaoro_catalog_coins` corretta, che il Task 2 legge.

Valori (letti in produzione il 28/11). Prima di applicarli, Enzo conferma che il Marengo Austriaco del catalogo è la
moneta da **8 fiorini**. Oggi nome e `grams_fine` sono quelli degli 8 fiorini; peso e oro mostrati sono quelli dei
4 fiorini.

| pkey | campo | ora | nuovo |
|---|---|---|---|
| marengo_austriaco | peso_g / peso_ozt | `3,226 g` / `0,1037 ozt` | `6,452 g` / `0,2074 ozt` |
| marengo_austriaco | oro_g / oro_ozt | `2,903 g` / `0,0933 ozt` | `5,806 g` / `0,1867 ozt` |
| britannia_100 | grams_fine | `31.1045` | `31.1035` |
| usd_50_eagle | grams_fine | `31.1045` | `31.1035` |
| usd_50_eagle | peso_g / peso_ozt / titolo_lega / oro_g / oro_ozt | `33,93` / `1,09` / `916,66` / `31,1` / `1` | `33,931 g` / `1,0909 ozt` / `916²⁄₃ (22 kt)` / `31,103 g` / `1,0000 ozt` (stesso formato del Krugerrand) |

- [ ] **Step 1: Scrivere il test** `test-d1-catalogo.php` (con `t()` di `_lib.php`). Verifica che, dopo l'apply,
  ogni valore della colonna «nuovo» sia nell'opzione e che le altre 21 voci siano identiche a quelle salvate prima
  nel file `~/sto-n52-payload/catalogo-prima.json`.
- [ ] **Step 2: Eseguire il test sullo staging prima della correzione.**
  Run: `ssh … 'cd ~/www/staging27.sterlinaoro.it/public_html && wp eval-file -' < test/test-d1-catalogo.php`
  Expected: KO sulle 3 voci da correggere.
- [ ] **Step 3: Implementare `n52-d1-catalogo.php`.**
  - Senza argomenti: dry-run, che stampa «ora → nuovo» e salva `catalogo-prima.json`.
  - Con `apply`: `update_option` solo sui campi della tabella, poi rilettura.
  - Non tocca `sterlinaoro_custom_spreads`: le tre pkey lì non ci sono, verificato il 28/11.
- [ ] **Step 4: Dry-run e apply sullo staging, poi di nuovo il test.** Expected: tutto OK.
- [ ] **Step 5: Produzione, con l'ok di Enzo dopo che ha visto il dry-run.**
  - Prima il dry-run, poi l'apply e il test sul server di produzione.
  - Controllo dal browser: la pagina del Marengo Austriaco e le tabelle prezzi di Britannia ed Eagle.
  - Il registro va in `progress.md` e in `_meta/log.md`.

### Task 2: Endpoint del catalogo su WordPress (staging)

**Files:**
- Create: `N52-app/wp-content/mu-plugins/sto-app-catalogo.php`, `N52-app/test/test-d2-catalogo-endpoint.php`,
  `N52-app/deploy/sto-n52-deploy.sh`, `N52-app/deploy/mkmanifest.sh`

**Interfaces:**
- Produces:
  - `GET /wp-json/sto-app/v1/catalogo` con l'intestazione `X-STO-App-Key: <STO_APP_CATALOG_KEY>`, costante del
    wp-config. Risposta 200:
    `{"versione":"<md5 di monete>","monete":[{"pkey":"sterlina_nc","nome":"Sterlina Nuovo Conio","peso_g":7.988,"titolo_millesimi":916.667,"fino_g":7.3224,"img_url":"…","ordine":5}]}`,
    ordinata per `sort_order`;
  - 401 `{"error":"chiave_non_valida"}` senza la chiave o con una chiave sbagliata.
- Produces anche le funzioni pure `sto_app_parse_grammi(string): ?float` e `sto_app_parse_titolo(string): ?float`.

- [ ] **Step 1: Copiare gli strumenti di rilascio della N46.**
  - Copiare `deploy/sto-n46-deploy.sh` e `deploy/mkmanifest.sh` da `N46-newsletter` in `N52-app/deploy/`, sostituendo
    `sto-n46-payload` → `sto-n52-payload` e `N46-newsletter` → `N52-app`.
  - Verifica: `grep -ci n46 deploy/*` dà 0.
- [ ] **Step 2: Scrivere il test** `test-d2-catalogo-endpoint.php`:
  - `sto_app_parse_grammi('33,437 g') === 33.437`, `('33,93') === 33.93`, `('') === null`;
  - `sto_app_parse_titolo('900 (21,6 kt)') === 900.0`;
  - `sto_app_parse_titolo('916²⁄₃ (22 kt)')` vale 916.667 con scarto massimo 0.001;
  - `sto_app_parse_titolo('999,9') === 999.9`, `('916,66') === 916.66`;
  - richiesta REST interna (`rest_do_request`) senza chiave → 401; con la chiave → 200, 24 voci, ognuna con
    `fino_g > 0`, ordinate per `ordine`;
  - `versione` cambia se cambia una voce.
- [ ] **Step 3: Eseguire il test sullo staging prima del rilascio.**
  Expected: errore «funzione non definita».
- [ ] **Step 4: Implementare il mu-plugin.**
  - La chiave si confronta con `hash_equals`.
  - Se `STO_APP_CATALOG_KEY` non è definita, l'endpoint risponde 401 a tutti.
  - Intestazione `Cache-Control: private, max-age=300`.
- [ ] **Step 5: Prepararlo sullo staging.**
  - Generare la chiave (32 byte casuali, in esadecimale) e salvarla in 1Password.
  - Copia del wp-config in `~/sto-private-backups/`, poi
    `wp config set STO_APP_CATALOG_KEY <chiave> --type=constant`.
  - Rilascio: `mkmanifest.sh N52-D2 staging27.sterlinaoro.it mu-plugins/sto-app-catalogo.php`, poi deploy prima in
    dry-run e poi con apply.
- [ ] **Step 6: Eseguire di nuovo il test sullo staging.** Expected: tutto OK.
  La produzione si fa nel Piano 3.

### Task 3: Fondamenta del servizio Laravel

**Files:**
- Create: progetto Laravel in `C:\Users\abyss\dev\sterlinaoro-api`, `config/sterlinaoro.php`,
  `app/Http/Middleware/{SecurityHeaders,RejectPortfolioFields}.php`, `app/Logging/MaskEmails.php`,
  `app/Http/Controllers/HealthController.php`, `.env.example`
- Test: `tests/Feature/HealthTest.php`, `tests/Feature/RejectPortfolioFieldsTest.php`, `tests/Unit/MaskEmailsTest.php`

**Interfaces:**
- Produces:
  - `config('sterlinaoro.wp_base_url')`, `.wp_catalog_key`, `.zoho.{client_id,client_secret,refresh_token,accounts_url,api_domain}`, `.expo_access_token`, `.quote_notify_to`, `.lead_source` (predefinito `App`);
  - alias di middleware `reject.portfolio`, applicato a tutte le rotte `/v1` tranne `quote-requests.store`;
  - `GET /v1/health`.

- [ ] **Step 1: Creare il progetto.**
  - `composer create-project laravel/laravel sterlinaoro-api` con la versione decisa in F0.4.
  - Poi `php artisan install:api` (Sanctum) e `apiPrefix: ''` in `bootstrap/app.php`.
  - `APP_TIMEZONE=UTC`. Nel `phpunit.xml`: SQLite in memoria.
  - `git init` e primo commit, poi remote verso il repository di F0.1.
- [ ] **Step 2: Scrivere i test.**
  - `HealthTest::test_health_returns_ok`: `GET /v1/health` senza autenticazione → 200 `{"ok":true}`. Il campo
    `prezzo_aggiornato` lo aggiunge il Task 7.
  - `RejectPortfolioFieldsTest::test_rejects_portfolio_keys_anywhere_in_body`: su una rotta di prova protetta, un
    corpo con `{"a":{"fino_g":1}}` → 422 `{"error":"campo_non_ammesso"}`. Chiavi vietate a qualunque profondità:
    `voci`, `items`, `portafoglio`, `quantita`, `fino_g`, `grammi`, `valore`, `peso`, `titolo`.
  - `test_quote_route_is_exempt`: la rotta con nome `quote-requests.store` non è filtrata.
  - `MaskEmailsTest`: `"login mario.rossi@example.it ok"` → `"login m***@example.it ok"`.
  - `test_hsts_header_on_https`: con HTTPS c'è `Strict-Transport-Security: max-age=31536000`.
- [ ] **Step 3: Eseguire i test.**
  Run: `/c/Users/abyss/php84/php.exe artisan test`
  Expected: FAIL.
- [ ] **Step 4: Implementare middleware, processore di log e controller della salute.** Il processore si aggancia
  con `tap` al canale `stack` in `config/logging.php`.
- [ ] **Step 5: Eseguire i test.** Expected: PASS.
- [ ] **Step 6: Commit** `feat: fondamenta del servizio (health, sicurezza, log)`.

### Task 4: Accesso con codice via email

**Files:**
- Create: migrazioni `users` (rimpiazza quella predefinita: id, email unica, `terms_accepted_at`, `last_seen_at`,
  timestamps; niente name e password) e `login_codes` (id, email, `code_hash`, `expires_at`, `attempts`, `created_at`)
- Create: `app/Auth/LoginCodeService.php`, `app/Mail/LoginCodeMail.php`, `resources/views/mail/login-code.blade.php`,
  `AuthController`
- Test: `tests/Feature/AuthCodeTest.php`

**Interfaces:**
- Produces:
  - `POST /v1/auth/code {email}` → 202 `{"stato":"inviato"}`, sempre;
  - `POST /v1/auth/verify {email, codice, accetto_termini?}` → 200 `{"token":"<sanctum>","nuovo_account":bool}`;
    se il codice è sbagliato o scaduto → 422 `{"error":"codice_non_valido"}`; al primo accesso senza
    `accetto_termini:true` → 422 `{"error":"termini_richiesti"}`;
  - `LoginCodeService::issue(string $email): void` e `LoginCodeService::verify(string $email, string $code): bool`,
    che riusa il Task 11.
- Rate limiter `auth-code`: 5 all'ora per email e 20 all'ora per IP; oltre → 429.

- [ ] **Step 1: Scrivere i test** in `AuthCodeTest`:
  - `test_code_request_always_202_and_sends_mail`: `Mail::fake()`; arriva un `LoginCodeMail` all'email normalizzata;
  - `test_email_is_normalized`: `" Mario@Example.IT "` e `"mario@example.it"` danno lo stesso account (punto critico 2);
  - `test_verify_creates_account_only_with_terms`;
  - `test_wrong_code_counts_attempts_and_locks_after_5`: dopo 5 tentativi sbagliati, anche il codice giusto dà 422;
  - `test_code_expires_after_10_minutes`: con `travel(11)->minutes()` → 422;
  - `test_rate_limit_per_email`: la sesta richiesta in un'ora → 429;
  - `test_code_is_stored_hashed`: in `login_codes` non c'è il codice in chiaro.
- [ ] **Step 2: Eseguire i test.** Expected: FAIL.
- [ ] **Step 3: Implementare.**
  - Codice con `random_int(0, 999999)` a 6 cifre (con gli zeri iniziali).
  - Hash con `hash_hmac('sha256', $code, config('app.key'))`, confronto con `hash_equals`.
  - Un nuovo codice cancella i precedenti della stessa email.
  - La verifica riuscita aggiorna `last_seen_at` e cancella il codice.
  - Testo provvisorio dell'email: oggetto «Il tuo codice di accesso a SterlinaOro»; corpo «Il tuo codice è: 123456.
    Vale 10 minuti. Se non l'hai chiesto tu, ignora questa email.»
- [ ] **Step 4: Eseguire i test.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: accesso con codice via email`.

### Task 5: Account: dati, uscita, cancellazione

**Files:**
- Create: `AccountController`
- Test: `tests/Feature/AccountTest.php`

**Interfaces:**
- Consumes: token Sanctum del Task 4.
- Produces (tutti con `auth:sanctum`):
  - `GET /v1/account` → `{"email","creato_il"}`;
  - `POST /v1/auth/logout` → 204, revoca il token corrente;
  - `DELETE /v1/account` → 204, cancella utente, token e `quote_requests` (a cascata).

- [ ] **Step 1: Scrivere i test:**
  - `test_account_requires_token` (401);
  - `test_logout_revokes_only_current_token`;
  - `test_delete_removes_user_tokens_and_quote_requests`: dopo la cancellazione, `users`, `personal_access_tokens` e
    `quote_requests` dell'utente sono vuote;
  - `test_installation_credential_is_rejected_on_account_routes`: `Authorization: Installation x:y` su
    `/v1/account` → 401.
- [ ] **Step 2: Eseguire i test.** Expected: FAIL.
- [ ] **Step 3: Implementare.** La cascata si fa con le chiavi esterne `cascadeOnDelete`; la tabella `quote_requests`
  la crea il Task 10, qui basta una migrazione minima che il Task 10 completa.
- [ ] **Step 4: Eseguire i test.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: account (dati, uscita, cancellazione)`.

### Task 6: Installazione anonima e soglie

**Files:**
- Create: migrazioni `installations` (id ULID, `secret_hash`, `push_token` nullable, `platform` ios|android,
  `last_seen_at`, timestamps) e `thresholds` (id, `installation_id` con chiave esterna e cancellazione a cascata,
  `kind` min|max, `price_eur_g` decimal(8,2), `active` bool, `triggered_at` nullable; chiave unica su installazione e
  tipo)
- Create: `app/Http/Middleware/AuthInstallation.php`, `InstallationController`,
  `app/Console/Commands/PruneInstallations.php`
- Test: `tests/Feature/InstallationTest.php`, `tests/Feature/SeparationTest.php`

**Interfaces:**
- Produces:
  - `POST /v1/installations {platform}` → 201 `{"installation_id":"<ulid>","segreto":"<64 esadecimali>"}`, limite
    10 all'ora per IP;
  - middleware `auth.installation`: legge `Authorization: Installation <id>:<segreto>`, rifiuta `Bearer` con 401 e
    aggiorna `last_seen_at`;
  - `PUT /v1/installation/push-token {push_token}`: deve corrispondere a
    `^(ExponentPushToken|ExpoPushToken)\[[A-Za-z0-9_-]+\]$`;
  - `PUT /v1/installation/thresholds {min_eur_g: number|null, max_eur_g: number|null}` → 200 con le soglie salvate;
  - `GET /v1/installation/thresholds` → `{"min":{"eur_g":95.5,"attiva":true,"scattata_il":null}|null,"max":…}`;
  - `DELETE /v1/installation` → 204;
  - comando `installations:prune`, ogni giorno alle 03:00: cancella le installazioni con `last_seen_at` più vecchio di
    180 giorni.
  - `Installation::findByCredential(string $id, string $secret): ?Installation` (lo usa il Task 8 nei test).

- [ ] **Step 1: Scrivere i test** in `InstallationTest`:
  - `test_create_returns_secret_once_and_stores_hash`;
  - `test_thresholds_must_be_multiples_of_050_and_in_range`: 95.30 → 422, 95.50 → 200, 5 → 422, 1500 → 422
    (intervallo 10–1000 €/g);
  - `test_min_must_be_lower_than_max` (punto critico 3): min 100 e max 100 → 422;
  - `test_changing_a_threshold_reactivates_it`: una soglia scattata con un nuovo valore torna attiva, con
    `triggered_at` nullo;
  - `test_null_removes_threshold`;
  - `test_prune_deletes_installations_idle_180_days`: con 181 giorni senza contatti viene cancellata, con 179 resta.
- [ ] **Step 2: Scrivere i test** in `SeparationTest`:
  - `test_installation_tables_have_no_user_reference`: `Schema::getColumnListing('installations')` e
    `('thresholds')` non contengono colonne che iniziano con `user`;
  - `test_bearer_token_rejected_on_installation_routes`: 401;
  - `test_installation_requests_do_not_log_account_data`: con `Log::spy()`, nessuna voce di log durante le chiamate
    dell'installazione contiene `@` o `user_id`.
- [ ] **Step 3: Eseguire i test.** Expected: FAIL.
- [ ] **Step 4: Implementare.**
  - Il segreto si genera con `bin2hex(random_bytes(32))` e si conserva con `hash('sha256')`.
  - Validazione dei multipli di 0,50 sui centesimi interi: `((int) round($v * 100)) % 50 === 0`.
  - Pianificazione in `routes/console.php`.
- [ ] **Step 5: Eseguire i test.** Expected: PASS.
- [ ] **Step 6: Commit** `feat: installazione anonima e soglie`.

### Task 7: Prezzi: importazione e lettura

**Files:**
- Create: migrazione `prices` (id, `recorded_at` datetime unico, `eur_oz` decimal(10,4), `eur_g` decimal(10,4)),
  `app/Prices/{PricePoint,WordPressPriceClient,PriceHistory}.php`, `app/Console/Commands/ImportPrices.php`,
  `PriceController`
- Test: `tests/Feature/PriceImportTest.php`, `tests/Feature/PriceApiTest.php`, `tests/Unit/PriceHistoryTest.php`

**Interfaces:**
- Produces:
  - `PricePoint` (readonly: `CarbonImmutable $at`, `float $eurOz`, `float $eurG`);
  - `WordPressPriceClient::latest(): ?PricePoint`, che legge
    `GET {wp_base_url}/wp-json/gold-prices/v1/latest/eur` → `{"success":true,"results":{"time":"2026-11-28 14:41:07","eur":"3341.72"}}`.
    ~~L'ora è UTC.~~ **Correzione del 28/11 (revisione finale):** l'ora è quella italiana (Europe/Rome), perché il tema
    salva `current_time('mysql')`. Il servizio la converte in UTC (`STO_WP_TIMEZONE`, predefinito Europe/Rome) e
    rifiuta gli orari futuri. In caso di errore restituisce null;
  - `WordPressPriceClient::history(string $period): array<PricePoint>`, da `/minute/eur/{period}`, con
    `results: [["2026-11-28 14:41:07", 3341.72], …]`;
  - `PriceHistory::downsample(array $points, int $max = 300): array`;
  - comando `prices:import`, ogni 2 minuti: salva il prezzo se `recorded_at` è nuovo. Il collegamento al controllo
    delle soglie lo aggiunge il Task 8;
  - `/v1/health` aggiunge `"prezzo_aggiornato": bool`, vero se `Price::max('recorded_at') >= now()->subMinutes(15)`;
  - `GET /v1/prices/latest` (con `auth:sanctum`) → `{"eur_g":107.44,"eur_oz":3341.72,"rilevato_il":"2026-11-28T14:41:07Z","ritardo_minuti":5}`;
  - `GET /v1/prices/history?period=24h|1w|1m|1y` (con `auth:sanctum`) → `{"period":"1w","punti":[["2026-11-21T14:40:00Z",104.12],…]}`.
    Cache: 2 minuti per 24h, 15 minuti per 1w, 1 ora per 1m, 6 ore per 1y. Un periodo diverso → 422.

- [ ] **Step 1: Scrivere i test:**
  - `PriceImportTest::test_imports_new_price`: `Http::fake` con la risposta d'esempio → una riga con `eur_g`
    107.4387 (scarto massimo 0.0001);
  - `test_same_timestamp_not_duplicated`;
  - `test_captcha_html_is_ignored` (punto critico 1): una risposta 200 HTML `<html>…sgcaptcha…` non salva niente e
    scrive `Log::warning` con «prezzo non valido»;
  - `test_missing_eur_is_ignored`;
  - `HealthTest::test_health_reports_stale_price` (punto critico 1): senza prezzi → `prezzo_aggiornato: false`; con un
    prezzo di 5 minuti fa → `true`; con uno di 16 minuti fa → `false`;
  - `PriceHistoryTest::test_downsample_keeps_last_and_limits_to_300`: 1000 punti → al massimo 300, e l'ultimo è
    l'originale;
  - `PriceApiTest::test_requires_account_token`: con la credenziale dell'installazione → 401;
  - `test_history_converts_oz_to_gram`: 3110.35 €/oz → 100.00 €/g;
  - `test_rejects_unknown_period`: `5y` → 422.
- [ ] **Step 2: Eseguire i test.** Expected: FAIL.
- [ ] **Step 3: Implementare.**
  - Il riduttore tiene un punto ogni `n = ceil(count / max)`, più sempre l'ultimo.
  - Arrotondamento a 2 decimali solo in uscita.
  - Timeout HTTP verso WordPress: 10 secondi.
- [ ] **Step 4: Eseguire i test.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: prezzi (importazione, ultimo prezzo, storico)`.

### Task 8: Controllo delle soglie e notifiche push

**Files:**
- Create: `app/Push/ExpoPushClient.php`, `app/Alerts/ThresholdChecker.php`
- Modify: `app/Console/Commands/ImportPrices.php`: dopo il salvataggio di un prezzo nuovo chiama
  `ThresholdChecker::run($eurG)`
- Test: `tests/Feature/ThresholdCheckerTest.php`

**Interfaces:**
- Consumes: `Installation` e `Threshold` (Task 6), il nuovo prezzo da `prices:import` (Task 7).
- Produces:
  - `ExpoPushClient::send(array $messages): array`: `POST https://exp.host/--/api/v2/push/send` con
    `Authorization: Bearer {expo_access_token}` e blocchi da 100 messaggi. Restituisce i biglietti di risposta e, se
    HTTP fallisce, lancia `PushUnavailableException`;
  - `ThresholdChecker::run(float $eurG): int`: restituisce quante soglie sono scattate.
- Testi del §6.4: titolo «SterlinaOro»; per la massima «Il tuo oro ha raggiunto la soglia massima che hai impostato.
  Apri l'app per vedere il valore.»; per la minima «Il tuo oro è sceso sotto la soglia minima che hai impostato. Apri
  l'app per vedere il valore.». Dati del messaggio: `{"tipo":"soglia","soglia":"max"|"min"}`, con `sound:"default"`,
  `priority:"high"`, `channelId:"avvisi"`.

- [ ] **Step 1: Scrivere i test** in `ThresholdCheckerTest`, con `Http::fake` verso exp.host:
  - `test_max_triggers_when_price_reaches_it`: soglia 110.00, prezzo 110.00 → un messaggio con il testo «massima»,
    soglia `active=false` e `triggered_at` valorizzato (punto critico 3);
  - `test_min_triggers_when_price_falls_to_it`;
  - `test_price_between_thresholds_sends_nothing`;
  - `test_triggered_threshold_is_not_sent_twice`;
  - `test_expo_down_keeps_threshold_active` (punto critico 4): risposta 503 → nessuna soglia segnata come scattata;
  - `test_device_not_registered_clears_token_and_marks_triggered`;
  - `test_installation_without_token_marks_triggered_without_sending`;
  - `test_import_runs_threshold_check_only_for_new_price`: `prices:import` con un prezzo nuovo chiama il controllo,
    con lo stesso orario no.
- [ ] **Step 2: Eseguire i test.** Expected: FAIL.
- [ ] **Step 3: Implementare.**
  - Selezione delle soglie: (`kind=max` e `price_eur_g <= prezzo`) oppure (`kind=min` e `price_eur_g >= prezzo`),
    con `active=true`.
  - Una soglia si segna come scattata solo dopo un biglietto `ok` o `DeviceNotRegistered`.
- [ ] **Step 4: Eseguire i test.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: controllo soglie e notifiche push`.

### Task 9: Catalogo nel servizio

**Files:**
- Create: `app/Catalog/WordPressCatalogClient.php`, `CatalogController`
- Test: `tests/Feature/CatalogTest.php`

**Interfaces:**
- Consumes: l'endpoint del Task 2.
- Produces: `GET /v1/catalog` (con `auth:sanctum`), con lo stesso JSON dell'endpoint WordPress. Cache di 1 ora; se
  WordPress non risponde, serve l'ultima copia valida senza scadenza (`Cache::forever` sotto la chiave
  `catalogo.ultimo`). Se non c'è nessuna copia → 503 `{"error":"catalogo_non_disponibile"}`.

- [ ] **Step 1: Scrivere i test:**
  - `test_catalog_proxies_with_key_header`: `Http::fake` verifica l'intestazione `X-STO-App-Key`;
  - `test_serves_last_good_copy_when_wordpress_fails`;
  - `test_503_when_never_loaded`;
  - `test_requires_account_token`.
- [ ] **Step 2: Eseguire i test.** Expected: FAIL.
- [ ] **Step 3: Implementare.**
- [ ] **Step 4: Eseguire i test.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: catalogo monete per l'app`.

### Task 10: Richieste di quotazione verso Zoho

**Files:**
- Modify: migrazione `quote_requests` (id, `user_id` con chiave esterna e cancellazione a cascata, `status`
  lead_creato|lead_non_creato, `zoho_lead_id` nullable, `created_at`). **Nessun contenuto della richiesta**.
- Create: `app/Zoho/ZohoLeadClient.php`, `app/Quotes/{QuoteLeadBuilder,QuoteNotificationMail}.php`,
  `resources/views/mail/quote-notification.blade.php`, `QuoteRequestController`
- Test: `tests/Feature/QuoteRequestTest.php`, `tests/Unit/QuoteLeadBuilderTest.php`

**Interfaces:**
- Produces:
  - `POST /v1/quote-requests` (rotta `quote-requests.store`, con `auth:sanctum`, limite 5 all'ora per utente):
    `{tipo: "vendo"|"compro", voci: [{descrizione: string≤120, quantita: int 1–10000, fino_g: number|null}] (≤30), testo_libero: string≤1000|null, nome: ≤60, cognome: ≤60, telefono: /^[0-9 +]{6,20}$/, citta: ≤60, consenso: accepted}`.
    Servono almeno le voci o il testo libero. Risposta 201 `{"stato":"ricevuta"}`;
  - `QuoteLeadBuilder::build(array $req, string $email): array`, con i campi Zoho: `Last_Name`, `First_Name`,
    `Phone`, `Email`, `City`, `Description`, `Lead_Source` (= config `lead_source`) e `Tag`
    (`[{name:"Vendita"|"Acquisto"},{name:"App"}]`);
  - `ZohoLeadClient::createLead(array $lead): ?string`: token da `{accounts_url}/oauth/v2/token` (refresh_token)
    tenuto in cache 55 minuti; `POST {api_domain}/crm/v6/Leads` con `{"data":[lead],"trigger":["workflow"]}`. Con 401
    rinnova il token e riprova una volta; in caso di errore restituisce null.
- Formato di `Description`, come i moduli del sito (`zoho-crm.php:111-116`): righe `Operazione: Vendita|Acquisto`,
  `Quantità/Tipologia: 2 × Sterlina Nuovo Conio (7,3224 g fino); 1 × Lingotto 50 g`, `Note: <testo libero>`,
  `Fonte: App SterlinaOro`. Le righe vuote si tolgono.
- Email interna a `servizioclienti@sterlinaoro.it`, con il formato di `sterlinaoro_send_notification_email()`
  (`form-handler.php:194-232`):
  - prima riga «Nuova richiesta di quotazione ricevuta dall'app.»;
  - oggetto `[SterlinaOro App] ` + (`⚠️ LEAD NON IN ZOHO — ` se manca il lead) + `Nuova richiesta — Vendita — Nome Cognome`.

- [ ] **Step 1: Scrivere i test:**
  - `QuoteLeadBuilderTest::test_maps_fields_like_site_forms`: tutti i campi e le righe di `Description` esatte
    dell'esempio sopra, `Lead_Source` «App»;
  - `QuoteRequestTest::test_creates_lead_and_sends_email`: `Http::fake` con Zoho 201 e `details.id`; `Mail::fake`;
    stato `lead_creato`; l'email contiene il link `https://crm.zoho.eu/crm/org/tab/Leads/<id>`;
  - `test_zoho_failure_still_emails_with_warning` (punto critico 5): Zoho 500 → 201 all'app, email con
    «LEAD NON IN ZOHO», stato `lead_non_creato`;
  - `test_both_fail_returns_502`: Zoho 500 e invio dell'email con eccezione → 502
    `{"error":"invio_non_riuscito"}`;
  - `test_requires_items_or_free_text`;
  - `test_no_request_content_is_stored`: dopo la richiesta, `quote_requests` ha solo le colonne previste, e nessuna
    colonna contiene il telefono;
  - `test_rate_limit_5_per_hour`.
- [ ] **Step 2: Eseguire i test.** Expected: FAIL.
- [ ] **Step 3: Implementare.** L'ordine è: lead, poi email (con l'id del lead o con l'avviso), poi la riga in
  `quote_requests`.
- [ ] **Step 4: Eseguire i test.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: richieste di quotazione verso Zoho`.

### Task 11: Pagina web di cancellazione dell'account

**Files:**
- Create: `AccountDeletionPageController`, `resources/views/cancella-account.blade.php`, rotte in `routes/web.php`
- Test: `tests/Feature/AccountDeletionPageTest.php`

**Interfaces:**
- Consumes: `LoginCodeService::issue/verify` (Task 4).
- Produces: `GET /cancella-account` (modulo per l'email), `POST /cancella-account/codice` (invia il codice, risposta
  sempre uguale), `POST /cancella-account/conferma {email, codice}`: cancella l'account e mostra «Account cancellato».
  Con CSRF, e con i limiti di `auth-code`.

- [ ] **Step 1: Scrivere i test:**
  - `test_full_flow_deletes_account`;
  - `test_unknown_email_gets_same_response`;
  - `test_wrong_code_does_not_delete`.
- [ ] **Step 2: Eseguire i test.** Expected: FAIL.
- [ ] **Step 3: Implementare.** Testi provvisori in italiano. La pagina spiega anche che l'installazione e le soglie si
  cancellano dall'app o da sole dopo 180 giorni (§6.1).
- [ ] **Step 4: Eseguire i test.** Expected: PASS.
- [ ] **Step 5: Commit** `feat: pagina web di cancellazione account`.

### Task 12: Rilascio su `api-prova` e prova completa

**Files:**
- Create: `deploy/deploy.sh`, `docs/rilascio.md` (passi e variabili d'ambiente, senza valori)

**Interfaces:**
- Consumes: tutto il servizio, F0.3–F0.9.
- Produces: `https://api-prova.sterlinaoro.it/v1/*` funzionante, con `wp_base_url = https://www.staging27.sterlinaoro.it`.

- [ ] **Step 1: Struttura sul server.**
  - Il codice va in `~/www/api-prova.sterlinaoro.it/app/` (clone da GitHub con una chiave di sola lettura del
    server).
  - `public_html` diventa un collegamento a `app/public`. Se SiteGround non lo accetta: `public_html/index.php` con i
    percorsi verso `../app`, come nella guida Laravel per l'hosting condiviso.
  - `.env` in `app/.env` con permessi 600, copiato in 1Password.
- [ ] **Step 2: `deploy/deploy.sh <ambiente>`.** Esegue via SSH:
  - `git fetch` e `git reset --hard origin/main`;
  - `composer install --no-dev --optimize-autoloader`;
  - `artisan migrate --force`, `config:cache`, `route:cache`.
  Il PHP da riga di comando è quello di F0.4. Lo script si ferma al primo errore.
- [ ] **Step 3: Rilascio e prova di fumo con `curl -A "okhttp/4.12.0"`.** Expected:
  - `GET /v1/health` → 200 JSON con `prezzo_aggiornato: true` entro 5 minuti dal primo cron;
  - `GET /v1/prices/latest` senza token → 401;
  - le intestazioni contengono `Strict-Transport-Security`.
- [ ] **Step 4: Prova completa con l'indirizzo aziendale di Enzo, che riceve il codice.**
  - Accesso e token; ultimo prezzo, storico `1w` e catalogo (24 voci).
  - Installazione con un codice push di prova; soglia massima appena sotto il prezzo attuale (multiplo di 0,50); al
    ciclo successivo la soglia risulta «scattata». La notifica vera si prova nel Piano 2 con l'app.
  - Richiesta di quotazione con cognome «PROVA N52»: lead in Zoho con fonte «App» ed email a servizioclienti. **Enzo
    cancella poi il lead di prova** (come nella N46).
  - Cancellazione dell'account dalla pagina web.
- [ ] **Step 5: Registro.**
  - Esiti in `N52-app/progress.md` e `_meta/log.md`.
  - Copia del piano in `docs/piani/` del repository.
  - Tag `v0.1-prova`.

---

## Dopo questo piano

- Scrivere il **Piano 2 (app Expo)** sulle interfacce provate qui: rotte, formati JSON e credenziali dei Task 4–10.
- Il Piano 3 porta in produzione il mu-plugin del catalogo, il servizio su `api.sterlinaoro.it` e i testi definitivi.
