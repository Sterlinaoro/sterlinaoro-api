<?php

namespace App\Quotes;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class QuoteNotificationMail extends Mailable
{
    public function __construct(
        public array $request,
        public string $email,
        public ?string $leadId,
    ) {}

    public function envelope(): Envelope
    {
        $subject = '[SterlinaOro App] '
            .($this->leadId ? '' : '⚠️ LEAD NON IN ZOHO — ')
            .'Nuova richiesta — '.QuoteLeadBuilder::operation($this->request['tipo'])
            .' — '.$this->request['nome'].' '.$this->request['cognome'];

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.quote-notification', with: [
            'req' => $this->request,
            'email' => $this->email,
            'operation' => QuoteLeadBuilder::operation($this->request['tipo']),
            'items' => QuoteLeadBuilder::itemsLine($this->request['voci'] ?? []),
            'leadId' => $this->leadId,
        ]);
    }
}
