<?php

namespace App\Auth;

use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginCodeMail;
use App\Support\ChiaveLimiter;
use App\Support\ContatoreOrario;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Codici di accesso monouso a 6 cifre inviati per email. Nel database resta solo l'HMAC del codice.
 */
class LoginCodeService
{
    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    /** Tetto cumulativo di codici sbagliati per email: raggiunto, niente nuovi codici fino alla fine della finestra. */
    public const MAX_FAILURES = 20;

    public const FAILURE_WINDOW_SECONDS = 86400;

    /** Scopo del codice: ognuno ha le sue righe e il suo tetto di errori (dalla pagina si blocca solo la pagina). */
    public const SCOPO_ACCESSO = 'accesso';

    public const SCOPO_CANCELLAZIONE = 'cancellazione';

    public function __construct(private ReviewAccess $review) {}

    /** Unico punto di normalizzazione dell'email (trim + minuscolo). */
    public static function normalize(mixed $email): string
    {
        return mb_strtolower(trim(is_string($email) ? $email : ''));
    }

    /** Identificativo casuale della richiesta di codice: il codice vale solo per chi lo presenta. */
    public static function nuovaRichiesta(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Tetto cumulativo di errori raggiunto per questa email e questo scopo. */
    public function isLocked(string $email, string $scopo): bool
    {
        return RateLimiter::attempts($this->failureKey(self::normalize($email), $scopo)) >= self::MAX_FAILURES;
    }

    private function failureKey(string $normalizedEmail, string $scopo): string
    {
        return ChiaveLimiter::per('verify-fail-'.$scopo, $normalizedEmail);
    }

    /**
     * Un errore in piu' nel tetto per email. La finestra parte dal primo errore e non si rinnova (add non riscrive).
     * Solo add + increment, atomico e mai riscritto: RateLimiter::hit (Laravel 13), all'inizio della finestra e con
     * richieste parallele, riscrive il contatore a 1 con put e perde gli errori arrivati nel frattempo (16/12).
     *
     * @return int|false errori nella finestra; false se il contatore scade proprio tra add e increment (errore non contato)
     */
    private function contaErrore(string $normalizedEmail, string $scopo): int|false
    {
        $chiave = $this->failureKey($normalizedEmail, $scopo);
        Cache::add($chiave, 0, self::FAILURE_WINDOW_SECONDS);

        return Cache::increment($chiave);
    }

    /** Evento di sicurezza: solo un HMAC troncato dell'email, mai email, codice o richiesta in chiaro. */
    private function logWarning(string $message, string $normalizedEmail, string $scopo, array $context = []): void
    {
        Log::warning($message, $context + ['scopo' => $scopo, 'email_hmac' => substr(ChiaveLimiter::per('log-email', $normalizedEmail), 0, 16)]);
    }

    /**
     * Crea un nuovo codice (cancellando i precedenti), legato a una richiesta, e lo invia per email. Restituisce la
     * richiesta in chiaro (data o generata): chi verifica deve presentarla. Con $forDeletion l'email e' quella della
     * pagina di cancellazione dell'account (stesso codice e stessa durata, oggetto e testo propri).
     * Con $inviaEmail = false la riga si crea come sempre (codice casuale compreso) ma non parte alcuna email: la pagina
     * di cancellazione lo usa per le email senza account, cosi tetto e lavoro sul database non rivelano se l'account esiste.
     * Email bloccate dal tetto: nessuna riga e nessuna email, ma si restituisce comunque una richiesta.
     * Revisori (R45): per l'accesso stesso percorso di un'email normale, riga e invio sincrono compresi (la casella e' nostra):
     * i tempi non rivelano l'email dei revisori. La riga scade da sola e verify accetta per loro solo il codice fisso.
     * Per la cancellazione l'email dei revisori non fa nulla (il lavoro e' gia in un job).
     */
    public function issue(string $email, bool $forDeletion = false, ?string $richiesta = null, bool $inviaEmail = true): string
    {
        $email = self::normalize($email);
        $richiesta ??= self::nuovaRichiesta();
        $scopo = $forDeletion ? self::SCOPO_CANCELLAZIONE : self::SCOPO_ACCESSO;

        if ($this->isLocked($email, $scopo) || ($forDeletion && $this->review->isReviewEmail($email))) {
            return $richiesta;
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($email, $code, $richiesta, $scopo) {
            // Si sostituiscono solo i codici del proprio scopo: la pagina non cancella un codice di accesso in corso.
            DB::table('login_codes')->where('email', $email)->where('scopo', $scopo)->delete();
            DB::table('login_codes')->insert([
                'email' => $email,
                'code_hash' => $this->hash($code),
                'richiesta_hash' => $this->hash($richiesta),
                'scopo' => $scopo,
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
                'attempts' => 0,
                'created_at' => now(),
            ]);
        });

        if (! $inviaEmail) {
            return $richiesta;
        }

        $this->deliver($email, $code, $forDeletion);

        return $richiesta;
    }

    /**
     * Punto in cui il codice viene davvero spedito, durante la richiesta. Oltre il tetto orario complessivo
     * (accesso e cancellazione insieme, revisori compresi: R41/R45) nessuna email e un solo avviso con i conteggi, mai email o codici.
     */
    public function deliver(string $email, #[\SensitiveParameter] string $code, bool $forDeletion): void
    {
        $email = self::normalize($email);
        $tetto = (int) config('sterlinaoro.code_mail_hourly_cap');

        [$inviati, $avvisa] = ContatoreOrario::incrementa('code-mail', $tetto);
        if ($inviati > $tetto) {
            if ($avvisa) {
                Log::warning('Tetto orario dei codici raggiunto', ['tetto' => $tetto]);
            }

            return;
        }

        try {
            Mail::to($email)->send($forDeletion ? new AccountDeletionCodeMail($code) : new LoginCodeMail($code));
        } catch (\Throwable $e) {
            // Non rivelare nulla al chiamante. Log fisso + classe: il messaggio puo contenere l'indirizzo.
            Log::error('Invio del codice di accesso non riuscito', ['exception' => get_class($e)]);
        }
    }

    /**
     * Controlla il codice presentato con la sua richiesta. Una richiesta sconosciuta non tocca alcun contatore (chi non
     * conosce la richiesta non puo bruciare il codice altrui). Un codice sbagliato incrementa i tentativi della riga
     * (dopo 5 errori il codice e' bloccato) e il tetto cumulativo dell'email; uno giusto azzera il tetto.
     * Con $consume = true un codice corretto viene cancellato.
     */
    public function verify(string $email, string $richiesta, string $scopo, #[\SensitiveParameter] string $code, bool $consume = true): bool
    {
        $email = self::normalize($email);

        if ($this->review->isReviewEmail($email)) {
            $giusto = $this->review->verify($code);
            $giusto || $this->contaCodiceSbagliato();

            return $giusto;
        }

        // Un controllo bcrypt anche per le email normali: i tempi non rivelano l'email dei revisori.
        $this->review->controlloFinto($code);

        if ($this->isLocked($email, $scopo)) {
            $this->logWarning('Verifica del codice non riuscita', $email, $scopo, ['motivo' => 'bloccato']);

            return false;
        }

        $row = $richiesta === '' ? null : DB::table('login_codes')
            ->where('email', $email)
            ->where('scopo', $scopo)
            ->where('richiesta_hash', $this->hash($richiesta))
            ->where('expires_at', '>', now())
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            $this->logWarning('Verifica del codice non riuscita', $email, $scopo, ['motivo' => 'richiesta']);

            return false;
        }

        // Ogni tentativo consuma atomicamente un posto (UPDATE ... WHERE attempts < max):
        // con richieste parallele il tetto di 5 non puo essere superato.
        $claimed = DB::table('login_codes')
            ->where('id', $row->id)
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->increment('attempts');

        // Posto perso (verifiche parallele sulla stessa richiesta): non e' un codice sbagliato, non conta nel tetto.
        if ($claimed === 0) {
            $this->logWarning('Verifica del codice non riuscita', $email, $scopo, ['motivo' => 'richiesta']);

            return false;
        }

        if (! hash_equals($row->code_hash, $this->hash($code))) {
            $this->logWarning('Verifica del codice non riuscita', $email, $scopo, ['motivo' => 'codice']);

            $this->contaCodiceSbagliato();

            if ($this->contaErrore($email, $scopo) === self::MAX_FAILURES) {
                $this->logWarning('Tetto di errori del codice raggiunto', $email, $scopo);
            }

            return false;
        }

        RateLimiter::clear($this->failureKey($email, $scopo));

        if ($consume) {
            $this->consume($email, $scopo);
        } else {
            // Controllo senza consumo (es. termini mancanti): il tentativo corretto non va contato.
            DB::table('login_codes')->where('id', $row->id)->where('attempts', '>', 0)->decrement('attempts');
        }

        return true;
    }

    public function consume(string $email, string $scopo): void
    {
        $email = self::normalize($email);

        if ($this->review->isReviewEmail($email)) {
            return;
        }

        DB::table('login_codes')->where('email', $email)->where('scopo', $scopo)->delete();
    }

    /**
     * Allarme (S19): codici sbagliati di tutti, accesso e cancellazione, in un'ora. Oltre la soglia un solo errore
     * all'ora, con il conteggio: un attacco distribuito su molte email e reti non fa scattare nessun altro limite.
     */
    private function contaCodiceSbagliato(): void
    {
        [$conteggio, $avvisa] = ContatoreOrario::incrementa('verify-fail', (int) config('sterlinaoro.verify_fail_alert'));

        if ($avvisa) {
            Log::error('Picco di codici sbagliati', ['conteggio' => $conteggio]);
        }
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
