# App portafoglio oro (N52) — progetto esecutivo, versione 1

Stato: **APPROVATO da Enzo il 2026-11-28**, dopo una revisione indipendente e con le sue risposte del 28/11. Il
prossimo passo è il piano di lavoro passo per passo; nessun codice prima.

Documenti collegati:
- [analisi.md](analisi.md): riflessione, orofoglio.it, perché niente blockchain;
- [relazione-soci.docx](relazione-soci.docx): proposta approvata da Alessio il 28/11;
- [partner/metalpriceapi.md](../../../partner/metalpriceapi.md): fornitore dei prezzi.

## 1. Intento

- **Il servizio.** Un'app gratuita per iPhone e Android. Chi si registra inserisce il proprio oro fisico (monete e
  lingotti), ne vede il valore aggiornato ogni pochi minuti e l'andamento nel tempo, e riceve un avviso quando il
  valore scende sotto una soglia minima o supera una massima.
- **Perché lo facciamo.** Essere presenti quando chi possiede oro decide di vendere o comprare. A quel punto la
  richiesta di quotazione entra nel CRM Zoho come lead e segue il flusso abituale: Affare, preventivo
  dell'operatore, operazione con Krysos.
- **La promessa che ci distingue:** «il tuo portafoglio è cifrato sul tuo telefono: nemmeno noi possiamo vederlo».
  Ogni scelta tecnica deve renderla vera, non solo dichiararla.
- **Approvazioni:**
  - strada per i dati: Enzo, 28/11 (prima versione con i dati solo sul telefono, seconda con una copia cifrata sul
    server);
  - progetto: Alessio, 28/11; Luigi ha dato il via libera nella prima riunione;
  - MetalPriceAPI: nessuna richiesta, si usa il Basic Plus attuale (decisione del 28/11 su parere del legale);
  - risposte di Enzo alle domande della revisione: 28/11 (§11).

## 2. Obiettivi, non obiettivi, anti-obiettivi

### Obiettivi della versione 1

| | Obiettivo |
|---|---|
| G1 | Inserire **monete** scelte dal catalogo del sito, **lingotti** (peso e titolo) e **voci libere** (descrizione, peso, titolo), con le quantità. |
| G2 | **Valore del portafoglio** = Σ grammi di oro fino × prezzo €/g. Si aggiorna all'apertura e ogni 2 minuti mentre l'app è aperta. **Grafico** su 24 ore, 1 settimana, 1 mese e 1 anno, calcolato sul telefono applicando la composizione attuale allo storico dei prezzi. Nell'interfaccia si chiama «valore del tuo oro di oggi nel tempo». *Scelta di Claude:* niente 5 anni. Nel database del sito i dati ogni pochi minuti partono dal 10/5/2022; prima ci sono serie giornaliere di altra provenienza (Stooq, sistema.md), non coperte dalla decisione su MetalPriceAPI. |
| G3 | **Registrazione con la sola email**, con un codice monouso. Nessuna password. **Cancellazione dell'account** dall'app e da una pagina web. |
| G4 | **Soglie** minima e massima, in euro oppure in percentuale. Il telefono le converte in soglie di prezzo arrotondate (§6.3). Le soglie sono legate a un **codice anonimo dell'installazione**, non all'account (decisione del 28/11, strada A). Quando il prezzo le raggiunge arriva una **notifica push**; non ci sono avvisi via email. Ogni soglia scatta una volta sola. |
| G5 | **«Chiedi una quotazione»**: vendo o compro, voci scelte dal portafoglio e/o testo libero, nome, cognome, telefono, città e consenso. La richiesta diventa un lead nel CRM con fonte «App», più una notifica interna via email. |
| G6 | **Backup cifrato** del portafoglio: si esporta in un file protetto da una frase scelta dall'utente e si importa su un altro telefono. |
| G7 | **Pagina di presentazione** su sterlinaoro.it con i link agli store. Testi preparati da Claude, pagina pubblicata da Enzo. |
| G8 | **Pubblicazione** su App Store e Google Play. |

### Non obiettivi della versione 1

- Copia cifrata sul server e uso su più dispositivi: è la versione 2. La versione 1 va però progettata per
  accoglierla (§6.6).
- Riconoscimento delle monete da foto.
- Prezzi «Vendi a noi» e «Compra da noi» di Krysos nell'app (serve il loro accordo).
- Argento e altri metalli; lingue diverse dall'italiano; schermate pensate per tablet; widget.
- Compravendita dentro l'app. L'app non conclude operazioni: inoltra solo richieste.
- Iscrizione alla newsletter dall'app (in seguito, da valutare).

### Anti-obiettivi: sarebbe un fallimento anche se funzionasse

- Il server riceve, in qualunque forma, quantità, grammi, valori o composizione del portafoglio. Unica eccezione: le
  voci che l'utente sceglie di mettere in una richiesta di quotazione.
- Nell'app ci sono strumenti di terzi per statistiche, pubblicità o raccolta crash che inviano dati sull'utente
  (Google Analytics, Firebase Analytics, SDK pubblicitari).
- Dati personali scritti dove non si possono cancellare, blockchain compresa.
- Il valore mostrato sembra un'offerta di prezzo o un consiglio d'investimento.
- Un problema dell'app o del suo servizio rallenta o rompe sterlinaoro.it.

## 3. Vincoli

- **Privacy e store:**
  - GDPR, con dati ridotti al minimo;
  - Apple chiede che la cancellazione dell'account si possa avviare dentro l'app (linea guida 5.1.1(v));
  - Google Play chiede la cancellazione dall'app e un indirizzo web per chiederla;
  - servono un'informativa privacy dell'app (iubenda) e le schede «Privacy» (Apple) e «Sicurezza dei dati» (Google);
  - i testi per il pubblico li approva Enzo.
- **Prezzi:** MetalPriceAPI Basic Plus (ritardo di 5 minuti sul mercato). I prezzi li scarica solo il WordPress del
  sito, come oggi ogni 2 minuti. L'app e il suo servizio non chiamano mai MetalPriceAPI e non conoscono la chiave.
  Prezzi e storico sono visibili solo agli utenti registrati.
- **Hosting:** SiteGround, stesso account del sito. Verificato il 28/11:
  - PHP 8.2, Composer 2.4, Node 22, estensioni sodium, pdo_mysql, intl;
  - più siti nello stesso account (oggi sterlinaoro.it, staging27 e i domini alias);
  - non ci sono processi sempre attivi: i lavori periodici vanno con il cron;
  - l'anti-bot di SiteGround (`sgcaptcha`) può bloccare le richieste automatiche (sistema.md). Il 28/11 una richiesta
    con l'intestazione di un'app Android (`okhttp`) all'API dei prezzi ha avuto 200 JSON. In F0 si prova il nuovo
    sottodominio e, se serve, si chiede all'assistenza di escluderlo dall'anti-bot (§11.8).
- **Sviluppo da Windows.** Senza un Mac non si compila per iPhone: si usa il servizio cloud **EAS Build** di Expo.
  Per provare l'app su iPhone serve comunque un iPhone vero (domanda aperta §11).
- **Produzione:** sterlinaoro.it non si tocca senza l'ok di Enzo. Ogni modifica passa prima dallo staging27. Anche il
  DNS (il nuovo sottodominio) si modifica solo con il suo ok.
- **Segreti** (chiavi Zoho, token Expo, password SMTP, chiavi di firma delle app): in 1Password e nelle variabili
  d'ambiente del server. Mai nel repository né nelle note.
- **Dove sta il codice.** Fuori da OneDrive: le cartelle `node_modules` e `vendor`, con decine di migliaia di file,
  e la sincronizzazione creerebbero problemi. Si usa una cartella locale con un repository Git e una copia remota
  privata (domanda aperta §11). Nel workspace restano solo documenti e piani.
- **Catalogo monete:** la fonte unica è l'opzione `sterlinaoro_catalog_coins` del sito (24 voci, con `grams_fine`).
  Il 28/11 sono emerse incongruenze da correggere **prima** che l'app ci calcoli i valori:
  - Marengo Austriaco (8 fiorini): peso 3,226 g con oro fino 5,8064 g. Uno dei due valori è sbagliato: 6,45 g e
    5,806 g sono quelli degli 8 fiorini, 3,226 g è il peso dei 4 fiorini;
  - Britannia 1 oz e 50 $ Gold Eagle hanno oro fino 31,1045 g, Krugerrand e Vienna 31,1035 g. Un'oncia è 31,1035 g.

## 4. Strade considerate

### 4.1 Dove stanno i dati del portafoglio (deciso)

| Strada | Esito | Motivo |
|---|---|---|
| Database sul nostro server, in chiaro o cifrato con chiavi nostre | scartata | Potremmo leggere tutto; crea l'archivio più delicato possibile; non serve per valore e avvisi |
| Hash su blockchain | scartata | L'impronta non contiene i dati, si indovina, non si cancella (EDPB 02/2025) |
| **Cifratura sul telefono** | **scelta** | Solo l'utente legge i dati; al server arrivano solo email e soglie di prezzo arrotondate |

Fasi decise da Enzo: **A** (solo telefono) nella versione 1, **B** (copia cifrata sul server) nella versione 2.

### 4.2 Dove sta il servizio (scelta di Claude)

| Strada | Pro | Contro | Esito |
|---|---|---|---|
| Plugin dentro il WordPress di produzione | Riusa prezzi, Zoho e lo strumento di rilascio | Lega l'app al sito: un errore o un picco di traffico dell'app colpisce sterlinaoro.it; contraddice la relazione approvata («separato dal sito») | scartata |
| **Servizio PHP separato su un sottodominio dello stesso hosting** | Isolato dal sito; fornitore già in contratto e già nell'informativa; dati in UE; Laravel è già noto (bullion999) | Un secondo applicativo da mantenere | **scelta** |
| Piattaforma esterna (Supabase, Firebase) | Veloce da avviare | Dati presso un altro fornitore, spesso fuori UE; spinge verso i suoi strumenti di statistica | scartata |

### 4.3 Tecnologia dell'app (scelta di Claude)

| Strada | Pro | Contro | Esito |
|---|---|---|---|
| **React Native con Expo (TypeScript)** | Una sola base di codice; build iOS da Windows con EAS; notifiche push di Expo; ecosistema JavaScript vicino allo stack del sito | Dipendenza dai servizi Expo per build e push | **scelta** |
| Flutter | Ottime prestazioni e interfaccia | Per iOS serve un Mac o un servizio di build esterno; linguaggio (Dart) nuovo per noi | scartata |
| Due app native (Swift e Kotlin) | Massimo controllo | Doppio lavoro e doppia manutenzione | scartata |

### 4.4 Notifiche push (scelta di Claude)

- **Expo Push Service** nella versione 1: una sola interfaccia per Apple (APNs) e Google (FCM). Riceve solo il
  codice push del telefono e un testo generico, senza importi (§6.4).
- Collegare APNs e FCM direttamente è possibile più avanti, se si vuole togliere un fornitore.

## 5. Architettura

```
 Telefono (app Expo)                                Hosting SiteGround
 ┌──────────────────────────────┐   HTTPS + token   ┌────────────────────────────┐
 │ Portafoglio CIFRATO          │ ────────────────▶ │ Servizio «api» (Laravel)   │
 │ (resta qui, mai inviato)     │  email, soglie €/g│ api.sterlinaoro.it         │
 │ Calcolo valore e grafico     │ ◀──────────────── │ DB proprio: account, soglie,│
 │ Conversione soglie € → €/g   │  prezzi, storico, │ codici push, prezzi copiati │
 │ Backup cifrato con frase     │  catalogo         └──┬──────────┬──────────┬───┘
 └──────────────────────────────┘                      │          │          │
                                    legge prezzi e     │          │ lead     │ notifiche
                                    catalogo (cron)    ▼          ▼          ▼
                                  ┌──────────────────────┐  ┌──────────┐ ┌──────────────┐
                                  │ WordPress sterlinaoro│  │ Zoho CRM │ │ Expo Push →  │
                                  │ prezzi ogni 2 min    │  │ (lead    │ │ APNs / FCM   │
                                  │ (MetalPriceAPI)      │  │  «App»)  │ └──────────────┘
                                  └──────────────────────┘  └──────────┘
```

### 5.1 Componenti

1. **App** (`sterlinaoro-app`): React Native con Expo, TypeScript. Profili di build: sviluppo, anteprima (prove
   interne) e produzione.
2. **Servizio «api»** (`sterlinaoro-api`): Laravel 13 su PHP 8.4, impostato per il sito in Site Tools. *Correzione
   tecnica del 28/11, durante il piano:* Laravel 11 non riceve più aggiornamenti di sicurezza da marzo 2026. Se PHP
   8.4 non si può usare da riga di comando, si usa Laravel 12 su PHP 8.2 (regola nel piano, F0.4). Proposta di indirizzi: `api.sterlinaoro.it` per la
   produzione e `api-prova.sterlinaoro.it` per le prove. Ha un proprio database MySQL, separato da quello di
   WordPress, e un cron ogni minuto per lo scheduler di Laravel.
3. **WordPress sterlinaoro.it** (esistente). Due ruoli:
   - **prezzi:** il servizio legge `GET /wp-json/gold-prices/v1/latest/eur` ogni 2 minuti e lo storico da
     `/minute/eur/{24h|1w|1m|1y|5y}`. Li conserva e li serve all'app con una cache;
   - **catalogo:** nuovo mu-plugin `sto-app-catalogo.php`, in sola lettura, con l'endpoint
     `GET /wp-json/sto-app/v1/catalogo`. Restituisce pkey, nome, peso, titolo, `grams_fine`, immagine e ordine delle
     voci di `sterlinaoro_catalog_coins`, protetto da una chiave condivisa con il servizio. Passa dallo staging e va
     in produzione con l'ok di Enzo, con lo strumento di rilascio della N46.
4. **Zoho CRM:** il servizio crea il lead con un **client API dedicato** (Self Client nell'account Zoho condiviso,
   permesso di sola creazione dei lead). Usa la stessa struttura di `SterlinaOro_Zoho_CRM::build_lead_data()` del
   tema (layout «Sterlinaoro», campi Last_Name, First_Name, Phone, Email, City, Description) con
   `Lead_Source = "App"`. Il valore va aggiunto all'elenco in Zoho.
5. **Email:** codici di accesso e notifica interna delle richieste. Mittente `app@sterlinaoro.it` (da creare), con
   SPF e DKIM validi; vedi il lavoro sull'SPF della N46. *Scelta di Claude:* si usa la posta in uscita di SiteGround,
   già compresa nell'hosting. Se i codici arrivano male, si passa a ZeptoMail di Zoho, già nel record SPF ma a
   pagamento.
6. **Expo Push Service** per le notifiche.

### 5.2 Dati sul server (e solo questi)

| Tabella | Contenuto | Note |
|---|---|---|
| `users` | id, email, data di creazione, ultimo accesso, data di accettazione dell'informativa e dei termini | Nessun nome né telefono nell'account |
| `login_codes` | email, codice in forma di hash, scadenza (10 min), tentativi | Cancellati alla scadenza |
| `personal_access_tokens` | token di accesso all'account (Laravel Sanctum, in forma di hash) | Revocabili |
| `installations` | id casuale (32 esadecimali), segreto dell'installazione in forma di hash, codice push Expo, piattaforma, **giorno** dell'ultimo contatto | **Nessun legame con `users`**, nessuna data di creazione né orario (correzione del 28/11, vedi sotto). Si cancellano dall'app, all'uscita dall'account o dopo 180 giorni senza contatti |
| `thresholds` | installation_id + tipo (min o max) come chiave, **prezzo €/g arrotondato**, attiva, data di scatto | Nessun importo in euro, nessun legame con l'email, nessuna data di creazione o modifica |

Le tabelle `installations` e `thresholds` non hanno colonne verso `users`, e nessuna richiesta porta insieme le due
credenziali (§6.3). Chi legge il database vede soglie anonime, non chi le ha impostate.

*Correzione del 28/11 (revisione finale del Piano 1, decisione di Claude R24):* gli orari al secondo, cioè l'ULID
dell'installazione, `created_at` e `updated_at`, e l'ultimo contatto preciso, si potevano confrontare con gli orari
dell'account (creazione dell'utente, uso del token) e ricostruire chi ha impostato quali soglie. Per questo
l'identificativo è casuale, le due tabelle non hanno date di creazione o modifica, e dell'ultimo contatto si tiene
solo il giorno.
| `prices` | data e ora, prezzo €/g e €/oz copiati dal sito | Per il controllo delle soglie |
| `quote_requests` | id, user_id, data, stato (lead creato o no), id del lead Zoho | **Nessun contenuto** della richiesta. *Correzione del 28/11, durante il piano:* come per i moduli del sito, il lead si crea subito; se Zoho non risponde, l'email interna parte con «LEAD NON IN ZOHO» e i dati per l'inserimento a mano. Niente nuovi tentativi automatici, che rischierebbero doppioni |

Nei log niente email in chiaro: vanno mascherate come in N46. Gli indirizzi IP restano solo nei log standard del
server web.

### 5.3 Dati sul telefono

- **Portafoglio:** un documento JSON
  `{ schema: 1, items: [{ id, tipo: moneta|lingotto|altro, pkey?, descrizione, quantita, peso_lordo_g?, titolo_millesimi?, fino_g_unita, nota?, aggiunto_il }], soglie_utente: { min_eur?, max_eur?, min_pct?, max_pct? } }`.
  - È cifrato con XChaCha20-Poly1305 (`@noble/ciphers`), con una chiave casuale a 256 bit custodita in
    `expo-secure-store`. Su iPhone l'accessibilità è «solo questo dispositivo», quindi la chiave non va nei backup
    iCloud.
  - Le soglie in euro scelte dall'utente restano solo qui.
- **Cache non sensibile:** ultimo prezzo, storico e catalogo.
- **Token di accesso:** in `expo-secure-store`.

## 6. Funzionamento

### 6.1 Registrazione e accesso

1. L'utente scrive l'email.
2. `POST /v1/auth/code` manda un codice di 6 cifre valido 10 minuti. La risposta è sempre «inviato», anche se
   l'email non esiste, così non si scopre chi è registrato. Ci sono limiti per email e per IP.
3. L'utente inserisce il codice. `POST /v1/auth/verify` crea l'account al primo accesso, con l'accettazione
   dell'informativa e dei termini, e restituisce un token di lunga durata.
4. Dall'app:
   - «Esci» revoca il token dell'account e cancella l'installazione (codice push e soglie), con la credenziale
     dell'installazione;
   - «Cancella account» chiede conferma, poi chiama `DELETE /v1/account` e `DELETE /v1/installation`. Sono due
     chiamate separate, perché il server non sa che le due cose appartengono alla stessa persona.
5. Pagina web di cancellazione (requisito di Google Play): email → codice → cancellazione dell'account.
   L'installazione non è collegata all'email: la cancella l'app, oppure sparisce da sola dopo 180 giorni senza
   contatti. L'informativa lo spiega.
6. La cancellazione dell'account elimina account, token e metadati delle richieste. I lead già nel CRM seguono le
   regole del CRM e l'informativa (§8).

*Scelta di Claude:* la registrazione è obbligatoria all'avvio, come chiesto da Enzo («chi si registra»). Apple
potrebbe contestarla, perché il portafoglio funziona tutto sul telefono. In quel caso si attiva «continua senza
account» per portafoglio e valore, e la registrazione resta necessaria per la quotazione. L'app va costruita in modo
che questa modifica sia piccola. Prezzi, storico e catalogo richiedono il token dell'account; se si attiva «continua
senza account», bastano la credenziale dell'installazione.

### 6.2 Valore e grafico

- Ogni voce ha un `fino_g_unita`:
  - **moneta:** dal catalogo;
  - **lingotto:** peso × titolo (999,9 di predefinito);
  - **voce libera:** peso × titolo inseriti dall'utente.
- **Valore** = Σ (quantità × `fino_g_unita`) × prezzo €/g, con prezzo €/g = prezzo €/oz ÷ 31,1035.
- **Grafico:** lo storico arriva dal servizio, ridotto a circa 300 punti per periodo. Il telefono moltiplica ogni
  punto per i grammi fini attuali.
- In ogni schermata con il valore compare l'avvertenza: «Stima del valore dell'oro fino, con prezzo di mercato
  ritardato di alcuni minuti. Non è un'offerta di acquisto o vendita né una consulenza».

### 6.3 Soglie

Con G = grammi fini totali (se G = 0 le soglie in euro sono disattivate), sul telefono:
- soglia massima di prezzo = (valore massimo ÷ G) **arrotondata per difetto** a 0,50 €/g;
- soglia minima di prezzo = (valore minimo ÷ G) **arrotondata per eccesso** a 0,50 €/g;
- con le **soglie in percentuale**: prezzo attuale × (1 ± p), arrotondato allo stesso modo. Non rivelano niente sui
  grammi.

L'arrotondamento fa scattare l'avviso un po' prima del valore scelto, mai dopo. Da solo non nasconde i grammi: chi
sceglie una soglia tonda li rivelerebbe quasi esattamente (20.000 ÷ 95,50 ≈ 209 g). Per questo le soglie **non sono
legate all'account** (strada A, decisa da Enzo il 28/11).

**Installazione anonima:**
- Al primo avvio l'app chiama `POST /v1/installations` e riceve un id casuale e un segreto, che conserva in
  `expo-secure-store`.
- Codice push e soglie si inviano solo con questa credenziale (`Authorization: Installation <id>:<segreto>`), mai
  con il token dell'account. Gli endpoint dell'installazione rifiutano il token dell'account, e viceversa.
- Il server non registra nessun legame tra installazione e account: né in tabella né nei log applicativi.
- Il rischio che resta è l'incrocio manuale dei log del server web (IP e orari). Va scritto nell'informativa.

Funzionamento:
- **Sincronizzazione:** `PUT /v1/installation/thresholds { min_eur_g, max_eur_g }` a ogni modifica di soglie o
  portafoglio.
- **Controllo sul server:** dopo ogni nuovo prezzo, ogni 2 minuti. Se il prezzo è ≥ massimo o ≤ minimo:
  - notifica push all'installazione;
  - la soglia diventa «scattata» e non si ripete.
- **Nell'app:** «Soglia raggiunta», con l'invito a impostarne una nuova e il pulsante «Chiedi una quotazione».
- **Controllo all'impostazione:** se una soglia è già superata dal prezzo attuale, l'app avvisa e non la salva.

### 6.4 Testi delle notifiche

I testi sono generici: il server non conosce gli importi. Bozza, da approvare da Enzo:
- **massima:** «Il tuo oro ha raggiunto la soglia massima che hai impostato. Apri l'app per vedere il valore.»
- **minima:** «Il tuo oro è sceso sotto la soglia minima che hai impostato. Apri l'app per vedere il valore.»

La notifica, aperta, porta alla schermata del valore con il pulsante «Chiedi una quotazione».

### 6.5 Richiesta di quotazione

- **Modulo nell'app:**
  - vendo o compro;
  - voci scelte dal portafoglio, ciascuna modificabile, oppure testo libero;
  - nome, cognome, telefono, città; l'email viene dall'account;
  - casella di consenso al ricontatto, con link all'informativa, come nei moduli del sito.
- `POST /v1/quote-requests`. Il servizio crea il lead in Zoho:
  - le voci scelte finiscono in Description, nello stesso formato dei moduli del sito;
  - Lead_Source = «App»;
  - una notifica interna via email alla casella che oggi riceve le notifiche dei moduli.
- Il servizio non conserva il contenuto della richiesta: lo passa a Zoho e all'email interna. Se Zoho non risponde,
  l'email porta l'avviso «LEAD NON IN ZOHO», come per i moduli del sito.
- Alla prima richiesta l'app propone di ricordare nome, telefono e città sul telefono, cifrati, per le volte
  successive.

### 6.6 Backup e predisposizione per la versione 2

- **Esporta:**
  1. l'utente sceglie una frase di almeno 12 caratteri;
  2. dalla frase si ricava la chiave con scrypt (`@noble/hashes`; parametri decisi da chi costruisce, almeno N=2^15);
  3. il portafoglio si cifra con XChaCha20-Poly1305;
  4. il file `.sopf` si salva con il menu di condivisione del telefono (File, Google Drive, email a sé).
- **Importa:** si apre il file, si inserisce la frase e il portafoglio sostituisce o si unisce a quello presente
  (lo chiede l'app).
- **Predisposizione per la versione 2:**
  - il documento ha il numero di versione dello schema;
  - la cifratura è separata dall'archiviazione;
  - nella versione 2 la chiave del portafoglio si cifrerà con una chiave derivata da una frase di recupero, e al
    server arriverà solo il blocco cifrato.

## 7. Interfaccia (schermate della versione 1)

1. **Benvenuto:** cosa fa l'app e la promessa sulla privacy, in tre righe; pulsante «Inizia».
2. **Accesso:** email e codice; link a informativa e termini.
3. **Il tuo oro:** valore totale grande, variazione del giorno, grafico con i periodi, elenco delle voci con il
   valore di ciascuna, pulsante «Aggiungi». Sempre visibile: «Chiedi una quotazione».
4. **Aggiungi o modifica voce:** scelta tra moneta (ricerca nel catalogo, con immagine), lingotto o altro; quantità;
   anteprima dei grammi fini e del valore.
5. **Avvisi:** soglia minima e massima, in euro o in percentuale; stato (attiva o scattata); permesso per le
   notifiche, con l'istruzione per riattivarle se l'utente le ha negate.
6. **Chiedi una quotazione:** il modulo del §6.5.
7. **Impostazioni:** backup (esporta e importa), notifiche, informativa e termini, «Esci», «Cancella account», versione.

Stile visivo coerente con sterlinaoro.it: colori e logo del sito, in una grafica pulita. I dettagli li decide chi
costruisce e li approva Enzo con le anteprime.

## 8. Privacy, testi legali e store

- **Titolare:** **KPM - Kolkis Precious Metals OÜ**, cioè PXL OÜ con la nuova ragione sociale (decisione del
  28/11: si pubblica come KPM, cambio in corso da parte di Alessio).
- **Informativa privacy dell'app** su iubenda. Deve coprire:
  - i dati trattati: l'email dell'account; un codice anonimo dell'installazione con codice push e soglie di prezzo,
    non collegati all'account (con il rischio residuo dei log del server); i dati delle richieste di quotazione;
  - le finalità e le basi giuridiche;
  - i fornitori: SiteGround (hosting, UE), Expo (notifiche), Apple e Google (store e notifiche), Zoho (CRM),
    il fornitore delle email;
  - Krysos come destinataria delle richieste;
  - conservazione e cancellazione;
  - cosa resta solo sul telefono.
  La voce sull'invio delle richieste a Krysos è già un punto aperto della N44.
- **Termini d'uso e avvertenza:**
  - il valore è una stima del solo oro fino, con prezzo ritardato;
  - non è un'offerta né una consulenza;
  - nessuna garanzia di continuità del servizio.
- **Schede degli store:**
  - Apple «App Privacy»: dati raccolti email e identificativi del dispositivo per le notifiche; nessun tracciamento;
  - Google «Sicurezza dei dati»: in più, la cancellazione con il relativo indirizzo web.
- **Testi della scheda negli store:** nome, sottotitolo, descrizione, parole chiave e screenshot. Li prepara Claude e
  li approva Enzo.
- **Avviso a Krysos:** arriveranno lead con fonte «App». Decide Enzo chi lo comunica.

## 9. Sicurezza

- Solo HTTPS, con HSTS sul sottodominio. Token e codici conservati come hash.
- Codici con scadenza a 10 minuti e al massimo 5 tentativi; limiti di frequenza su accesso, soglie e richieste.
- Il server non deve poter ricevere dati del portafoglio. Un test automatico verifica che nessuna richiesta
  dell'app, tranne quella di quotazione, contenga campi del portafoglio. La revisione del codice controlla lo stesso.
- **Separazione tra account e installazione.** Test automatici verificano tre cose:
  - gli endpoint dell'installazione rifiutano il token dell'account, e viceversa;
  - le tabelle `installations` e `thresholds` non hanno riferimenti a `users`;
  - i log applicativi delle chiamate dell'installazione non contengono id o email dell'account.
- Endpoint di prezzi, storico e catalogo solo con token. L'endpoint del catalogo su WordPress richiede la chiave
  condivisa.
- Configurazione con i segreti in un file `.env` fuori dalla cartella pubblica, copiata in 1Password.
- Backup del database del servizio: contiene email. Nell'informativa va scritto che la cancellazione arriva nelle
  copie di sicurezza al ciclo di rotazione.
- Dipendenze controllate (`composer audit`, `npm audit`). Archiviazione sul telefono verificata con la lista OWASP
  MASVS per lo storage.
- Prima della pubblicazione, una **revisione di sicurezza** indipendente del codice di app e servizio. *Scelta di
  Claude:* la fa un revisore diverso da chi scrive il codice, con le liste OWASP MASVS (app) e ASVS (servizio). È un
  passaggio obbligato prima di F5. Una revisione esterna a pagamento è facoltativa: se ne riparla prima del lancio,
  se i soci vogliono la spesa.

## 10. Ambienti, rilascio e prove

- **Repository:** `sterlinaoro-app` e `sterlinaoro-api`, in una cartella locale fuori da OneDrive, con una copia
  remota privata.
- **Ambienti:**
  - servizio di prova su `api-prova` collegato allo staging27; servizio di produzione su `api`, collegato al sito;
  - app «anteprima» per le prove interne (TestFlight e traccia interna di Google Play); app «produzione» per gli
    store.
- **Rilascio del servizio:** via SSH, con `composer install --no-dev`, migrazioni e cache della configurazione. Prima
  in prova, poi in produzione con l'ok di Enzo.
- **Account negli store**, intestati alla società:
  - Apple Developer Program come organizzazione (serve il numero D-U-N-S);
  - Google Play come organizzazione: evita l'obbligo, previsto per i nuovi account personali, di un test chiuso con
    almeno 12 tester per 14 giorni.
  - un account Expo, con EAS e le notifiche.
- **Prove automatiche:**
  - app: calcolo del valore, conversione e arrotondamento delle soglie, cifratura e decifratura, esportazione e
    importazione del backup, lettura del catalogo;
  - servizio: accesso con codice e limiti, controllo e scatto delle soglie, cancellazione a cascata, creazione del
    lead (con Zoho simulato), regola «nessun dato del portafoglio».
- **Prove manuali** su telefoni veri: notifiche con app chiusa, backup tra due telefoni, cancellazione dell'account,
  quotazione fino al lead nel CRM (lead di prova da cancellare poi, come nella N46).
  - **iPhone:** due a disposizione, quello appena comprato da Alessio e un iPhone 12 messo a disposizione da Mauro
    Garofalo. Bastano anche per la prova del backup da un telefono all'altro.
  - **Android:** i telefoni dei soci.
  - **Dipendenza:** per installare le versioni di prova sugli iPhone (TestFlight) serve l'account Apple Developer,
    che si apre a nome KPM dopo il cambio di ragione sociale. Fino ad allora:
    - su Android le versioni di prova si installano direttamente (APK di EAS), senza account Google;
    - su iPhone si può provare solo con Expo Go, senza notifiche push né funzioni native personalizzate.
    Se il cambio di nome tardasse, si valuta un'alternativa temporanea.
- **Prima della pubblicazione:**
  - testi legali e degli store approvati da Enzo;
  - revisione di sicurezza fatta;
  - accessibilità di base: testo ingrandito, etichette per VoiceOver e TalkBack;
  - pagina di presentazione pronta.

Fasi per il piano di lavoro:
- **F0** prerequisiti: decisioni del §11, account, correzione del catalogo, sottodominio;
- **F1** servizio sull'ambiente di prova;
- **F2** app;
- **F3** prove interne;
- **F4** testi legali, store e pagina;
- **F5** pubblicazione e controllo dei primi giorni.

## 11. Decisioni di Enzo del 28/11 e punti ancora aperti

**Deciso:**
1. **Soglie: strada A.** Soglie e codice push sono legati a un codice anonimo dell'installazione, senza legame con
   l'account, e gli avvisi arrivano solo con notifica push (§5.2, §6.1, §6.3, §9). Era il problema principale emerso
   dalla revisione: con soglie tonde, legate all'email, si sarebbero ricavati i grammi di ciascuno
   (20.000 ÷ 95,50 ≈ 209 g).
2. **Società negli store: KPM - Kolkis Precious Metals OÜ.** Si aspetta il cambio di ragione sociale, che sta
   seguendo Alessio. Lo sviluppo intanto va avanti (dipendenza per gli iPhone al §10).
3. **iPhone di prova:** due, quello di Alessio e l'iPhone 12 di Mauro Garofalo.
4. **Identificativo dell'app:** `it.sterlinaoro.app` (uguale per iPhone e Android).

5. **Nome dell'app** (ok di Enzo, 28/11). La sua prima proposta, «SterlinaOro - Il mio portafoglio oro», superava
   il limite di 30 caratteri degli store. Versione approvata:
   - **nome negli store:** «SterlinaOro – Portafoglio oro» (29 caratteri);
   - **sottotitolo dell'App Store e descrizione breve di Google Play:** «Il mio portafoglio oro»;
   - **sotto l'icona sul telefono:** «SterlinaOro».
6. **Copia remota del codice** (ok di Enzo, 28/11). Zoho non ha un servizio Git. Si usa un'**organizzazione GitHub
   aziendale**, con piano gratuito e repository privati, intestata a KPM. Enzo e Alessio ne sono proprietari, con la
   verifica in due passaggi obbligatoria.

**Ancora aperto (non blocca lo sviluppo):**
7. **Account negli store, prima di aprirli** (non blocca lo sviluppo), da decidere con Alessio:
   - chi si iscrive e impegna la società: Apple lo verifica, quindi Alessio come amministratore oppure Enzo con una
     delega scritta;
   - chi paga e con quale carta;
   - il numero D-U-N-S per Apple e Google, da chiedere a nome KPM appena il registro estone ha il nuovo nome;
   - indirizzo, telefono ed email del venditore, che gli store mostrano pubblicamente per le regole UE (DSA).
8. **Hosting di riserva.** Non serve una decisione adesso. Si decide con Alessio solo se la prova di F0 mostra che
   l'anti-bot di SiteGround blocca l'app e l'assistenza non risolve.

Nota fuori dall'app: i grafici di lungo periodo del sito (5 anni e «tutto») usano anche dati Stooq precedenti a
maggio 2022. La decisione su MetalPriceAPI non li riguarda. Il problema c'era già prima di questo progetto e
l'app non ne è toccata.

## 12. Lasciato a chi costruisce

- Librerie di dettaglio dentro lo stack scelto: navigazione, grafici, moduli, gestione dello stato.
- Schema esatto del database, nomi, struttura delle cartelle, strumenti di test, integrazione continua.
- Parametri di scrypt e dettagli del formato `.sopf`, rispettando il §6.6.
- Riduzione dei punti dello storico e durata delle cache.
- Grafica delle schermate, da far approvare a Enzo con anteprime.
