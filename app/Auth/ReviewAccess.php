<?php

namespace App\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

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

    /** Accesso acceso solo se sono impostati sia l'email sia l'hash. */
    public function isEnabled(): bool
    {
        $hash = config('sterlinaoro.review_code_hash');

        return LoginCodeService::normalize(config('sterlinaoro.review_email')) !== '' && is_string($hash) && $hash !== '';
    }

    public function isReviewEmail(string $normalizedEmail): bool
    {
        return $this->isEnabled()
            && hash_equals(LoginCodeService::normalize(config('sterlinaoro.review_email')), $normalizedEmail);
    }

    /**
     * Controllo bcrypt di parita: il risultato non conta, serve solo a spendere lo stesso tempo di quello sull'hash vero.
     * Si fa solo con l'accesso acceso (spento non c'e' nulla da nascondere e ogni verifica costerebbe un bcrypt inutile) e
     * con il costo dell'hash vero, letto da password_get_info (se non e' bcrypt valido, costo 12 come HASH_FISSO).
     */
    public function controlloFinto(#[\SensitiveParameter] string $code): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        Hash::check($code, $this->hashDiParita());
    }

    private function hashDiParita(): string
    {
        $info = password_get_info((string) config('sterlinaoro.review_code_hash'));
        $costo = $info['algoName'] === 'bcrypt' ? (int) ($info['options']['cost'] ?? 12) : 12;

        if ($costo === 12) {
            return self::HASH_FISSO;
        }

        // Hash di un valore qualsiasi (non un segreto) al costo dell'hash vero, calcolato una volta e conservato.
        return Cache::rememberForever('review-hash-parita:'.$costo, fn () => password_hash('parita', PASSWORD_BCRYPT, ['cost' => $costo]));
    }

    /**
     * Codice fisso dei revisori: confronto bcrypt con limite di 5 errori ogni 15 minuti.
     * Il tentativo si conta PRIMA del controllo (add + increment atomico, mai riscritto): con richieste parallele nessuna ottiene una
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

        // Contatore atomico: add lo crea a 0, con la finestra di 15 minuti, solo se manca; increment lo incrementa sotto
        // lock (DatabaseStore: SELECT ... FOR UPDATE) e non lo riscrive mai. Non RateLimiter::increment: se add fallisce
        // perche' un'altra richiesta ha appena creato il contatore e increment restituisce 1, lo riscrive a 1 con put e
        // cancella gli incrementi paralleli (Laravel 13; produzione 16/12: 6 tentativi paralleli, contatore a 3).
        // increment false (contatore sparito tra add e increment): si rifiuta, come oltre il tetto.
        Cache::add(self::LIMIT_KEY, 0, self::DECAY_SECONDS);
        $tentativi = Cache::increment(self::LIMIT_KEY);

        if ($tentativi === false || $tentativi > self::MAX_FAILURES) {
            $this->controlloFinto($code);

            return false;
        }

        if (Hash::check($code, $hash)) {
            Cache::decrement(self::LIMIT_KEY);

            return true;
        }

        return false;
    }
}
