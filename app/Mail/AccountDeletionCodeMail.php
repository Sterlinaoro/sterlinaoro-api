<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email con il codice per la pagina di cancellazione dell'account (testi S-06 e S-07). */
class AccountDeletionCodeMail extends Mailable
{
    public function __construct(#[\SensitiveParameter] public string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Il tuo codice per cancellare l\'account SterlinaOro');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.account-deletion-code');
    }
}
