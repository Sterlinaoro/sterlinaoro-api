# Revisione di sicurezza del servizio (OWASP ASVS 5.0.0, livello 2) — Task 19

## Esito finale (10/12/2026)

La revisione indipendente è del 9/12 ed è riportata integralmente sotto, nella lingua in cui è stata scritta. Questa sezione riassume le correzioni e lo stato finale sul ramo `piano-3` (testa `ffb85f2`, 251 test verdi).

| Difetto | Stato | Correzione (commit) | Test che lo riproduce |
|---|---|---|---|
| D1 Un codice push avvelenato blocca tutti gli avvisi | **Chiuso** | 8ed4924, b320a3b, 95d90ca, ffb85f2 | ThresholdCheckerTest: `test_foreign_token_does_not_block_other_alerts`, `test_poisoned_first_chunk_does_not_stop_second_chunk`, `test_all_foreign_chunk_does_not_block_next_chunk`, `test_foreign_group_rejected_when_our_group_delivered`, `test_misconfigured_credentials_clear_nothing` |
| D2 Righe dei limiti e sessioni mai cancellate, con impronte reversibili | **Chiuso** | fdecf20 | ExpiredRecordsPruneTest |
| D3 Verifica del codice senza limiti | **Chiuso** | c191125, 9c79d78, 5a04239 (servizio); bcbf07f (app) | CodeVerificationHardeningTest, AccountDeletionPageTest, ChiaveLimiterTest |
| M3 Codici non legati allo scopo | **Chiuso** (con D3) | c191125, 5a04239 | `test_deletion_code_cannot_log_in_via_api_even_with_its_richiesta` |

### Comportamento dopo le correzioni
- **Avvisi push (D1):**
  - Un 400 «PUSH_TOO_MANY_EXPERIENCE_IDS» divide il blocco per progetto: una richiesta per gruppo.
  - Gli altri rifiuti di un blocco passano agli invii singoli.
  - Un rifiuto per autorizzazione (401 o 403 con risposta Expo) toglie il codice push solo se nello stesso invio almeno un messaggio è stato consegnato; altrimenti la soglia resta attiva e il giro continua con il blocco successivo. Così un errore di configurazione non cancella nessuno.
  - Una risposta che non viene da Expo (pagina HTML di un proxy) ferma il giro senza cancellare nulla. 5xx, 429 ed errori di rete fermano il giro come prima.
  - Nei log vanno solo conteggi.
- **Dati temporanei (D2):**
  - Il comando `expired-records:prune` gira ogni ora e cancella le righe scadute di `cache` e `cache_locks` e le sessioni oltre la loro durata.
  - Tutte le chiavi dei limiti sono HMAC-SHA256 con APP_KEY (`App\Support\ChiaveLimiter`).
- **Codice di accesso (D3):**
  - Limite di 30 verifiche all'ora per IPv4 o per rete IPv6 /64, comune all'API e alla pagina di cancellazione.
  - Ogni codice è legato a un id di richiesta casuale e a uno scopo (accesso o cancellazione).
  - Sono ammessi 5 tentativi per richiesta e 20 errori in 24 ore per email e per scopo; un tentativo perso per concorrenza non conta.
  - Le email sono solo ASCII, con confronto esatto: su MySQL la collation è `utf8mb4_bin`.
  - La pagina di cancellazione si comporta allo stesso modo per email registrate e non registrate; per le seconde crea un codice che non viene inviato.
  - Gli eventi si registrano con un'impronta HMAC dell'email.
- **App:** l'id della richiesta resta solo in memoria e viene rimandato con il codice.

### Revisione delle correzioni
Ogni correzione ha avuto la sua revisione. Poi un revisore indipendente le ha rilette insieme e ha trovato tre difetti nuovi:
- il passaggio con varianti accentate dell'email su MySQL;
- il 401 di un progetto Expo estraneo;
- un blocco silenzioso dell'iscrizione dalla pagina di cancellazione.

Sono stati corretti in 5a04239, 95d90ca e ffb85f2, e riesaminati da altre due revisioni, senza difetti importanti residui.

### Rischi residui accettati
- **Blocco del codice.** Chi conosce un'email può bloccarne l'accesso dall'app per al massimo 24 ore, rinnovabili. Per farlo deve far arrivare circa 4 email di codice alla vittima. Dalla pagina di cancellazione si blocca solo la pagina.
- **Tentativi possibili.** Ogni account ammette al massimo 40 tentativi al giorno tra i due scopi, cioè circa 2×10⁻⁵ di probabilità al giorno per scopo.
- **Avvisi push:**
  - una notifica doppia se Expo cade a metà di un invio;
  - senza `details`, un blocco avvelenato costa fino a 100 invii singoli per giro;
  - un blocco di soli codici di un progetto estraneo con la push security attiva non viene mai ripulito; costa 1 richiesta per giro e non blocca nessuno;
  - si assume che Expo risponda 400 con `details`, e non 401, a un blocco con più progetti (R35). Se così non fosse, il registro lo mostrerebbe con `non_inviati` ripetuti, e la correzione è nota: id del progetto in configurazione;
  - in un caso improbabile, cioè push security attiva, un nostro guasto e un attaccante attivo, il primo giro può togliere i codici push di un blocco.
- **IPv6.** Si raggruppa solo per /64.
- **Proposta per i rifiuti diversi da 401/403.** Un 4xx sistematico con risposta Expo (per esempio un payload sbagliato) toglierebbe i codici push del giro. Si propone di applicare anche lì la regola della prova (decisione con i minori).

### Controlli da fare nel rilascio su api-prova
- Collation e indici delle colonne email dopo le migrazioni (6 controlli).
- IP reale del client: 21 richieste dalla stessa rete danno 429, una da un'altra rete passa. Senza questo il rilascio è bloccato.
- I controlli già previsti dal Task 9.

### Minori (decisione di Enzo del 10/12/2026, corretti lo stesso giorno)
Enzo ha approvato la proposta: correggere quasi tutti i minori (M1–M17 di §6, S1–S17 nella sintesi) più tre punti emersi nelle revisioni delle correzioni (S18–S20). Le correzioni sono raccolte in quattro task. Ognuno ha avuto la sua revisione e un giro di correzione, poi una seconda revisione senza difetti importanti. Testa finale `cb1fe30`, 434 test verdi.

| Minore | Stato | Task e commit |
|---|---|---|
| M1 Token che non scadono | **Chiuso**: scadenza dopo 180 giorni senza uso, pulizia giornaliera (`tokens:prune`). «Esci da tutti i dispositivi» rimandato | MS2: 06f2f09, 6b7d651 |
| M2 Accesso dei revisori degli store | **Chiuso**: percorso normale con email vera, solo il codice fisso; tempi di risposta uguali. Dal 16/12 il contatore dei tentativi è atomico (`Cache::add` + `Cache::increment`): prima, con tentativi in parallelo all'inizio della finestra, il tetto di 5 poteva essere superato (controllo 20 in produzione) | MS2; 4126f3a |
| M3 Codici non legati allo scopo | **Chiuso** con D3 | — |
| M4 Log di sicurezza e rotazione | **Chiuso**: canale giornaliero (14 giorni), avvisi senza dati in chiaro, al massimo una riga al minuto per rete e 300 l'ora | MS4: 7f1db31..3c12528, 79c4a76 |
| M5 `Cache-Control: no-store` | **Chiuso** | MS3: 87afaf6 |
| M6 HSTS e HTTP in chiaro | **Chiuso**: `includeSubDomains`; `v1/*` in http → 403, la pagina → 301 | MS3: 87afaf6, ac86930 |
| M7 Pagina di cancellazione senza CSP | **Chiuso**: CSP, `frame-ancestors`, cookie `__Host-` | MS3: 87afaf6, ac86930 |
| M8 Guardie sulla configurazione di produzione | **Chiuso**: l'avvio si blocca con un `.env` di produzione pericoloso; un valore vuoto vale «non impostato» | MS3: 87afaf6, ac86930 |
| M9 Testo libero della quotazione | **Chiuso**: niente caratteri di controllo né a capo nei campi brevi | MS4 |
| M10 Cache negativa verso WordPress | **Chiuso** | MS1: 8a4478b; MS4 |
| M11 Modulo del codice usato per mandare email | **Chiuso**: tetto orario complessivo (`STO_CODE_MAIL_HOURLY_CAP`, 100), revisori compresi | MS2 |
| M12 Backup del rilascio WordPress | **Chiuso**: backup in `~/sto-backups/<ambiente>/`, fuori da `public_html` (su SiteGround la `.htaccess` non protegge i file statici, verificato il 10/12) | MS4: cb1fe30 |
| M13 Stesso utente per servizio e WordPress | **Accettato** come rischio noto | — |
| M14 Prove del §9 | **Chiuso**: le prove scorrono tutte le rotte reali | MS4 |
| M15 Rotte inutili | **Chiuso**: `/up`, `/sanctum/csrf-cookie` e `storage` danno 404 | MS3: 87afaf6 |
| M16 Un solo fattore | **Accettato**: le passkey sono previste nel Task 26 | — |
| M17 Reindirizzamenti nelle chiamate in uscita | **Chiuso** | MS1: 8a4478b |
| S18 Un rifiuto sistematico di Expo diverso da 401/403 | **Chiuso**: anche lì vale la regola della prova | MS1: 8a4478b |
| S19 IPv6 raggruppato solo per /64 | **Chiuso**: secondo limite per /48 e avviso nel log | MS2 |
| S20 Pagina «Troppi tentativi» | **Chiuso**: testo approvato da Enzo il 10/12 | MS2 |

**Rischi residui aggiunti dai minori:**
- Un REJECT sistematico di Expo costa il blocco più fino a 100 invii singoli a ogni giro, senza ripulire i codici. Prima l'azzeramento avveniva una volta sola.
- Chi cancella l'account dall'app dopo 180 giorni senza uso riceve 401. L'app cancella i dati locali, ma sul servizio resta la sola email, senza token. Per cancellarla si usa la pagina web.
- Durante un attacco il registro di sicurezza ha meno dettaglio. Chi ruota gli indirizzi dentro una /64 può esaurire il tetto orario e zittire il registro per quell'ora (minore rinviato alla revisione finale del ramo).
- Oltre 100 richieste di codice in un'ora, anche gli utenti veri possono restare senza email fino all'ora successiva. Il tetto si regola con la quota di posta di SiteGround.
- I backup dei rilasci WordPress precedenti restano in `wp-content/uploads/sto-backups/`, e i loro file statici si scaricano. Non contengono segreti (controllo del 10/12). Lo spostamento lo decide Enzo.

Gli altri minori nati nelle revisioni delle correzioni sono nel registro di lavoro, per la revisione finale del ramo.

---

# Task 19: security review of the service (OWASP ASVS 5.0.0, Level 2)

- **Repository:** `sterlinaoro-api`, branch `piano-3`, head `85b74e7`. Laravel 13.44.1, Sanctum 4.5.0, PHP 8.4.
- **Reviewer:** independent reviewer. I did not write this code. Review date: 2026-12-09.
- **Scope:** ASVS 5.0.0 Level 2, limited to the chapters the plan names:
  - V6 authentication;
  - V7 session management;
  - V8 authorization;
  - V1 and V2 validation and encoding;
  - V11 cryptography for stored data;
  - V16 errors and logging;
  - V14 data protection;
  - V12 communications;
  - V13 configuration.
  - Where CORS, HSTS, cookies and extraneous routes are involved, the relevant rows of V3, V4 and V15 are also included.
  - Extra checks: the §9 tests; Tasks 6, 7 and 8; the Piano 1 deferrals that were dropped; `composer audit`; `deploy/`; `wordpress/`.
- **Method:**
  - I read the code, configuration, migrations, tests, `docs/rilascio.md`, `deploy/` and `wordpress/`, together with the diff `main..piano-3`.
  - I ran the full suite: **185/185 passed, 918 assertions**.
  - I reproduced two defects with throwaway tests kept outside the repository (scratchpad `ReproTest.php`, quoted in §6). Both passed, which confirms the defects.
  - I did not open `.env` or any secret, and I contacted no server. The repository is unchanged (`git status` clean).
  - Items that need the real server or env are listed in §5 as checks for the controller.
- **Severity scale:**
  - **Critical:** exploitable now.
  - **Important:** a real weakness to fix before production.
  - **Minor:** hardening or polish.
  - Defect ids refer to §6 (D = Important, M = Minor).

**Totals:**
- Critical 0, Important 3, Minor 17.
- `composer audit`: 0 advisories, so 0 high and 0 critical.

---

## 1. ASVS chapters

### V6 Authentication

Authentication is passwordless: a 6-digit code by email (`/v1/auth/code` and `/v1/auth/verify`). There are two more paths: the code on the deletion web page and the review login (Task 8).

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 6.1.1 | Rate limiting / anti-automation documented | **Defect** | Spec §9 (progetto-esecutivo.md:361) and `AppServiceProvider.php:32-45` cover code requests, installations and quotes; nothing covers verification (`routes/api.php:16`), and there is no adaptive response. See D3 | Important (D3) |
| 6.1.3 | All authentication pathways documented | **Defect** | The deletion-page code is accepted by the app login (M3); the review login's weaker controls are documented only in rilascio.md:73 (M2) | Minor |
| 6.3.1 | Brute force / credential stuffing controls | **Defect** | `/auth/verify` has no throttle (`routes/api.php:16`); there is no cumulative failure cap; per-IP limits are keyed on the full IPv6 address (`AppServiceProvider.php:34,38,42`). See D3 | Important (D3) |
| 6.3.2 | No default accounts | Pass | The review account exists only when `STO_REVIEW_EMAIL`/`STO_REVIEW_CODE_HASH` are set (`LoginCodeService.php:38-44`); it has no built-in credential | - |
| 6.3.3 | L2: MFA or a combination of factors | **Defect** | Email code only: a single factor, a design choice in spec §6.1. The risk is low because the server holds no portfolio data, but the deviation is not recorded. See M16 | Minor |
| 6.3.4 | Multiple pathways have consistent strength | **Defect** | The review path uses a static code with a global limiter (`LoginCodeService.php:51-75`) and is weaker than the normal path. See M2 | Minor |
| 6.4.1 | Activation codes random, short-lived | Pass | `random_int` (`LoginCodeService.php:86`), 10 minutes (`AuthCodeTest.php:98-106`) | - |
| 6.5.1 | OOB codes single-use | Pass | Atomic claim and delete (`LoginCodeService.php:132-139,151-160`). The review code is static by design (M2) | - |
| 6.5.2 | Stored lookup secrets hashed with a slow hash | Pass | Review code stored as bcrypt (`LoginCodeService.php:56,68`); login codes as HMAC-SHA256 with APP_KEY (`:162-165`) | - |
| 6.5.3 | CSPRNG for codes | Pass | `random_int` (`LoginCodeService.php:86`) | - |
| 6.5.4 | At least 20 bits | Pass | 6 random digits (ASVS: "6 random digits is sufficient") | - |
| 6.5.5 | OOB code lifetime of 10 minutes | Pass | `AuthCodeTest.php:98-106` | - |
| 6.6.1 | PSTN | N/A | No SMS or phone | - |
| 6.6.2 | OOB code bound to its originating request | **Defect** | Codes are bound only to the email; a code requested on `/cancella-account` logs in on `/v1/auth/verify` and the reverse. There is no request or challenge binding. See M3 | Minor |
| 6.6.3 | OOB code brute force rate-limited | **Defect** | See 6.3.1 / D3 | Important (D3) |

Not assessed: 6.3.6 (email not used as a factor) and 6.3.8 (no user deduction from failed authentication) are Level 3. For the record: `/auth/code` always answers 202 for any email. The deletion page answers identically (`AccountDeletionPageTest.php:78`) and dispatches the code email through the queue (`AccountDeletionPageController.php:33`), so I found no enumeration on the normal path. The review email is the exception (M2).

### V7 Session management

The app uses Sanctum personal access tokens (Bearer) and an installation credential `Installation <id>:<secret>`. The deletion page uses a database web session with CSRF protection.

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 7.1.1 | Inactivity and absolute lifetime documented and justified | **Defect** | `config/sanctum.php:53` `expiration => null`. The spec gives no lifetime, justification or inactivity rule. See M1 | Minor |
| 7.1.2 | Concurrent-session policy documented | **Defect** | One new token per login, unlimited and undocumented (`AuthController.php:24-57`). See M1 | Minor |
| 7.2.1 | Token verification on the trusted backend | Pass | Sanctum guard; `AuthInstallation.php:37-41`, `Installation.php:48-57` (`hash_equals`) | - |
| 7.2.2 | Dynamic tokens, not static API keys | Pass | Per-login token; per-installation random secret | - |
| 7.2.3 | Reference tokens from a CSPRNG, at least 128 bits | Pass | Sanctum `Str::random(40)` (about 238 bits); installation secret `random_bytes(32)` (`InstallationController.php:25`); id `random_bytes(16)` (`Installation.php:29`) | - |
| 7.2.4 | New token at authentication | Pass | `createToken` after each verify (`AuthController.php:24-57`) | - |
| 7.3.1 | Inactivity timeout | **Defect** | None: tokens and installation credentials never expire. Installations are pruned after inactivity (`routes/console.php:12`); tokens are not. See M1 | Minor |
| 7.3.2 | Absolute maximum lifetime | **Defect** | None (`config/sanctum.php:53`). See M1 | Minor |
| 7.4.1 | Logout invalidates the token | Pass | `AccountController.php:22-27`, `AccountTest.php:80-85` | - |
| 7.4.2 | Account deletion terminates all sessions | Pass | `DeleteAccount.php:14-20` deletes all tokens and codes | - |
| 7.4.3 | Terminate other sessions after an authentication-factor change | N/A | The email cannot be changed; there is no factor to change | - |
| 7.4.4 | Visible logout | Pass (service) | `POST /v1/auth/logout`; the app UI is covered by the MASVS review | - |
| 7.4.5 | Administrators can terminate a user's sessions | **Defect** | No tooling, only manual SQL on `personal_access_tokens`. See M1 | Minor |
| 7.5.1 | Re-authentication before changing sensitive attributes | N/A | No endpoint changes the email or any other attribute | - |
| 7.5.2 | User can view and terminate other sessions | **Defect** | No "sign out everywhere" and no session list; a token on a lost or reinstalled device stays valid forever. See M1 | Minor |
| 7.6.x | Federated re-authentication | N/A | No IdP | - |

### V8 Authorization

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 8.1.1 | Function- and data-level rules documented | Pass | Spec §5.2 and §9 (progetto-esecutivo.md:364-369): the two credentials are separated | - |
| 8.1.2 | Field-level rules documented | Pass | Spec §5.2 lists the columns. `SeparationTest.php:36-52` enforces closed column lists | - |
| 8.2.1 | Function-level access | Pass | `routes/api.php:22-27` (`auth.installation`) and `:29-42` (`auth:sanctum`). Each credential is rejected by the other's routes (`SeparationTest.php:54-86`) | - |
| 8.2.2 | Data-specific access (IDOR/BOLA) | Pass | No object id in any route. The installation comes from the credential (`AuthInstallation.php:41`); thresholds and push token are keyed on it (`InstallationController.php:46-59,96-118`). Account data comes from `$request->user()`, and the quote's `user_id` from the token | - |
| 8.2.3 | Field-level access (BOPLA) | Pass | Responses use explicit arrays. `Installation.php:23` hides `secret_hash` and `push_token` | - |
| 8.3.1 | Enforcement on the trusted service layer | Pass | Middleware plus controller validation; nothing is trusted from the client | - |
| 8.4.1 | Multi-tenant | N/A | Single tenant | - |

### V1 Encoding and sanitization; V2 Validation and business logic

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 1.2.1 | Context output encoding | Pass | JSON via the framework. Blade `{{ }}` on the deletion page. The internal email is `text/plain` with `{!! !!}` (`quote-notification.blade.php:4-10`), so no HTML context; forged lines are covered in M9 | - |
| 1.2.4 | Parameterized queries | Pass | Eloquent and the query builder only; no raw SQL with input | - |
| 1.3.3 | Sanitization before dangerous contexts | Pass | No shell, eval or template-from-input | - |
| 1.3.6 | SSRF | Pass | Outbound hosts come only from config (WP, Zoho, Expo); no URL from input | - |
| 1.3.11 | SMTP/IMAP injection | Pass | The subject includes `nome`/`cognome` (`QuoteNotificationMail.php:19-22`); Symfony Mime encodes headers, so CR/LF cannot add headers. Forged body lines are covered in M9 | - |
| 1.5.2 | Safe deserialization | Pass | `config/cache.php:134` `serializable_classes => false`; `config/session.php:231` `serialization => json`; queue payload encrypted and MACed (`SendAccountDeletionCode.php:18`) | - |
| 2.1.1 | Validation rules documented | Pass | Spec §6.3 and §6.5; plan Tasks 5 and 6 | - |
| 2.2.1 | Positive validation | **Defect** | Free-text quote fields (`nome`, `cognome`, `citta`, `descrizione`, `testo_libero`) accept CR/LF and control characters, and `voci.*.fino_g` has no upper bound (`QuoteRequestController.php:24-39`). Piano 1 deferral, dropped. See M9 | Minor |
| 2.2.2 | Server-side enforcement | Pass | All rules are server-side | - |
| 2.2.3 | Related fields consistent | Pass | Thresholds require min < max (`InstallationController.php:82-88`); quotes need items or free text (`QuoteRequestController.php:43-46`) | - |
| 2.3.2 | Business limits | Pass | Quotes 5/h per user (`AppServiceProvider.php:45`); two thresholds per installation, 10-1000 €/g, multiples of 0.50 (`InstallationController.php:70-77`) | - |
| 2.3.3 | Transactions | Pass | Thresholds `DB::transaction(...,3)` (`:96-118`); push token transaction plus retry (`:46-59`); quote claim (`QuoteRequestController.php:93-116`) | - |
| 2.3.4 | Locking against double submission | Pass | Idempotency-Key claim with a unique index `(user_id, idempotency_key_hash)` (migration `2026_12_10_000000`:14-15); 409 `in_corso`. See §2.2 | - |
| 2.4.1 | Anti-automation on all exposed functions | **Defect** | `/v1/auth/verify` is unthrottled (D3). `/sanctum/csrf-cookie` and `/up` are unthrottled (M15). Authenticated reads are unthrottled and amplify to WP (M10). The code endpoint can be abused to send email (M11) | Important (D3) |

Mass assignment (15.3.3) passes. `Installation`, `Threshold`, `QuoteRequest` and `Price` use `$guarded = []`, but every write passes an explicit array of validated keys. `User` uses `#[Fillable(['email','terms_accepted_at','last_seen_at'])]`. The rejection of portfolio fields (`RejectPortfolioFields.php:20-34`) walks `$request->all()` recursively, so it covers query, form and JSON. The only exception is the quote route (`:26`). Its tests are narrower than the code (M14).

### V11 Cryptography (stored data)

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 11.1.1 | Key management policy | **Defect** | APP_KEY signs the login-code HMAC, encrypts queue payloads and cookies, and drives the Encrypter. There is no rotation or compromise procedure (`config/app.php:102` `previous_keys` unused). See M8 | Minor |
| 11.1.2 | Crypto inventory | **Defect** | Not documented (APP_KEY uses, SHA-256 of secrets and tokens, bcrypt review hash). See M8 | Minor |
| 11.2.1 | Validated implementations | Pass | PHP `hash`/`hash_hmac`/`random_bytes`, Laravel Encrypter (OpenSSL) | - |
| 11.2.3 | At least 128-bit security | Pass | AES-256, HMAC-SHA256, 256-bit installation secret, Sanctum about 238 bits | - |
| 11.3.1 / 11.3.2 | Approved modes, no ECB | Pass | `config/app.php:98` AES-256-CBC plus HMAC-SHA256 (encrypt-then-MAC). AES-256-GCM is an option for hardening | - |
| 11.3.3 | Authenticated encryption | Pass | Laravel Encrypter verifies the MAC before decrypting | - |
| 11.4.1 | Approved hashes | Pass | SHA-256, HMAC-SHA256 and bcrypt. MD5 appears only in framework rate-limiter keys (not a crypto use), but it makes those rows reversible personal data. See D2 | - |
| 11.4.2 | Slow hash for passwords | Pass | Review code bcrypt. Secrets and tokens are high-entropy, so SHA-256 is fine | - |
| 11.5.1 | CSPRNG, at least 128 bits, for unguessable values | Pass | See 7.2.3. Codes follow 6.5.4 | - |

Stored secrets in clear: the Zoho access token sits in the `cache` table for 55 minutes (`ZohoLeadClient.php:83`). This is documented (rilascio.md:57). It is accepted because the table lives in the same database as the refresh-token holder `.env`.

### V16 Security logging and error handling

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 16.1.1 | Log inventory (what, where, retention, access) | **Defect** | None. `LOG_STACK=single` (rilascio.md:53, `config/logging.php:55-66`) means `laravel.log` grows forever with no retention. See M4 | Minor |
| 16.2.1 | Entries carry when, where, who, what | **Defect** | Timestamp and level only, with no request id or actor reference. See M4 | Minor |
| 16.2.2 | Synchronized time, UTC | Pass | `config/app.php:68` UTC default | - |
| 16.2.5 | No sensitive data in logs | **Defect** (partial) | Good: `MaskEmails` tap (`config/logging.php:58`, `MaskEmails.php:33-55`), `#[\SensitiveParameter]` on codes (`LoginCodeService.php:51,111`), and Zoho logs only class and status. Gaps: `ThresholdChecker.php:29` logs `$e->getMessage()`, which for a `QueryException` includes bindings such as push tokens; `AuthInstallation` passes the secret to `findByCredential` without `#[\SensitiveParameter]`; `failed_jobs.exception` is not masked. See M4 | Minor |
| 16.3.1 | Authentication events logged (success and failure) | **Defect** | No log for failed or successful verify, code requests or review-login failures. The only log is the bad review hash (`LoginCodeService.php:57`). See M4 | Minor |
| 16.3.2 | Failed authorization logged | **Defect** | 401s on both credentials are not logged. See M4 | Minor |
| 16.3.3 | Bypass attempts logged (validation, anti-automation) | **Defect** | 429s and portfolio-field rejections (`RejectPortfolioFields.php`) are not logged. See M4 | Minor |
| 16.3.4 | Unexpected errors and control failures logged | Pass | Expo, Zoho, WP and mail failures are logged (`ThresholdChecker.php:79,115`, `LoginCodeService.php:103`) | - |
| 16.4.1 | Log injection prevented | Pass | Monolog line formatter; user text is not interpolated into messages | - |
| 16.4.2 | Logs protected from access and modification | Pass (server) | `storage/` is outside the docroot (`public/`). It is the same Unix user as WP (M13) | - |
| 16.4.3 | Logs sent to a separate system | **Defect** | Local file only. See M4 | Minor |
| 16.5.1 | Generic errors, no stack traces | Pass | JSON everywhere except `cancella-account*` (`bootstrap/app.php:31`); `config/app.php:42` default false. There is no guard against `APP_DEBUG=true` in production (M8) | - |
| 16.5.2 | Secure operation when external resources fail | **Defect** | One request-level Expo error stops every later chunk and is never cleared (`ThresholdChecker.php:77-85`, `ExpoPushClient.php:37-44`). See D1. WP outages cost 10 s per request with no negative cache (M10) | Important (D1) |
| 16.5.3 | Fail securely (no fail-open) | Pass | The review login fails closed on a bad hash (`LoginCodeService.php:56-59`). The Zoho config check rejects requests (`ZohoLeadClient.php:17-22`). Thresholds stay active on push failure | - |

### V14 Data protection

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 14.1.1 / 14.1.2 | Sensitive data identified and its protection defined | **Defect** | Spec §5.2 lists the tables but omits the `cache` rows of the rate limiter (hashed email and IP with second-precision expiry), the `sessions` rows (IP and user agent) and `failed_jobs`. See D2 | Important (D2) |
| 14.2.1 | No sensitive data in URLs | Pass | Credentials go in headers, codes and emails in bodies | - |
| 14.2.2 | Sensitive data in server caches purged | **Defect** | Expired `cache` and `sessions` rows are never deleted (reproduced). See D2 | Important (D2) |
| 14.2.3 | No sensitive data to untrusted parties | Pass | Zoho and Expo are documented processors; Expo receives only token and alert text | - |
| 14.2.4 | Retention and privacy controls as documented | **Defect** | Account deletion (`DeleteAccount.php:14-20`) leaves the per-email limiter row, so the separation from R24 can be partly rebuilt. See D2 | Important (D2) |
| 14.3.1 | Clear client data on logout | N/A (service) | Mobile storage is in the MASVS review | - |
| 14.3.2 | Anti-caching headers | **Defect** | No `Cache-Control: no-store` on API responses (`SecurityHeaders.php:15-21`); the framework default is `no-cache, private`. See M5 | Minor |

### V12 Secure communication; V4.1 API transport rules

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 12.1.1 / 12.1.2 | TLS 1.2+ and strong suites only | Server check | Not visible in code (S2) | - |
| 12.2.1 | TLS for all client traffic, no insecure fallback | **Defect** (partial) | No app-level refusal of plain HTTP; HSTS only when `isSecure()` (`SecurityHeaders.php:19-20`); `public/.htaccess` has no HTTPS rule. See M6 and S1 | Minor |
| 12.2.2 | Publicly trusted certificates | Server check | S2 | - |
| 12.3.1 | Encrypted outbound connections | **Defect** (partial) | Zoho and Expo URLs are https by default. `STO_WP_BASE_URL` has no scheme check, so the catalog key could travel in clear if it is misconfigured (M8). SMTP `MAIL_SCHEME=smtps` per rilascio.md:61 (S9). DB on localhost | Minor |
| 12.3.2 | Certificate validation by clients | Pass | No `withoutVerifying` or `verify => false` in `app/`; Guzzle verifies by default | - |
| 12.3.3 / 12.3.4 | Internal TLS | N/A | Single host | - |
| 4.1.1 | Content-Type with charset | Pass | `application/json` from the framework | - |
| 4.1.2 | API endpoints do not silently redirect HTTP to HTTPS | Server check | Depends on SiteGround "force HTTPS". `/v1/*` should refuse rather than 301 (S1, M6) | - |
| 4.1.3 | Client cannot spoof proxy headers | Pass (code) | No trusted proxies, so `X-Forwarded-For` is ignored and `request()->ip()` = `REMOTE_ADDR`. Correctness behind the SiteGround nginx front depends on `mod_remoteip` (S4) | - |

### V13 Configuration (with V15 rows on architecture)

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 13.1.1 | Communication needs documented | Pass | Spec §5.1; rilascio.md table of variables | - |
| 13.2.1 | Backend authentication without static credentials | **Defect** | The WP catalog uses a static shared key (`X-STO-App-Key`, mu-plugin :96-103); the Expo token and DB password are static. Zoho uses short-lived OAuth (pass). Accepted on shared hosting. See M13 | Minor |
| 13.2.2 | Least privilege between components | Pass (code) | Zoho refresh token with scope `ZohoCRM.modules.leads.CREATE` only (piano-1-servizio.md:109; P1 progress.md:207). DB user privileges need a server check (S10) | - |
| 13.2.3 | No default credentials | Pass | All credentials come from env; Zoho and WP config is checked before use | - |
| 13.2.4 / 13.2.5 | Allowlist of outbound destinations | Pass (app layer) | Fixed hosts from config; no user-supplied URL | - |
| 13.3.1 | Secrets management solution | **Defect** | `.env` (600) with a copy in 1Password, no vault. `bootstrap/cache/config.php` holds every secret after `config:cache`, and nothing sets its permissions. See M8 and M13 | Minor |
| 13.3.2 | Least-privilege access to secrets | **Defect** | API and WordPress run as the same Unix user, so a WP compromise reads the API `.env`. See M13 | Minor |
| 13.4.1 | No VCS metadata exposed | Pass (code) | Docroot is `public/`; `.git` is outside it (S5) | - |
| 13.4.2 | Debug off in production | Pass (doc) | rilascio.md:48 and :124. There is no boot guard (M8) | - |
| 13.4.3 | No directory listing | Server check | `public/.htaccess` sets `-Indexes` only inside `<IfModule mod_negotiation.c>` (S6) | - |
| 13.4.4 | TRACE disabled | Server check | S7 | - |
| 13.4.5 | No unintended docs or monitoring endpoints | **Defect** | `/up` (framework health page), signed `GET/PUT storage/{path}` (`config/filesystems.php:36` `serve => true`) and `/sanctum/csrf-cookie` are registered but unused. See M15 | Minor |
| 15.2.2 | Defenses for resource-demanding functions | **Defect** | WP calls take up to 10 s with no negative cache or throttle on authenticated reads (M10). Code emails can be abused (M11) | Minor |
| 15.2.3 | No unneeded functionality in production | **Defect** | See 13.4.5 / M15 | Minor |
| 15.3.2 | No unintended redirects on outbound calls | **Defect** | Guzzle follows redirects by default, including https to http, and forwards custom headers across origins. `X-STO-App-Key` would follow a WP redirect (`WordPressCatalogClient.php:57-58`). See M17 | Minor |
| 15.3.3 | Mass-assignment protection | Pass | See V1/V2 note | - |
| 15.3.4 | Real client IP from trusted fields | Pass (code) | See 4.1.3; S4 | - |

### V3 Web frontend rows (deletion page and CORS)

| ASVS | Requirement (short) | Verdict | Evidence | Sev. |
|---|---|---|---|---|
| 3.3.1 | Secure cookie with a `__Secure-`/`__Host-` prefix | **Defect** | `config/session.php:130` has no prefix; `:172` `secure` comes from env (null by default) and rilascio.md:59 requires `true`. See M7 | Minor |
| 3.3.2 | SameSite | Pass | `lax` (`config/session.php:202`) | - |
| 3.3.4 | HttpOnly session cookie | Pass | `config/session.php:185` | - |
| 3.4.1 | HSTS of at least 1 year; includeSubDomains at L2 | **Defect** | `max-age=31536000` without `includeSubDomains` (`SecurityHeaders.php:20`). See M6 | Minor |
| 3.4.2 | CORS origin fixed or allowlisted | Pass | No `config/cors.php`, so the default paths `api/*` and `sanctum/csrf-cookie` apply. `apiPrefix: ''` (`bootstrap/app.php:15`) means `/v1/*` gets no CORS headers at all | - |
| 3.4.3 | CSP with `object-src 'none'` and `base-uri 'none'` | **Defect** | No CSP on the deletion page. See M7 | Minor |
| 3.4.4 / 3.4.5 | nosniff, Referrer-Policy | Pass | `SecurityHeaders.php:15,17` | - |
| 3.4.6 | `frame-ancestors` | **Defect** | Only `X-Frame-Options: DENY` (`:16`), which ASVS 5 deems insufficient. See M7 | Minor |
| 3.5.1 | CSRF protection | Pass | `web` group with CSRF; `AccountDeletionPageTest.php:144` | - |

---

## 2. Extra checks

### 2.1 Tests required by spec §9

| §9 requirement | Verdict | Evidence | Sev. |
|---|---|---|---|
| HTTPS only, HSTS on the subdomain | Pass (code) | `HealthTest.php:30-45`. includeSubDomains and plain HTTP are covered in M6 and S1 | - |
| Tokens and codes stored as hashes | Pass | `AuthCodeTest.php:127-136`; installation secret SHA-256 (`InstallationController.php:29`); Sanctum SHA-256 | - |
| Codes: 10 minutes, at most 5 attempts | Pass | `AuthCodeTest.php:77-90,98-106` | - |
| Rate limits on access, thresholds, requests | **Defect** | Per email: `AuthCodeTest.php:116-125`. Installations: `InstallationTest.php:62-87`. Quotes: `QuoteRequestTest.php:193-202`. The per-IP code limit is not tested (M14) and verify has no limit (D3) | Important (D3) |
| Automatic test: no portfolio field outside the quote | **Defect** (test gap) | `RejectPortfolioFieldsTest.php:10-18` uses synthetic routes and JSON only. Real routes, query strings and form bodies are untested, although the middleware handles them. See M14 | Minor |
| Each credential rejected by the other's endpoints | **Defect** (test gap) | Bearer on installation routes: all routes tested (`SeparationTest.php:54-62`). Installation credential on account routes: only `/v1/account` (`:80-86`). See M14 | Minor |
| `installations`/`thresholds` have no reference to `users` | Pass | `SeparationTest.php:17-52` (prefix, FKs, closed column lists) | - |
| Installation-call logs contain no account id or email | **Defect** (weak test) | `SeparationTest.php:88-115` checks for `@` and `user_id`, but no account exists in the request context, so the test cannot fail for the reason it guards. See M14 | Minor |
| Prices, history and catalog only with a token | Pass | `PriceApiTest.php:32`, `CatalogTest.php:124` | - |
| WP catalog requires the shared key | Pass | mu-plugin `sto-app-catalogo.php:96-103` (`hash_equals`; 401 with `no-store`) | - |
| `.env` outside the public folder, copy in 1Password | Pass (doc) | rilascio.md:18 | - |
| Dependencies checked | Pass | `composer audit`: 0 (§3) | - |

### 2.2 Code of Tasks 6, 7 and 8

| Item | Verdict | Evidence / notes | Sev. |
|---|---|---|---|
| **Task 6.** Idempotency-Key, 409 `in_corso`, 200 `ripetuta` | Pass | UUID v4 regex; an empty header maps to `vuota` and gets 422 (`QuoteRequestController.php:20-22`). Hash `sha256(strtolower(key))` (`:54`), unique per user, so no cross-user replay or oracle. Claim with a 10-minute stale takeover (`:93-116`); the row is deleted on 502 so a retry is possible (`:68-79`). Tests `QuoteRequestTest.php:217-367`. The app key comes from `expo-crypto` `randomUUID()` (app `quotazione.tsx:351`). Note: the key is not bound to the body, so a reused key with a different body returns `ripetuta`. This is acceptable because the client makes one key per form | - |
| **Task 7.** Unique push token, transaction and retry | Pass | `DB::transaction(...,3)` with one retry on `UniqueConstraintViolationException` (`InstallationController.php:46-59`); migration `2026_12_10_000100` deduplicates and then adds the unique index (`:35`); `PushTokenMigrationTest`. Notes: (a) whoever knows a device's Expo token can move it to their own installation. The API never returns tokens, so this needs prior knowledge. (b) Under MySQL's case-insensitive collation the unique index treats tokens differing only in case as equal; collisions are negligible in practice. Regex uses `$` (`:37-39`); TrimStrings removes a trailing newline | - |
| **Task 8.** Review login | Pass on the fail-closed path, with hardening (M2) | An empty hash keeps the normal path (`LoginCodeService.php:38-44`). A non-bcrypt hash logs and refuses (`:56-59`). The attempt is counted before the check (`:62-65`). `Hash::check` (`:68`); decrement on success (`:69`). No email or `login_codes` row for the review email (`:83-85`). `ReviewAccessTest` (9 tests). Weaknesses (static code, global lockout, timing oracle, unthrottled warning log, persistent tokens) are in M2 | Minor (M2) |
| Threshold deadlock (P1 parked, Task 5) | Pass | `DB::transaction(fn, 3)`; `ThresholdDeadlockTest` | - |
| Mailer only `smtp` in production (P1 parked, Task 5) | Pass | `AppServiceProvider.php:53-60`; `MailerGuardTest` | - |

### 2.3 Piano 1 deferrals that were dropped

The Piano 3 plan drops three items explicitly (piano-3-pubblicazione.md:138). Three more were kept deferred by ruling R25 (P1 progress.md:164) and do not appear in the Piano 3 destination table (piano-3-pubblicazione.md:115-138), so they were dropped silently.

| Deferral | How dropped | Verdict | Notes | Sev. |
|---|---|---|---|---|
| `queue:work` in the foreground inside `schedule:run` | Explicit | Agree to drop | `--stop-when-empty --max-time=50 --tries=3`, `withoutOverlapping(10)` (`routes/console.php:16-17`). Availability only, bounded | - |
| Second code after a retry of the deletion-code job | Explicit | Agree to drop | `tries=3`, `backoff=30` (`SendAccountDeletionCode.php:22-24`). A retry after a successful send replaces the first code: a usability issue, not a security one | - |
| Exception text in `failed_jobs` in clear for 24 h | Explicit | Agree to drop, with a note | The job runs only for existing users, so the email is already in `users`. A mailer exception may still put the address in `failed_jobs.exception`, which `MaskEmails` does not cover, for 24 h (`routes/console.php:18`). Inventory it (M4) | - |
| P1-M11: fallback for an Expo request-level 400 | **Silent** | **Disagree** | Now exploitable by any anonymous user: one foreign-project token blocks every alert. Reproduced. See **D1** | Important |
| Negative cache for WP outages (P1 Task 7 and 9) | **Silent** | Disagree | See M10 | Minor |
| CR/LF cleaning of quote fields (P1 Task 10) | **Silent** | Disagree | See M9 | Minor |
| P1 parked: limiter rows with MD5 of the IP; "write it in the privacy notice" | Routed to Task 2 (notice) | **Insufficient** | The parked note assumed short-lived rows. They are never purged, include the email key and survive account deletion. Reproduced. See **D2** | Important |
| P1 Task 4: `/auth/verify` has no rate limit of its own | Not listed in Piano 3 | Disagree | See **D3** | Important |

### 2.4 Other points of attention

| Point | Verdict | Evidence | Sev. |
|---|---|---|---|
| Enumeration on code request and deletion page | Pass | Always 202; identical page (`AccountDeletionPageTest.php:78`); queue dispatch removes the timing gap that `defer()` could not close on apache2handler (P1 progress.md:178). The review email is the exception (M2) | - |
| CRM integration: injection into Zoho fields | Pass with M9 | JSON body via the HTTP client (`ZohoLeadClient.php:54-60`), so the JSON structure cannot be injected. `Email` comes from the verified account (`QuoteLeadBuilder.php:33-51`). Free text can forge Description lines (M9). Field lengths are a functional note, not a security one. `nome`/`citta` allow 60 characters (`QuoteRequestController.php:32,35`) and map to `First_Name`/`City` (`QuoteLeadBuilder.php:42,45`). Zoho's standard maxima for these fields are lower (to confirm in the org's layout), so a long value would make Zoho reject the lead. Description is at most about 4,600 characters | - |
| CRM integration: secrets in config | Pass | Only env (`.env.example:74-81`); refresh token never logged; access token cached (documented) | - |
| Logs without personal data, codes or tokens | Pass with M4 | See 16.2.5 | - |
| No stack traces in errors | Pass with M8 | See 16.5.1 | - |
| CORS and HSTS | Pass / M6 | See 3.4.1 and 3.4.2 | - |
| `deploy/deploy.sh` | Pass | Production needs `--conferma-produzione` (`:35-38`); branch name sanitized (`:43-45`); host-key checking not disabled; no secret in the script | - |
| `wordpress/` mu-plugin and auth | Pass | `permission_callback __return_true` with an in-callback `hash_equals` check on `X-STO-App-Key` (`sto-app-catalogo.php:94-103`); 401 with `no-store`; `private, max-age=300` on success (`:106`); identical to the D4 release. Static key: see M13 | - |
| `wordpress/deploy/sto-n52-deploy.sh` | **Defect** | Backups of replaced `.php` files and the manifest go to `wp-content/uploads/sto-backups/` (`:70-77`), which is web-reachable. See M12 | Minor |

---

## 3. `composer audit`

```
php composer.phar audit --locked             -> No security vulnerability advisories found.
php composer.phar audit --locked --no-dev    -> No security vulnerability advisories found.
```

- **High: 0. Critical: 0.** No abandoned-package warnings affect runtime packages.
- Key versions: laravel/framework 13.44.1, laravel/sanctum 4.5.0, guzzlehttp/guzzle 8.6.0, symfony/mailer 8.2, monolog 3.13.

---

## 4. Passes worth recording

- **No IDOR:** no object id appears in any route.
- **Mass assignment:** every write uses explicit arrays.
- **SQL:** the query builder is used throughout.
- **CORS:** `/v1/*` gets no CORS headers.
- **CSRF:** the deletion page is protected.
- **Constant-time comparisons:** used for codes, installation secrets and the WP key.
- **Hashing:** HMAC-SHA256 with APP_KEY for codes; bcrypt for the review code.
- **CSPRNG:** used for every secret.
- **Logout and deletion:** both revoke tokens.
- **Zoho:** least-privilege scope.
- **Production mailer guard:** in place.
- **Queue job:** encrypted.
- **Cache:** refuses object deserialization.
- **Session:** JSON serialization.

---

## 5. Server and env checks for the controller (not verifiable from code)

| # | Check | Expected |
|---|---|---|
| S1 | `curl -sI http://api.sterlinaoro.it/v1/health` and `curl -sI https://api.sterlinaoro.it/v1/health` | Plain HTTP must not return 200 with data. `/v1/*` should not 301 transparently (4.1.2). HTTPS response carries HSTS |
| S2 | TLS scan of `api.sterlinaoro.it` (for example `testssl.sh`) | TLS 1.2/1.3 only, AEAD suites, publicly trusted certificate |
| S3 | AAAA record for `api.sterlinaoro.it` | If present, IPv6 /64 rotation bypasses every per-IP limit (D3, M11) |
| S4 | Request with a forged `X-Forwarded-For` through nginx, then inspect `request()->ip()` (temporary log line on staging) | `REMOTE_ADDR` is the real client (mod_remoteip) and is not taken from the client header |
| S5 | `curl -sI https://api.sterlinaoro.it/.git/HEAD` and `/.env` | 404 (docroot is `public/`) |
| S6 | `curl -s https://api.sterlinaoro.it/build/` (or any subfolder of `public/`) | No directory listing |
| S7 | `curl -sI -X TRACE https://api.sterlinaoro.it/` | 405 or 501 |
| S8 | `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`, `SESSION_SECURE_COOKIE=true`, `STO_EXPO_ACCESS_TOKEN` set, `STO_WP_BASE_URL` starting with `https://` | As listed |
| S9 | `MAIL_SCHEME=smtps` (or STARTTLS enforced) | Encrypted SMTP |
| S10 | MySQL user privileges | Only the app database; no `FILE`, `SUPER` or `GRANT` |
| S11 | `stat bootstrap/cache/config.php storage/logs/laravel.log .env` | 600 (or at most 640) |
| S12 | SiteGround outbound email quota, and whether it is shared with sterlinaoro.it WordPress | Decides whether M11 becomes Important |
| S13 | Expo project: "Enhanced push security" enabled | Push requires the access token |
| S14 | PHP `zend.exception_ignore_args` | `On` (no argument values in traces in `failed_jobs`) |

---

## 6. Defects, most severe first

### Important

#### D1. One poisoned push token blocks every price alert, persistently

- **ASVS:** 16.5.2, 2.4.1. Piano 1 deferral P1-M11, dropped silently.
- **Where:** `app/Push/ExpoPushClient.php:37-44`, `app/Alerts/ThresholdChecker.php:69-85`.
- **Scenario:**
  1. An anonymous attacker creates an installation (`POST /v1/installations`, 10/h per IP).
  2. They register a syntactically valid Expo token from **another Expo project**, which anyone can obtain by building any Expo app.
  3. They set `max_eur_g=10`, so the alert is always "reached".
  4. On every price import (every 2 minutes) the attacker's message lands in a 100-message chunk. Expo rejects the whole request with HTTP 400 `PUSH_TOO_MANY_EXPERIENCE_IDS`.
  5. `ExpoPushClient` turns any non-5xx response without `data` into `PushUnavailableException`. `ThresholdChecker` then `return`s (`:84`): it skips that chunk and **all later chunks**, and leaves every threshold active, including the attacker's.
  6. The failure repeats on every run for as long as the attacker's installation exists. Installations are pruned only after inactivity, and the attacker keeps theirs alive with one call.
  7. With fewer than 100 active alerts, nobody receives any alert. With more, a few installations spread across chunks block the rest.
- **Impact:** the whole alert feature is down for all users. No data is exposed; I rate it Important rather than Critical for that reason, although it can be exploited today.
- **Fix:**
  1. In `ExpoPushClient`, tell request-level 4xx errors apart from 5xx/429. For `PUSH_TOO_MANY_EXPERIENCE_IDS`, read `details` (experience → tokens), resend only this project's tokens, and report the others as invalid.
  2. For any other 4xx, fall back to sending one message at a time (or bisect) to isolate the culprit.
  3. Retire the offending token: clear `push_token` and deactivate its thresholds.
  4. Never `return` out of the chunk loop. Keep `return` only for 5xx, 429 and network errors, where Expo itself is down.
- **Test:**

  ```php
  Http::fake(function (Request $req) {
      $to = array_column($req->data(), 'to');
      return in_array('ExponentPushToken[foreign]', $to, true)
          ? Http::response(['errors' => [['code' => 'PUSH_TOO_MANY_EXPERIENCE_IDS', 'message' => 'x',
                'details' => ['@other/app' => ['ExponentPushToken[foreign]']]]]], 400)
          : Http::response(['data' => array_map(fn () => ['status' => 'ok', 'id' => 't'], $to)]);
  });
  // victim: max 110; attacker: token "foreign", max 10
  app(ThresholdChecker::class)->run(111.0);
  // expected after the fix: victim threshold retired (alert sent), attacker token cleared
  ```

  On `85b74e7` the victim threshold stays active after 3 runs and only 3 requests are sent (reproduced). Add a second case: 150 installations with the foreign token at position 1, and assert that chunk 2 is still sent.

#### D2. Rate-limiter and session rows are never purged; they hold reversible email and IP fingerprints and survive account deletion

- **ASVS:** 14.2.2, 14.2.4, 14.1.1. P1 parked note, insufficient.
- **Where:**
  - `config/cache.php:18` (database store);
  - `routes/console.php:10-18` (no purge);
  - `app/Accounts/DeleteAccount.php:14-20`;
  - `config/session.php:117` (lottery 2/100).
- **Scenario:**
  1. Every `/auth/code` writes cache rows keyed `md5('auth-code'.'email:<email>')` and `md5('auth-code'.'ip:<ip>')`. Every `POST /installations` writes `md5('installations'.'ip:<ip>')`. Each row has a timer with second-precision expiry.
  2. Laravel's database store deletes an expired row only when the same key is read again, so the rows stay **indefinitely**. Reproduced: after 30 days and all prune commands, the rows are still there.
  3. MD5 of an IPv4 address falls to brute force over 2^32 in seconds; MD5 of an email falls to a dictionary.
  4. Anyone with database read access (operator, backup, breach) can therefore:
     - link email ↔ IP ↔ the time and IP of an installation's creation, partly undoing R24 (the timing correlation removed in Piano 1);
     - confirm, after the account is deleted, that a given email used the service.
  5. The `sessions` table keeps IP and user agent of deletion-page visitors until the 2% lottery fires on later web requests.
  6. None of this is in the spec §5.2 inventory or the privacy notice.
- **Fix:**
  1. Schedule a purge (hourly) of `cache` rows with `expiration < now()`, `cache_locks` likewise, and `sessions` with `last_activity` older than the session lifetime.
  2. Key the limiters with an HMAC instead of a plain value, for example `->by(hash_hmac('sha256', 'email:'.$email, config('app.key')))`, so the stored MD5 is no longer reversible without APP_KEY.
  3. Add these tables to §5.2 and to the privacy notice (Task 2).
- **Test:** run with `CACHE_STORE=database`.
  1. `POST /v1/auth/code` and `POST /v1/installations`.
  2. `travel(2)->hours()`; run the scheduled purge.
  3. Assert that `cache` holds no row for `md5('auth-code'.'email:mario@example.it')` or `md5('installations'.'ip:127.0.0.1')`, and that `sessions` has no expired row.
  4. Add a unit assertion that the limiter key passed to `by()` is not the plain email or IP.

  The reproduction on `85b74e7`, `test_limiter_rows_outlive_their_window`, shows both rows (6 in total) still present after 30 days.

#### D3. Code verification is unthrottled: brute force and lockout are bounded only by code issuance

- **ASVS:** 6.3.1, 6.6.3, 6.1.1, 2.4.1. P1 Task 4 deferral.
- **Where:** `routes/api.php:16` (no `throttle`), `AppServiceProvider.php:32-42` (per-IP keys on the full address), `LoginCodeService.php:111-149`.
- **Scenario, brute force:** each email can get 5 codes/h with 5 attempts each, which allows 25 guesses/h per account with no cumulative cap.
  - Against one account: about 0.06% per day, about 20% per year.
  - Against a list of N customer emails, in parallel: about N × 0.06% per day. Per-IP limits are keyed on the whole IPv6 address, so if the host has IPv6 (S3), one /64 gives unlimited source addresses.
  - Failures are not logged (M4), so nothing alerts.
- **Scenario, targeted lockout:** an attacker who knows a user's email sends wrong codes for that email in a loop.
  - Each pending code reaches 5 failures within seconds of being issued, so the victim can neither log in nor confirm deletion on `/cancella-account`.
  - The same lockout is possible more slowly through `/auth/code`: 5 requests/h exhaust the victim's per-email quota, and each one replaces the pending code. That part is inherent to per-email quotas; document it as residual risk.
- **Fix:**
  1. Add `throttle:auth-verify` with a per-IP limit (IPv4 /32, IPv6 /64, for example 30/h) and the same /64 normalization in `auth-code`, `installations` and `installation-api`.
  2. Add a cumulative failure cap per email (for example 20 failures in 24 h, then no more codes for 24 h, with an email notice).
  3. Log failures and lockouts with an HMAC of the email (M4).
  4. Preferably, bind codes to a challenge: `/auth/code` returns a random `richiesta` id that verify must present, and attempts are counted per challenge. Then a third party cannot burn the victim's code, and 6.6.2 is met too (M3). This needs a small app change.
- **Test:**
  - (a) 31 wrong verifies from one IP get a 429.
  - (b) 31 wrong verifies from `2001:db8::1` … `2001:db8::1f` (`withServerVariables(['REMOTE_ADDR' => …])`) get a 429.
  - (c) After 20 failures over 4 codes for one email, a correct fresh code is refused until the window passes.
  - (d) `Log::spy()` sees a security event on each failure.
  - (e) With challenge binding, wrong codes sent without the victim's `richiesta` do not raise the victim's attempt counter.

### Minor

| # | Title and ASVS | Scenario | Fix | Reproducing test |
|---|---|---|---|---|
| M1 | Account tokens never expire and users cannot sign out other devices (7.1.1, 7.1.2, 7.3.1, 7.3.2, 7.4.5, 7.5.2) | A token on a lost, sold or reinstalled phone stays valid forever (`config/sanctum.php:53`); the user cannot revoke it and support has no tool | Document lifetime and concurrency. Add an inactivity expiry on `last_used_at` (for example 180 days) with a scheduled prune, and a `POST /v1/auth/logout-all`. Mind app ruling R13: a 401 means "probably deleted", so the app message must also cover "expired" | Create a token, `travel(181)->days()`, run the prune, then `GET /v1/account` returns 401; logout-all leaves 0 tokens |
| M2 | Review login hardening (6.3.4, 6.5.1, 16.3.1) | Static 6-digit code under a **global** limiter of 5 per 900 s: about 480 guesses/day, about 16%/year. Anyone who knows the review email can lock the reviewers out for 15 minutes at a time. `/auth/code` skips SMTP for that email (`LoginCodeService.php:83-85`) and verify runs bcrypt: both are timing oracles that confirm a guessed review email. Concurrent increments on the database store can exceed the cap slightly. A bad hash logs a warning on every request, unthrottled (`:57`). Review tokens persist | Enable only during review windows, rotate the code each time, and delete the review account and its tokens afterwards (write it into rilascio.md / Task 22). Use a long random code (for example 12+ characters) instead of 6 digits. Add an artificial delay (or a fake send) so `/auth/code` takes the same time. Log once per window | 6 wrong review codes in parallel (`Http::pool` or a loop with `RateLimiter` spied) never give more than 5 `Hash::check` calls; time `/auth/code` for the review email against a normal email (assert a mail-send-equivalent delay) |
| M3 | Codes not bound to purpose or request (6.6.2) | A code from the `/cancella-account` email works on `/v1/auth/verify` and the reverse. A phishing page that asks the user to "confirm deletion" can harvest a login code | Store a `purpose` column (`login`, `delete`) and check it in `verify`. Better: the challenge binding of D3. Give the deletion email its own text (Task 9) | Issue a code through `POST /cancella-account/codice` (run the job), then `POST /v1/auth/verify` with it returns 422 |
| M4 | Security logging and log hygiene (16.1.1, 16.2.1, 16.2.5, 16.3.1-16.3.3, 16.4.3) | No record of failed verifies, lockouts, 429s, 401s or portfolio-field rejections, so D3-style attacks go unnoticed. `laravel.log` (`LOG_STACK=single`) is never rotated and stays on the same host. `ThresholdChecker.php:29` logs `QueryException` messages with bindings (push tokens). `findByCredential($secret)` lacks `#[\SensitiveParameter]`. `failed_jobs.exception` is unmasked for 24 h | Add a `security` log context with HMAC'd identifiers for the events above. Use `daily` inside the stack with `LOG_DAILY_DAYS` (keep the MaskEmails tap on `stack`). Log only the exception class in `ThresholdChecker`. Add `#[\SensitiveParameter]`. Write a log inventory in rilascio.md; ship to off-host storage if available | `Log::spy()`: a wrong verify, a 429 and a portfolio rejection each produce one `warning` with no email in clear; a forced `QueryException` in `ThresholdChecker` logs no binding values |
| M5 | No `Cache-Control: no-store` on API responses (14.3.2) | `/v1/account` (email) and quote responses carry `no-cache, private`, so the iOS/Android HTTP caches may store them on disk | In `SecurityHeaders`, set `Cache-Control: no-store` for `v1/*`, except where a public cache is intended (none today) | `GET /v1/account` asserts the header contains `no-store` |
| M6 | HSTS without `includeSubDomains`; plain HTTP not refused by the app (3.4.1, 12.2.1, 4.1.2) | The L2 header needs `includeSubDomains`. If SiteGround serves `http://api…` or redirects it, a misconfigured client leaks its Bearer token in clear without noticing | `max-age=31536000; includeSubDomains`. In Apache or the middleware, return 403/426 for non-HTTPS `/v1/*` (no redirect) and 301 only for `/cancella-account` | `HealthTest`: header contains `includeSubDomains`; an HTTP request to `/v1/health` (`$this->call(…, server: ['HTTPS' => 'off'])`) gets 4xx |
| M7 | Deletion page: no CSP or `frame-ancestors`; cookies without a prefix (3.3.1, 3.4.3, 3.4.6) | No script context today, but the page has no defense in depth. `X-Frame-Options` alone is deemed insufficient. Cookie `Secure` depends on env | `Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'`. Cookie name `__Host-sto_session`, with `secure` defaulting to true in production | `GET /cancella-account` asserts the CSP; the Set-Cookie name starts with `__Host-` and has `Secure` |
| M8 | Production configuration guards and key policy (13.4.2, 12.3.1, 11.1.1, 11.1.2, 13.3.1) | `APP_DEBUG=true` (`.env.example:4`) copied by mistake would expose stack traces and env data. `STO_WP_BASE_URL=http://…` would send the catalog key in clear. Expo token optional. `bootstrap/cache/config.php` holds every secret with default permissions. No APP_KEY rotation procedure | Extend the existing boot guard (`AppServiceProvider.php:53-60`): in production, refuse `app.debug=true` and non-https WP, Zoho and Expo URLs, and require the Expo token. Add `chmod 600 bootstrap/cache/config.php` to `deploy.sh`. Document the APP_KEY rotation (`APP_PREVIOUS_KEYS`; pending codes are invalidated) and a crypto inventory | `MailerGuardTest`-style: production with `app.debug=true` throws; `STO_WP_BASE_URL=http://x` throws |
| M9 | Quote free text accepts CR/LF and control characters; `fino_g` unbounded (2.2.1) | A user writes `nome="Mario\nTelefono: +39 …"`, which adds forged lines to the internal email and the Zoho Description (`QuoteLeadBuilder.php:33-51`) and can mislead the operator. `fino_g=1e999` renders as `inf` | `not_regex:/[\x00-\x1F\x7F]/` on single-line fields (allow `\n` only in `testo_libero`, then normalize it); `fino_g` `max:10000` | POST with a newline in `nome` returns 422; `fino_g=1e999` returns 422 |
| M10 | No negative cache or throttle on authenticated reads (15.2.2, 16.5.2) | When WP is slow or down, each `/v1/prices/history` and `/v1/catalog` request waits up to 10 s. A few clients exhaust PHP workers shared with the site and add load on the struggling WP | Cache the failure for 60 s (serve the fallback copy at once) and add `throttle` (for example 60/min per user) to the Sanctum group | `Http::fake` with a timeout: the second request within 60 s makes no outbound call (`Http::assertSentCount(1)`) |
| M11 | Code endpoint usable to send email (2.4.1, 15.2.2) | 20/h per IP and 5/h per recipient; with IPv6 rotation, unlimited senders. This sends code emails to arbitrary addresses and can exhaust the SiteGround quota and hurt the domain's sender reputation | /64 normalization (D3), a global hourly cap on code emails, and alerting. Becomes Important if S12 shows the quota is shared with the site | 21 requests from addresses in one /64 get a 429; global cap reached returns 202 with no mail sent and a log entry |
| M12 | WP deploy backups under `uploads` (13.4.5) | `sto-n52-deploy.sh:70-77` copies replaced theme and plugin `.php` files and the manifest into `wp-content/uploads/sto-backups/<timestamp>/`. They are reachable over HTTP: the manifest downloads, and the PHP files may execute out of context | Write backups to `~/sto-backups` (outside the docroot) or add a `Deny from all` `.htaccess` when the folder is created | Run the dry-run and apply on staging, then `curl -I https://…/wp-content/uploads/sto-backups/…/manifest` returns 403/404 |
| M13 | Shared-hosting trust boundaries (13.2.1, 13.3.1, 13.3.2) | API and WordPress share one Unix user, so a WP plugin RCE reads the API `.env` (DB, Zoho refresh token, APP_KEY). WP catalog and Expo use static keys; no vault | Accepted architecture. Record it in the spec as a known risk. Keep WP patched; rotate the Zoho, Expo and catalog keys after any WP incident; consider a separate SiteGround user or site for the API later | n/a (architecture) |
| M14 | Gaps in the §9 tests | The portfolio filter is tested only on synthetic JSON routes. The installation credential is tested only on `/v1/account`. The log-separation test has no account in context. The per-IP code limit is untested | Data-driven tests over every real route (Bearer vs installation, both ways). The portfolio filter on query, form and JSON for each real route. The log test with an authenticated account in the same process. 21 code requests for different emails from one IP get a 429 | The tests themselves |
| M15 | Unused routes registered (13.4.5, 15.2.3) | `GET/PUT storage/{path}` (signed, but unneeded), `/up` and `/sanctum/csrf-cookie`. The last creates a session row per call with no throttle, which feeds D2 | `config/filesystems.php:36` `serve => false`; `sanctum.routes => false` (or `Sanctum::ignoreRoutes()`); drop `health: '/up'`; remove the `inspire` command | `route:list` assertion: none of these URIs are registered |
| M16 | Single-factor authentication (6.3.3) | L2 asks for MFA or combined factors; the service uses only email codes. Low impact (no portfolio on the server), but the deviation is undocumented | Record the deviation and its justification in spec §6.1/§9. Passkeys (D19, Task 26) would close it | n/a (documentation) |
| M17 | Outbound calls follow redirects (15.3.2) | Guzzle follows up to 5 redirects, https to http included, and forwards custom headers across origins. A WP redirect rule (plugin, misconfiguration) would send `X-STO-App-Key` elsewhere or in clear | `->withoutRedirecting()` on the WP, Zoho and Expo clients; treat a 3xx as an error | `Http::fake` with WP returning 301 to `http://evil.test`: assert no request to `evil.test` and catalog fallback used |

---

## 7. Reproduction file

Throwaway file outside the repository: `C:\Users\abyss\AppData\Local\Temp\claude\606382349d75715b\7c7a86f1-603a-4907-a5d8-dc41ed25d88d\scratchpad\repro\ReproTest.php`, class `Tests\ScratchRepro\ReproTest`.

- Run from the repo with `CACHE_STORE=database php vendor/bin/phpunit --do-not-cache-result <path>`.
- Both tests pass on `85b74e7`, which confirms D1 and D2.
- It can be copied into `tests/Feature/` as the starting point for the D1 and D2 fix tasks, with the assertions inverted.
