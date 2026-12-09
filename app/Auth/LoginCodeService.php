<?php

namespace App\Auth;

use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginCodeMail;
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

    /** Accesso dei revisori degli store: chiave e finestra del limite di errori (globale, non per IP). */
    private const REVIEW_LIMIT_KEY = 'review-login';

    private const REVIEW_MAX_FAILURES = 5;

    private const REVIEW_DECAY_SECONDS = 900;

    /** Unico punto di normalizzazione dell'email (trim + minuscolo). */
    public static function normalize(mixed $email): string
    {
        return mb_strtolower(trim(is_string($email) ? $email : ''));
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
     * Crea un nuovo codice (cancellando i precedenti) e lo invia per email. Con $forDeletion l'email e' quella della
     * pagina di cancellazione dell'account (stesso codice e stessa durata, oggetto e testo propri).
     */
    public function issue(string $email, bool $forDeletion = false): void
    {
        $email = self::normalize($email);

        // Revisori: nessun codice, nessuna email, nessuna riga in login_codes.
        if ($this->isReviewEmail($email)) {
            return;
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($email, $code) {
            DB::table('login_codes')->where('email', $email)->delete();
            DB::table('login_codes')->insert([
                'email' => $email,
                'code_hash' => $this->hash($code),
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
                'attempts' => 0,
                'created_at' => now(),
            ]);
        });

        try {
            Mail::to($email)->send($forDeletion ? new AccountDeletionCodeMail($code) : new LoginCodeMail($code));
        } catch (\Throwable $e) {
            // Non rivelare nulla al chiamante. Log fisso + classe: il messaggio puo contenere l'indirizzo.
            Log::error('Invio del codice di accesso non riuscito', ['exception' => get_class($e)]);
        }
    }

    /**
     * Controlla il codice. Un codice sbagliato incrementa i tentativi; dopo 5 errori il codice e' bloccato.
     * Con $consume = true un codice corretto viene cancellato.
     */
    public function verify(string $email, #[\SensitiveParameter] string $code, bool $consume = true): bool
    {
        $email = self::normalize($email);

        if ($this->isReviewEmail($email)) {
            return $this->verifyReviewCode($code);
        }

        $row = DB::table('login_codes')
            ->where('email', $email)
            ->where('expires_at', '>', now())
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            return false;
        }

        // Ogni tentativo consuma atomicamente un posto (UPDATE ... WHERE attempts < max):
        // con richieste parallele il tetto di 5 non puo essere superato.
        $claimed = DB::table('login_codes')
            ->where('id', $row->id)
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->increment('attempts');

        if ($claimed === 0 || ! hash_equals($row->code_hash, $this->hash($code))) {
            return false;
        }

        if ($consume) {
            $this->consume($email);
        } else {
            // Controllo senza consumo (es. termini mancanti): il tentativo corretto non va contato.
            DB::table('login_codes')->where('id', $row->id)->where('attempts', '>', 0)->decrement('attempts');
        }

        return true;
    }

    public function consume(string $email): void
    {
        $email = self::normalize($email);

        if ($this->isReviewEmail($email)) {
            return;
        }

        DB::table('login_codes')->where('email', $email)->delete();
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
