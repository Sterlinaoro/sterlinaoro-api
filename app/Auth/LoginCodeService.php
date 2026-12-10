<?php

namespace App\Auth;

use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginCodeMail;
use App\Support\ChiaveLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

    /** Accesso dei revisori degli store: chiave e finestra del limite di errori (globale, non per IP). */
    private const REVIEW_LIMIT_KEY = 'review-login';

    private const REVIEW_MAX_FAILURES = 5;

    private const REVIEW_DECAY_SECONDS = 900;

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

    /** Evento di sicurezza: solo un HMAC troncato dell'email, mai email, codice o richiesta in chiaro. */
    private function logWarning(string $message, string $normalizedEmail, string $scopo, array $context = []): void
    {
        Log::warning($message, $context + ['scopo' => $scopo, 'email_hmac' => substr(ChiaveLimiter::per('log-email', $normalizedEmail), 0, 16)]);
    }

    /**
     * Accesso dei revisori Apple/Google: attivo solo se sono impostati sia l'email sia l'hash bcrypt del codice fisso.
     * Se uno dei due e' vuoto l'email di revisione e' un'email qualsiasi.
     */
    private function isReviewEmail(string $normalizedEmail): bool
    {
        $reviewEmail = self::normalize(config('sterlinaoro.review_email'));
        $hash = config('sterlinaoro.review_code_hash');

        return $reviewEmail !== '' && is_string($hash) && $hash !== '' && hash_equals($reviewEmail, $normalizedEmail);
    }

    /**
     * Codice fisso dei revisori: confronto bcrypt con limite agli errori. Non registra mai codice, hash o email.
     * Il tentativo si conta PRIMA del controllo (increment atomico): con richieste parallele nessuna ottiene una
     * prova in piu oltre il tetto. Anche i tentativi fatti a limite raggiunto contano; i successi si rimborsano.
     */
    private function verifyReviewCode(#[\SensitiveParameter] string $code): bool
    {
        $hash = (string) config('sterlinaoro.review_code_hash');

        // Hash non bcrypt (incollato male, argon, codice in chiaro): si rifiuta tutto, senza eccezioni con il codice nella traccia.
        if ((password_get_info($hash)['algoName'] ?? '') !== 'bcrypt') {
            Log::warning('Accesso dei revisori: STO_REVIEW_CODE_HASH non è un hash bcrypt valido');

            return false;
        }

        $tentativi = RateLimiter::increment(self::REVIEW_LIMIT_KEY, self::REVIEW_DECAY_SECONDS);

        if ($tentativi > self::REVIEW_MAX_FAILURES) {
            return false;
        }

        if (Hash::check($code, $hash)) {
            RateLimiter::decrement(self::REVIEW_LIMIT_KEY, self::REVIEW_DECAY_SECONDS);

            return true;
        }

        return false;
    }

    /**
     * Crea un nuovo codice (cancellando i precedenti), legato a una richiesta, e lo invia per email. Restituisce la
     * richiesta in chiaro (data o generata): chi verifica deve presentarla. Con $forDeletion l'email e' quella della
     * pagina di cancellazione dell'account (stesso codice e stessa durata, oggetto e testo propri).
     * Con $inviaEmail = false la riga si crea come sempre (codice casuale compreso) ma non parte alcuna email: la pagina
     * di cancellazione lo usa per le email senza account, cosi tetto e lavoro sul database non rivelano se l'account esiste.
     * Revisori ed email bloccate dal tetto: nessuna riga e nessuna email, ma si restituisce comunque una richiesta.
     */
    public function issue(string $email, bool $forDeletion = false, ?string $richiesta = null, bool $inviaEmail = true): string
    {
        $email = self::normalize($email);
        $richiesta ??= self::nuovaRichiesta();
        $scopo = $forDeletion ? self::SCOPO_CANCELLAZIONE : self::SCOPO_ACCESSO;

        if ($this->isReviewEmail($email) || $this->isLocked($email, $scopo)) {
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

        try {
            Mail::to($email)->send($forDeletion ? new AccountDeletionCodeMail($code) : new LoginCodeMail($code));
        } catch (\Throwable $e) {
            // Non rivelare nulla al chiamante. Log fisso + classe: il messaggio puo contenere l'indirizzo.
            Log::error('Invio del codice di accesso non riuscito', ['exception' => get_class($e)]);
        }

        return $richiesta;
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

        if ($this->isReviewEmail($email)) {
            return $this->verifyReviewCode($code);
        }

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

            // La finestra parte dal primo errore (RateLimiter::hit non la rinnova).
            if (RateLimiter::hit($this->failureKey($email, $scopo), self::FAILURE_WINDOW_SECONDS) === self::MAX_FAILURES) {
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

        if ($this->isReviewEmail($email)) {
            return;
        }

        DB::table('login_codes')->where('email', $email)->where('scopo', $scopo)->delete();
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
