# Rilascio del servizio (SiteGround)

Guida per `api-prova.sterlinaoro.it` (prova) e `api.sterlinaoro.it` (produzione). **Non contiene valori segreti**: i
valori stanno nel file `.env` sul server e nella copia in 1Password.

Il rilascio in produzione richiede l'ok esplicito di Enzo.

## 1. Struttura sul server

- Codice in `~/www/<sito>/app/` (clone da GitHub), con `<sito>` = `api-prova.sterlinaoro.it` o `api.sterlinaoro.it`.
- `public_html` deve puntare a `app/public`: collegamento simbolico
  `~/www/<sito>/public_html -> app/public` (da creare dopo aver rimosso la cartella `public_html` vuota creata da
  SiteGround). Se SiteGround non accetta il collegamento, alternativa da guida Laravel per l'hosting condiviso:
  `public_html/index.php` che carica `../app/vendor/autoload.php` e `../app/bootstrap/app.php`, con il `.htaccess`
  di Laravel copiato in `public_html`.
- **Chiave di deploy GitHub, sola lettura**: generare sul server una chiave (`ssh-keygen -t ed25519`), registrare la
  parte pubblica come *Deploy key* del repository **senza** permesso di scrittura, poi clonare con l'URL SSH.
- `.env` in `app/.env` con permessi `600` (`chmod 600 app/.env`); copia del file in **1Password**. Mai nel repository né in
  note o chat.
- `composer.phar` recente in `~/bin/composer.phar` (il composer di sistema 2.4.3 dà avvisi di deprecazione con PHP 8.4),
  con verifica del checksum:

  ```
  mkdir -p ~/bin && cd ~/bin
  EXPECTED="$(curl -sS https://composer.github.io/installer.sig)"
  /usr/local/bin/php84 -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
  /usr/local/bin/php84 -r "exit(hash_file('sha384', 'composer-setup.php') === '$EXPECTED' ? 0 : 1);" \
    && /usr/local/bin/php84 composer-setup.php --filename=composer.phar \
    || echo "CHECKSUM NON VALIDO"
  rm -f composer-setup.php
  /usr/local/bin/php84 ~/bin/composer.phar --version
  ```

  Si esegue sempre come `/usr/local/bin/php84 ~/bin/composer.phar ...`. Aggiornamento: `... composer.phar self-update`.
- Directory scrivibili: `app/storage` e `app/bootstrap/cache`.
- Primo avvio, in quest'ordine: **prima** creare `.env`, poi `cd ~/www/<sito>/app && /usr/local/bin/php84 ~/bin/composer.phar install --no-dev --optimize-autoloader`,
  `php84 artisan key:generate`, `php84 artisan migrate --force`.

  **Attenzione all'editor del File Manager.** `key:generate` scrive `APP_KEY` nel `.env`. Se in quel momento il file è
  aperto nell'editor di Site Tools e poi viene salvato, l'editor riscrive la versione vecchia e la chiave sparisce. Il
  servizio continua a funzionare finché la configurazione resta in cache, poi al primo rilascio risponde 500 con
  «APP_KEY vuota» nel log. È successo in produzione il 16/12. Quindi: chiudere l'editor prima di `key:generate` e,
  per ogni modifica successiva, riaprire il file da capo. La copia in 1Password si fa dopo `key:generate`.

  **Guardia d'avvio.** `app/Providers/AppServiceProvider.php` controlla la configurazione a ogni avvio, quindi anche con
  artisan e con `package:discover` di composer. Con `APP_ENV=production` il servizio si blocca, con un messaggio che nomina
  la variabile (mai il valore), se: `MAIL_MAILER` non è `smtp`; `APP_DEBUG` è acceso; `STO_WP_BASE_URL` non è `https://`
  (non ha un valore predefinito); `STO_ZOHO_ACCOUNTS_URL` o `STO_ZOHO_API_DOMAIN` sono valorizzati ma non `https://`;
  `STO_EXPO_ACCESS_TOKEN` è vuoto; `STO_MIN_APP_VERSION` non è vuota né `x.y.z` con soli numeri. Queste chiavi vanno
  scritte nel `.env` **prima** di `composer install` e di `key:generate`, altrimenti già `composer install` si ferma.

## 2. Chiavi del file `.env`

Base: `.env.example` e `config/sterlinaoro.php`. Impostazioni **obbligatorie**:

| Chiave | Valore / nota |
|---|---|
| `APP_NAME` | `"SterlinaOro API"` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false`. **Blocca l'avvio se acceso** in produzione |
| `APP_KEY` | generata **sul server** con `/usr/local/bin/php84 artisan key:generate`; non riusare quella locale |
| `APP_URL` | `https://api-prova.sterlinaoro.it` (prova) / `https://api.sterlinaoro.it` (produzione) |
| `APP_TIMEZONE` | `UTC`. **Non cambiare**: il servizio salva e confronta tutti gli orari in UTC |
| `LOG_CHANNEL` | `stack`. **Non passare a `single`/`daily`**: la mascheratura delle email è agganciata al canale `stack` |
| `LOG_STACK` | `daily` (canale interno dello stack; vuoto = `daily`): un file al giorno, `storage/logs/laravel-AAAA-MM-GG.log`. Con `single` il file non verrebbe mai ruotato |
| `LOG_DAILY_DAYS` | vuoto = `14`. Giorni di log conservati; vuoto, non numerico o 0 = 14. I file più vecchi li cancella Laravel alla prima scrittura del giorno |
| `LOG_LEVEL` | `warning` (o `info`); non `debug` |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | MySQL del sito (creato in Site Tools) |
| `CACHE_STORE` | `database`. Nota: il token di accesso Zoho è salvato qui **in chiaro** per al massimo 55 minuti |
| `SESSION_DRIVER`, `QUEUE_CONNECTION` | `database` (come da `.env.example`) |
| `SESSION_SECURE_COOKIE` | vuoto o assente = `true` in produzione (`APP_ENV=production`). Il cookie di sessione della pagina `/cancella-account` viaggia solo su HTTPS e, essendo `secure`, si chiama `__Host-sto_session` (path `/`, nessun dominio: non impostare `SESSION_DOMAIN`); senza `secure` si chiama `sto_session` |
| `MAIL_MAILER` | `smtp`. **MAI `log`**: l'email interna di quotazione contiene dati personali che finirebbero in `laravel.log`. **Blocca l'avvio se manca o è sbagliata**: con `APP_ENV=production` qualsiasi mailer diverso da `smtp` (`log`, `array`, ecc.) ferma il servizio (errore esplicito), anche durante il rilascio |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME` | SMTP SiteGround della casella `app@sterlinaoro.it` (host e porta da Site Tools; es. porta 465 con `MAIL_SCHEME=smtps`) |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | credenziali di `app@sterlinaoro.it` |
| `MAIL_TIMEOUT` | `10` (secondi). Letta da `config/mail.php` (predefinito 10 s): impedisce che una risposta attenda a lungo l'SMTP |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `servizioclienti@sterlinaoro.it`, `"SterlinaOro"` (decisione di Enzo del 9/12). Se il server SMTP non accetta questo mittente con le credenziali di `MAIL_USERNAME`, ci si ferma e si avvisa Enzo (controllo in §4) |
| `STO_WP_BASE_URL` | prova: `https://www.staging27.sterlinaoro.it` (richiede il certificato di staging, F0.10); produzione: `https://www.sterlinaoro.it`. **Blocca l'avvio se manca o non è `https://`** (nessun valore predefinito) |
| `STO_WP_CATALOG_KEY` | stesso valore della costante `STO_APP_CATALOG_KEY` nel `wp-config.php` del WordPress di destinazione |
| `STO_WP_TIMEZONE` | vuoto = `Europe/Rome`. Fuso dell'ora con cui WordPress salva i prezzi (`current_time('mysql')`, ora locale del sito): il servizio la converte in UTC. Deve coincidere con il fuso impostato in WordPress (Impostazioni > Generali; oggi `Europe/Rome`) |
| `STO_ZOHO_CLIENT_ID`, `STO_ZOHO_CLIENT_SECRET`, `STO_ZOHO_REFRESH_TOKEN` | client API Zoho (account condiviso di Alessio); da 1Password |
| `STO_ZOHO_ACCOUNTS_URL`, `STO_ZOHO_API_DOMAIN` | vuoti = `https://accounts.zoho.eu` e `https://www.zohoapis.eu`. **Bloccano l'avvio se valorizzati con un indirizzo non `https://`** |
| `STO_EXPO_ACCESS_TOKEN` | token di accesso Expo per le push. **Blocca l'avvio se vuoto** |
| `STO_QUOTE_NOTIFY_TO` | destinatario dell'email interna; vuoto = `servizioclienti@sterlinaoro.it` |
| `STO_LEAD_SOURCE` | vuoto = `App` |
| `STO_TOKEN_IDLE_DAYS` | vuoto = `180` (come per i due valori seguenti, vale solo un intero ≥ 1: un valore non numerico, `0` o negativo usa il default, non scade ogni token). L'accesso scade dopo questi giorni senza uso: il token vale solo se l'ultimo uso (`last_used_at`, o la creazione se mai usato) è più recente. Si controlla a ogni richiesta; `tokens:prune` toglie ogni giorno i token scaduti. Scaduto, l'app riceve 401 e torna alla schermata di accesso |
| `STO_CODE_MAIL_HOURLY_CAP` | vuoto = `100`. Massimo di email con codice (accesso e cancellazione insieme, revisori compresi) in un'ora. Oltre il tetto la risposta resta identica (202), ma non parte l'email e il log registra un solo avviso «Tetto orario dei codici raggiunto» all'ora, con il tetto. **Va tarato sulla quota di invio di SiteGround** (Enzo): durante un attacco gli utenti veri non ricevono il codice fino all'ora successiva |
| `STO_VERIFY_FAIL_ALERT` | vuoto = `200`. Codici sbagliati in un'ora (accesso e cancellazione, tutti gli utenti insieme) oltre i quali il log registra un solo errore «Picco di codici sbagliati» all'ora, con il conteggio: è il segnale di un attacco distribuito su molte email e reti |
| `STO_SECURITY_LOG_HOURLY_CAP` | vuoto = `300`. Righe di log di sicurezza («Limite di richieste superato», «Campi di portafoglio rifiutati») scritte in un'ora, tutte insieme; vale solo un intero ≥ 1. Oltre il tetto non si scrive altro, tranne una riga all'ora «Avvisi di sicurezza sospesi fino all'ora successiva» (senza dati personali): serve a non riempire il disco, condiviso con WordPress e MySQL, sotto attacco. In più ogni evento uguale (stesso messaggio, stessa rotta, stessa rete: IPv4, oppure /64 per IPv6) si scrive al massimo una volta al minuto, così chi ruota gli indirizzi dentro una /64 non esaurisce il tetto |
| `STO_REQUIRE_HTTPS` | vuoto o assente = acceso in produzione (`APP_ENV=production`), spento altrove. Acceso: l'API risponde 403 `{"error":"https_richiesto"}` a ogni richiesta non https (nessun reindirizzamento: un client che lo seguisse rimanderebbe in chiaro token e codici), `/cancella-account` passa a https con un 301, ogni altro percorso dà 403. Si basa solo su `$request->secure()`: **prima di rilasciare con il controllo acceso, su api-prova verificare `https` → 200 e `http` → 403 (§4)**; se il proxy di SiteGround non è fidato (`trustProxies`) ogni chiamata, anche https, verrebbe rifiutata. Per rimandare: `STO_REQUIRE_HTTPS=false` |
| `STO_MIN_APP_VERSION` | vuoto = controllo spento. **Blocca l'avvio se valorizzata in modo diverso da `x.y.z` con soli numeri** (ad esempio `v1.1.0`, `1.1` o `1.1.0-beta` fermano il servizio: prima solo `v1.1.0` spegneva il controllo in silenzio, mentre `1.1` e `1.1.0-beta` funzionavano come minimo; ora vale solo vuoto o `x.y.z`). Versione minima dell'app (`x.y.z`): una richiesta con `X-App-Version` (`x.y.z`) più vecchia riceve 426 `{"error":"aggiorna_app"}`, anche senza token. Intestazione assente o non valida: la richiesta passa. `/cancella-account` non è toccata. Si imposta solo dopo che la versione minima è in tutti gli store |
| `STO_REVIEW_EMAIL`, `STO_REVIEW_CODE_HASH` | accesso dei revisori Apple/Google, che non possono ricevere l'email con il codice. **Vuoti = accesso spento** (basta che uno dei due sia vuoto). Con entrambi impostati, quell'email entra con un codice fisso. Dall'app la richiesta del codice segue lo stesso percorso di un'email qualsiasi (riga nel database e invio sincrono dell'email) e conta nel tetto orario, ma **per loro vale solo il codice fisso**: il codice ricevuto per email non entra; dalla pagina `/cancella-account` non parte nulla. **Indirizzo**: una **casella o un alias esistente del nostro dominio** (altrimenti l'SMTP lo rifiuta e i tempi tornano distinguibili), dedicato e difficile da indovinare (non `review@`, `apple@`, `test@`), mai l'indirizzo di un cliente. **Codice**: lo sceglie Enzo e lo custodisce in 1Password; è di **esattamente 6 cifre** (l'app accetta solo quello). **L'hash è segreto quanto il codice**: un hash bcrypt di 6 cifre si scopre offline in pochi minuti, quindi sta solo nel `.env` del server e in 1Password, mai in chat, email o repository. Enzo lo calcola in Git Bash con `/c/Users/abyss/php84/php.exe -r "echo password_hash(trim(fgets(STDIN)), PASSWORD_BCRYPT), PHP_EOL;"`: il comando non mostra alcun invito, quindi digita il codice e premi Invio; il codice è visibile mentre lo digiti, perciò poi esegui `clear`. Incolla l'hash nel `.env` via Site Tools **tra apici singoli** (`STO_REVIEW_CODE_HASH='$2y$12$...'`): l'hash contiene `$`; phpdotenv interpola solo `${...}`, quindi gli apici sono una precauzione, non un obbligo. Se l'hash non è un bcrypt valido (incollato a metà, argon, codice in chiaro) l'accesso resta attivo ma rifiuta ogni codice e il log registra un avviso fisso. Dopo 5 tentativi in 15 minuti (limite unico, non per IP; contano anche quelli fatti a limite raggiunto) anche il codice giusto è rifiutato fino allo scadere della finestra |

**Regola d'uso dell'accesso dei revisori.** Si accende solo durante una revisione degli store: si imposta `STO_REVIEW_EMAIL` e `STO_REVIEW_CODE_HASH` all'invio in revisione. **Il codice cambia a ogni revisione** (nuovo codice, nuovo hash; mai riutilizzare quello della revisione precedente). A revisione conclusa si lancia `php84 artisan review:cleanup` (cancella l'account dei revisori, token compresi, e stampa «Account dei revisori cancellati: 0» oppure «1») e **poi si svuotano `STO_REVIEW_EMAIL` e `STO_REVIEW_CODE_HASH`** nel `.env` (e `config:cache`). L'ordine conta: `review:cleanup` legge l'email da `STO_REVIEW_EMAIL`. Con l'accesso acceso ogni verifica con un'email normale fa comunque un controllo bcrypt, così i tempi non rivelano l'email dei revisori.

**Casella dei revisori.** La casella `STO_REVIEW_EMAIL` riceve un'email a ogni richiesta di codice per quell'indirizzo (anche se per loro vale solo il codice fisso): va controllata o filtrata, e conta nel tetto orario dei codici.

Dopo ogni modifica al `.env`: `php84 artisan config:cache` (lo fa anche `deploy.sh`).

## 3. Cron (scheduler)

In Site Tools > Devs > Cron Jobs, ogni minuto:

```
* * * * * /usr/local/bin/php84 /home/customer/www/<sito>/app/artisan schedule:run > /dev/null
```

Il `> /dev/null` finale serve: senza, il cron di SiteGround manda un'email a ogni esecuzione con l'elenco dei comandi
eseguiti, cioè una al minuto (successo con la produzione il 16/12). Si scarta solo l'uscita normale: se `schedule:run`
si blocca, l'errore esce su stderr e l'email arriva lo stesso. Gli errori dei singoli comandi finiscono nel log di Laravel.

Se SiteGround non consente l'intervallo di 1 minuto, ogni 2 minuti (`*/2 * * * *`): `prices:import` è già pianificato ogni
2 minuti.

Comandi pianificati (`routes/console.php`), ognuno con un lock anti-sovrapposizione di 10 minuti:

| Comando | Quando | Cosa fa |
|---|---|---|
| `prices:import` | ogni 2 minuti | copia l'ultimo prezzo da WordPress e controlla le soglie (salta il controllo se il prezzo varia di oltre il 10%) |
| `login-codes:prune` | ogni 15 minuti (con il cron ogni 2 minuti: alle :00 e alle :30) | cancella i codici di accesso scaduti |
| `tokens:prune` | ogni giorno alle 03:20 UTC | cancella i token di accesso non usati da oltre `STO_TOKEN_IDLE_DAYS` giorni (180) |
| `installations:prune` | ogni giorno alle 03:00 UTC | cancella le installazioni senza contatti da oltre 180 giorni |
| `prices:prune` | ogni giorno alle 03:10 UTC | cancella i prezzi copiati da oltre 30 giorni |
| `expired-records:prune` | ogni ora | cancella le righe scadute di limitatori, lock e sessioni (tabelle `cache`, `cache_locks`, `sessions`): lo store `database` non le toglie da solo |
| `queue:work --stop-when-empty --max-time=50 --tries=3 --queue=default` | ogni minuto | svuota la coda (`QUEUE_CONNECTION=database`) |
| `queue:prune-failed --hours=24` | ogni giorno alle 00:00 UTC | cancella i job falliti da oltre 24 ore |

**Coda**: sull'hosting non c'è un worker permanente; la coda la elabora lo scheduler (comando `queue:work` sopra, che si
ferma da solo quando è vuota). Il codice della pagina di cancellazione account non parte durante la richiesta (altrimenti
i tempi di risposta rivelerebbero se l'email è registrata) ma come job: arriva entro 1-2 minuti.

## 4. Controlli al primo rilascio

- [ ] **HSTS**: `curl -sI -A "okhttp/4.12.0" https://<sito>/v1/health` contiene `Strict-Transport-Security`. Se manca,
  configurare `trustProxies` in `bootstrap/app.php` per il proxy di SiteGround.
- [ ] **Solo HTTPS (obbligatorio prima di accendere `STO_REQUIRE_HTTPS`)**: su api-prova `curl -sI https://<sito>/v1/health` dà `200` e `curl -sI http://<sito>/v1/health` dà `403` con `{"error":"https_richiesto"}`; `curl -sI http://<sito>/cancella-account` dà `301` verso https. Se anche la richiesta https dà 403, il proxy non è fidato: configurare `trustProxies` **prima** di accendere il controllo, altrimenti si bloccano tutte le chiamate dell'app. Controllare anche `Cache-Control: no-store` su `/v1/*`, la CSP su `/cancella-account` e il cookie `__Host-sto_session` con `Secure`.
- [ ] **Rotte inutili**: `/up`, `/sanctum/csrf-cookie` e `/storage/...` danno 404; `/v1/health` è l'unico controllo di salute.
- [ ] **WAF/captcha**: con User-Agent `okhttp/4.12.0` le risposte sono JSON, non la pagina `sgcaptcha`.
- [ ] **IP del client reale**: aprire `/cancella-account` da un IP noto (es. quello mostrato da un sito «qual è il mio IP»)
  e leggere la riga corrispondente in `sessions.ip_address` (oppure registrare per prova `request()->ip()` nel log e
  poi togliere la riga). Se compare l'indirizzo del proxy di SiteGround invece di quello reale, configurare
  `trustProxies` in `bootstrap/app.php`: altrimenti i limiti per IP (codici di accesso, installazioni, rotte
  dell'installazione) diventano limiti globali condivisi da tutti gli utenti.
- [ ] **MAIL_MAILER=smtp verificato**: nel `.env` `MAIL_MAILER=smtp` (non `log` né `array`) e una prova di invio reale
  (codice di accesso alla propria casella) arriva a destinazione. Se il codice non arriva, il log mostra solo la classe
  dell'errore (`TransportException`); per leggere il motivo senza inviare email né stampare la password:
  `php84 artisan tinker --execute='$t = app("mail.manager")->mailer("smtp")->getSymfonyTransport(); $t->start(); echo "SMTP OK\n";'`
  (un «535 Incorrect authentication data» indica una password sbagliata). Password con `#`, `$` o spazi: scriverla
  tra apici singoli nel `.env`; se contiene un apice singolo, cambiarla. Dopo la modifica: `config:cache`.
- [ ] **Mittente delle email**: mandare un codice vero a una casella di prova e verificare nelle intestazioni del messaggio che il mittente sia «SterlinaOro» <servizioclienti@sterlinaoro.it> e che SPF e DKIM risultino «pass». Se il server SMTP non accetta quel mittente con le credenziali usate, ci si ferma e si avvisa Enzo.
- [ ] **Tempi della pagina di cancellazione**: `POST /cancella-account/codice` impiega lo stesso tempo per un'email
  registrata e per una sconosciuta (la richiesta fa solo un inserimento nella tabella `jobs`), e il job viene elaborato:
  la tabella `jobs` si svuota entro 2 minuti e il codice arriva alla casella registrata.
- [ ] **Backup del rilascio WordPress (dopo il prossimo rilascio con `sto-n52-deploy.sh`)**: il backup si crea in `~/sto-backups/<ambiente>/n52-<Dx>-…` (fuori da `public_html`), **non** sotto `wp-content/uploads/sto-backups/`: `ls ~/sto-backups/<ambiente>/` mostra la cartella nuova e `ls ~/www/<ambiente>/public_html/wp-content/uploads/sto-backups/` non ne contiene di nuove. (Il server web serve i file statici dalla cartella `uploads` senza leggere `.htaccess`: i backup già presenti lì restano raggiungibili finché non vengono spostati, decisione di Enzo.) Il rollback accetta solo una cartella sotto `~/sto-backups/<ambiente>/`.
- [ ] **Scheduler**: entro pochi minuti dal primo cron `prices:import` gira ogni 2 minuti e `GET /v1/health` mostra
  `prezzo_aggiornato: true`.
- [ ] `.env` e `bootstrap/cache/config.php` con permessi `600` (lo script di rilascio imposta il secondo dopo `config:cache`); `APP_DEBUG=false` (una pagina d'errore non mostra stack trace); i file `laravel-*.log` senza email in chiaro (inventario in §9).

## 5. Prova di fumo e prova completa (api-prova)

Prova di fumo, con `curl -A "okhttp/4.12.0"`:

- [ ] `GET /v1/health` → 200 JSON con `prezzo_aggiornato: true` entro 5 minuti dal primo cron.
- [ ] `GET /v1/prices/latest` senza token → 401 JSON `{"message":"Unauthenticated."}`, anche senza intestazione
  `Accept: application/json` (non 500).
- [ ] Le intestazioni contengono `Strict-Transport-Security`.

Prova completa con l'indirizzo aziendale di Enzo, che riceve il codice:

- [ ] Accesso e token.
- [ ] Ultimo prezzo, storico `1w` e catalogo (24 voci).
- [ ] Installazione con un codice push di prova; soglia massima appena sotto il prezzo attuale (multiplo di 0,50); al
  ciclo successivo la soglia risulta «scattata». La notifica vera si prova nel Piano 2 con l'app.
- [ ] Richiesta di quotazione con cognome «PROVA N52»: lead in Zoho con fonte «App» ed email a servizioclienti.
  **Enzo cancella poi il lead di prova** (come nella N46).
- [ ] Cancellazione dell'account dalla pagina web.

## 6. Rilascio con lo script

```
deploy/deploy.sh prova --dry-run                    # mostra solo i comandi remoti
deploy/deploy.sh prova                              # ramo main
deploy/deploy.sh prova --branch <ramo>
deploy/deploy.sh produzione --conferma-produzione   # solo con l'ok esplicito di Enzo
```

Lo script (Git Bash su Windows) usa `ssh.exe` di Windows, chiave `C:\Users\abyss\.ssh\ID-55008200`, porta 18765,
utente `u14-m8gd0jcnfdov`, host `ssh.sterlinaoro.it`; modificabili con le variabili `SSH_BIN`, `SSH_KEY`, `SSH_USER`,
`SSH_HOST`, `SSH_PORT`, `PHP_BIN`, `COMPOSER_PHAR`, `REPO_BRANCH`. Esegue sul server (con `set -euo pipefail`, quindi si
ferma al primo errore): `git fetch`, `git reset --hard origin/<ramo>`, `composer install --no-dev --optimize-autoloader`
(con stdin da `/dev/null`, perché lo script stesso arriva da stdin), `artisan config:clear` (le migrazioni leggono il
`.env` attuale, non la configurazione in cache del rilascio precedente), `artisan migrate --force`, `config:cache`,
`route:cache`, poi stampa il commit (`git rev-parse --short HEAD`) e il risultato di `GET /v1/health` con `curl -f`. Se la
verifica di salute fallisce (errore HTTP o servizio non raggiungibile) stampa un messaggio di errore dopo il riepilogo
ed esce con codice diverso da zero. Non stampa mai il contenuto di `.env`.

### Se `deploy.sh` si ferma con un `.env` sbagliato

Dopo `config:clear` la guardia d'avvio (§1) legge il `.env` attuale: se una chiave è sbagliata o manca, `migrate` e i comandi seguenti si fermano con un messaggio che nomina la variabile e **la configurazione in cache non c'è più**. Rimedio: correggere il `.env` sul server, poi `php84 artisan config:cache` e `chmod 600 bootstrap/cache/config.php` (lo script lo fa dopo `config:cache`, ma qui si è fermato prima), infine **rilanciare il rilascio** (obbligatorio: quando `deploy.sh` si ferma a `migrate` il codice è già quello nuovo, ma migrazioni e `route:cache` non sono state eseguite, e `GET /v1/health` può rispondere 200 con migrazioni in sospeso), e solo dopo verificare `GET /v1/health`.

## 7. Rollback

1. Annotare il commit corrente (lo script lo stampa) e individuare quello precedente (`git log --oneline`).
2. Se l'ultimo rilascio ha applicato migrazioni: `php84 artisan migrate:rollback --step=<n>` **prima** di tornare
   indietro con il codice (servono i file di migrazione del codice nuovo). Un rollback può eliminare colonne o tabelle:
   valutare l'effetto sui dati.
3. Sul server, in `app/`: `git reset --hard <commit precedente>`, poi
   `/usr/local/bin/php84 ~/bin/composer.phar install --no-dev --optimize-autoloader`, `php84 artisan config:cache`,
   `php84 artisan route:cache`.
4. Verificare `GET /v1/health`. Ripristinare un backup del database solo se le migrazioni non sono reversibili.

## 8. Chiavi crittografiche e rotazione di `APP_KEY`

### Inventario

| Chiave | Cosa protegge | Dove sta |
|---|---|---|
| `APP_KEY` | cifratura e firma dei cookie (sessione e `XSRF-TOKEN` della pagina `/cancella-account`); impronte HMAC dei codici di accesso (`LoginCodeService`) e degli identificativi nei log e nei limitatori (`ChiaveLimiter`) | `.env` del server e 1Password; mai nel repository |
| `APP_PREVIOUS_KEYS` | chiavi precedenti, accettate solo per **leggere** cookie cifrati con una chiave vecchia | `.env` del server |
| `STO_WP_CATALOG_KEY` | autentica le chiamate del servizio verso il catalogo di WordPress (stesso valore di `STO_APP_CATALOG_KEY` in `wp-config.php`) | `.env` del server, `wp-config.php`, 1Password |
| `STO_ZOHO_CLIENT_SECRET`, `STO_ZOHO_REFRESH_TOKEN` | accesso al CRM Zoho (account condiviso di Alessio) | `.env` del server, 1Password |
| `STO_EXPO_ACCESS_TOKEN` | invio delle notifiche push | `.env` del server, 1Password |
| `STO_REVIEW_CODE_HASH` | hash bcrypt del codice dei revisori (segreto quanto il codice) | `.env` del server (solo durante una revisione), 1Password |
| `MAIL_PASSWORD` | casella `app@sterlinaoro.it` | `.env` del server, 1Password |

Il segreto delle installazioni e i token dell'account non dipendono da `APP_KEY`: sono salvati come hash SHA-256 nel database.

### Rotazione di `APP_KEY`

1. Su api-prova, mai direttamente in produzione: copiare il valore attuale di `APP_KEY` in `APP_PREVIOUS_KEYS`
   (più chiavi separate da virgola, la più recente per prima), poi generare la nuova con
   `php84 artisan key:generate --show` e metterla in `APP_KEY`. Salvare entrambe in 1Password.
2. `php84 artisan config:cache`, poi `GET /v1/health` e una prova di accesso con codice.
3. Effetti da aspettarsi:
   - i **codici di accesso e di cancellazione in sospeso non valgono più** (l'impronta HMAC è calcolata con la sola
     `APP_KEY` corrente): chi li aveva chiesti deve chiederne uno nuovo; scadono comunque in pochi minuti;
   - le **impronte HMAC dei log e dei limitatori cambiano**: i contatori dei limiti ripartono da zero e le impronte
     scritte prima non sono più confrontabili con quelle dopo;
   - i cookie di sessione cifrati con la chiave vecchia restano leggibili grazie a `APP_PREVIOUS_KEYS`;
   - i token dell'account, i segreti delle installazioni e le soglie non cambiano: gli utenti restano connessi.
4. Dopo la scadenza dei cookie (`SESSION_LIFETIME`, 120 minuti) togliere la chiave vecchia da `APP_PREVIOUS_KEYS` e rifare
   `config:cache`.
5. Ruotare `APP_KEY` se sospetta compromessa (file `.env` o backup esposti) e, in ogni caso, almeno una volta l'anno.

## 9. Inventario dei log

| Cosa | Dove | Quanto | Contenuto |
|---|---|---|---|
| Log dell'applicazione | `~/www/<sito>/app/storage/logs/laravel-AAAA-MM-GG.log` (un file al giorno) | `LOG_DAILY_DAYS` giorni (14); i file più vecchi si cancellano da soli | Righe `[data] ambiente.LIVELLO: messaggio {contesto}`, con livello da `LOG_LEVEL` (`warning`). Le email sono mascherate dal tap `MaskEmails` (`m***@dominio`) |
| `failed_jobs` (tabella) | database | `queue:prune-failed --hours=24` ogni giorno a mezzanotte UTC (`routes/console.php`): una riga resta da 24 a 48 ore | Il job fallito con l'eccezione. **Non è mascherata**: un'eccezione dell'invio email può contenere l'indirizzo del destinatario per quel periodo |
| Righe dei limitatori e dei lock (tabella `cache`) | database | `expired-records:prune` ogni ora | Solo impronte HMAC di email e IP, mai in chiaro |
| Sessioni della pagina di cancellazione (tabella `sessions`) | database | cancellate ogni ora da `expired-records:prune` dopo 120 minuti di inattività | IP e browser in chiaro, cancellati ogni ora dopo 120 minuti di inattività |
| Log del server web e della PHP di SiteGround | Site Tools (Statistics, error log) | secondo SiteGround | Indirizzi IP e percorsi delle richieste: fuori dal controllo del servizio |

**Cosa si registra per la sicurezza** (livello `warning`; i due eventi con `rotta` e `ip_hmac` hanno una riga al minuto per (evento, rotta, rete) e un tetto orario, `STO_SECURITY_LOG_HOURLY_CAP`; `/v1/health` ha un limite di 60 richieste al minuto per IP; solo identificativi HMAC a 16 caratteri: `email_hmac`, `ip_hmac`; mai email, IP, token, codici o valori ricevuti):

- `Verifica del codice non riuscita` (con `motivo`: `codice`, `richiesta` o `bloccato`, `scopo`, `email_hmac`) e `Tetto di errori del codice raggiunto`;
- `Limite di richieste superato` (`rotta` = il modello dell'URI, ad esempio `v1/auth/code`, e `ip_hmac`): le 429 dei limitatori e dei tetti di errori, al massimo una riga al minuto per (messaggio, rotta, rete) e 300 righe l'ora in tutto;
- `Campi di portafoglio rifiutati` (`rotta`, `ip_hmac` e `campi` = i **nomi** vietati trovati, mai i valori);
- `Tetto orario dei codici raggiunto` e, a livello `error`, `Picco di codici sbagliati`: uno all'ora, con i conteggi;
- `Controllo soglie interrotto`: per le eccezioni del database solo la classe, mai il messaggio (conterrebbe i valori dei parametri, ad esempio i codici push).

**Cosa non si registra**: le **401** (token dell'account o credenziale dell'installazione non validi) non si registrano una per una: i token non sono indovinabili, ogni riga sarebbe solo rumore e un attacco che le moltiplica si vede già dai 429 e dal registro del server web. Non si registrano nemmeno i dati delle richieste di quotazione né quelli dei clienti.

**Come si leggono**: solo via SSH con l'utente del sito (la cartella `storage` non è esposta dal web: `public_html` punta a `app/public`). Esempi: `ls -l ~/www/<sito>/app/storage/logs/`; `grep -h "Limite di richieste superato" ~/www/<sito>/app/storage/logs/laravel-*.log | tail`; `grep -c "Verifica del codice non riuscita" ~/www/<sito>/app/storage/logs/laravel-AAAA-MM-GG.log`. Lo stesso `ip_hmac` in righe diverse indica lo stesso IP, senza rivelarlo; cambia se si ruota `APP_KEY` (§8).

**Fuori dal server**: oggi i log restano sul server (nessuna copia esterna). Se si vuole una copia fuori dal server (SiteGround non offre un canale di log esterno): decisione di Enzo.
