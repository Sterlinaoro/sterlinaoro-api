<?php

namespace App\Jobs;

use App\Auth\LoginCodeService;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Invia il codice di accesso dopo la risposta HTTP (`dispatchAfterResponse`, niente coda: il codice non finisce in
 * alcuna tabella). Si invia per ogni richiesta valida, anche per l'email dei revisori, per cui non parte nulla:
 * cosi la risposta ha gli stessi tempi e lo stesso percorso nei due casi. Non registra nulla.
 */
class SendLoginCode
{
    use Dispatchable;

    /**
     * @param  string  $email  Email gia normalizzata.
     */
    public function __construct(public string $email, #[\SensitiveParameter] public string $code) {}

    public function handle(LoginCodeService $codes): void
    {
        $codes->deliver($this->email, $this->code, forDeletion: false);
    }
}
