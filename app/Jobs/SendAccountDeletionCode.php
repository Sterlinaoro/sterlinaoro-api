<?php

namespace App\Jobs;

use App\Auth\LoginCodeService;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Invia il codice per la pagina di cancellazione dell'account. Accodato per ogni email valida (registrata o no),
 * cosi la richiesta HTTP fa lo stesso lavoro nei due casi. Payload cifrato: contiene l'email. Non registra nulla.
 */
class SendAccountDeletionCode implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    /**
     * @param  string  $email  Email gia normalizzata.
     * @param  string  $richiesta  Richiesta salvata nella sessione della pagina: il codice vale solo con questa.
     */
    public function __construct(public string $email, public string $richiesta) {}

    public function handle(LoginCodeService $codes): void
    {
        if (User::where('email', $this->email)->exists()) {
            $codes->issue($this->email, forDeletion: true, richiesta: $this->richiesta);
        }
    }
}
