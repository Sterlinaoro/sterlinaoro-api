<?php

namespace App\Auth;

use App\Mail\LoginCodeMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Codici di accesso monouso a 6 cifre inviati per email. Nel database resta solo l'HMAC del codice.
 */
class LoginCodeService
{
    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    /** Unico punto di normalizzazione dell'email (trim + minuscolo). */
    public static function normalize(mixed $email): string
    {
        return mb_strtolower(trim(is_string($email) ? $email : ''));
    }

    /** Crea un nuovo codice (cancellando i precedenti) e lo invia per email. */
    public function issue(string $email): void
    {
        $email = self::normalize($email);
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
            Mail::to($email)->send(new LoginCodeMail($code));
        } catch (\Throwable $e) {
            // Non rivelare nulla al chiamante. Log fisso + classe: il messaggio puo contenere l'indirizzo.
            Log::error('Invio del codice di accesso non riuscito', ['exception' => get_class($e)]);
        }
    }

    /**
     * Controlla il codice. Un codice sbagliato incrementa i tentativi; dopo 5 errori il codice e' bloccato.
     * Con $consume = true un codice corretto viene cancellato.
     */
    public function verify(string $email, string $code, bool $consume = true): bool
    {
        $email = self::normalize($email);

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
        DB::table('login_codes')->where('email', self::normalize($email))->delete();
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
