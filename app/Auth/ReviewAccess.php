<?php

namespace App\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Accesso dei revisori Apple/Google: attivo solo se sono impostati sia l'email sia l'hash bcrypt del codice fisso.
 * Se uno dei due e' vuoto l'email di revisione e' un'email qualsiasi. Non registra mai codice, hash o email.
 */
class ReviewAccess
{
    /**
     * Hash bcrypt (costo 12) di un valore qualsiasi, non un segreto: le verifiche delle email normali e quelle dei
     * revisori oltre il limite fanno comunque un controllo bcrypt, cosi i tempi non rivelano l'email dei revisori.
     */
    public const HASH_FISSO = '$2y$12$LPJt/u63jwsdxP6YkK43QOZpiWgXxhhsb9J2nIKDDBXUD.6Y25dNO';

    /** Chiave e finestra del limite di errori (globale, non per IP). */
    private const LIMIT_KEY = 'review-login';

    private const MAX_FAILURES = 5;

    private const DECAY_SECONDS = 900;

    /** Segnala che l'avviso dell'hash non valido e' gia stato registrato in questa finestra. */
    public const HASH_WARNING_KEY = 'review-hash-warning';

    public function isReviewEmail(string $normalizedEmail): bool
    {
        $reviewEmail = LoginCodeService::normalize(config('sterlinaoro.review_email'));
        $hash = config('sterlinaoro.review_code_hash');

        return $reviewEmail !== '' && is_string($hash) && $hash !== '' && hash_equals($reviewEmail, $normalizedEmail);
    }

    /** Controllo bcrypt contro l'hash fisso: il risultato non conta, serve solo a spendere lo stesso tempo. */
    public function controlloFinto(#[\SensitiveParameter] string $code): void
    {
        Hash::check($code, self::HASH_FISSO);
    }

    /**
     * Codice fisso dei revisori: confronto bcrypt con limite di 5 errori ogni 15 minuti.
     * Il tentativo si conta PRIMA del controllo (increment atomico): con richieste parallele nessuna ottiene una
     * prova in piu oltre il tetto, quindi mai piu di 5 Hash::check sull'hash vero per finestra. Anche i tentativi fatti
     * a limite raggiunto contano (e fanno il controllo finto); i successi si rimborsano.
     */
    public function verify(#[\SensitiveParameter] string $code): bool
    {
        $hash = (string) config('sterlinaoro.review_code_hash');

        // Hash non bcrypt (incollato male, argon, codice in chiaro): si rifiuta tutto, senza eccezioni con il codice nella traccia.
        if ((password_get_info($hash)['algoName'] ?? '') !== 'bcrypt') {
            // Un solo avviso per finestra: non a ogni richiesta (chiunque puo provocarlo con l'email dei revisori).
            if (Cache::add(self::HASH_WARNING_KEY, 1, self::DECAY_SECONDS)) {
                Log::warning('Accesso dei revisori: STO_REVIEW_CODE_HASH non è un hash bcrypt valido');
            }
            $this->controlloFinto($code);

            return false;
        }

        $tentativi = RateLimiter::increment(self::LIMIT_KEY, self::DECAY_SECONDS);

        if ($tentativi > self::MAX_FAILURES) {
            $this->controlloFinto($code);

            return false;
        }

        if (Hash::check($code, $hash)) {
            RateLimiter::decrement(self::LIMIT_KEY, self::DECAY_SECONDS);

            return true;
        }

        return false;
    }
}
