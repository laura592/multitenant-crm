<?php

namespace App\Mail;

use App\Models\IscrizioneNewsletter;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A chi si e' iscritto alla newsletter dal sito: il link che trasforma
 * l'iscrizione in un consenso vero.
 *
 * E' l'unica mail che parte prima di avere un consenso, ed e' consentito
 * proprio perche' serve a chiederlo: non contiene niente di promozionale, e
 * chi non ha chiesto niente la cestina senza che succeda nulla.
 */
class ConfermaIscrizioneNewsletterMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public IscrizioneNewsletter $iscrizione,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Conferma la tua iscrizione alla newsletter');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.conferma-iscrizione-newsletter',
            with: [
                'iscrizione' => $this->iscrizione,
                'url' => $this->url,
                'tenant' => $this->iscrizione->tenant,
            ],
        );
    }
}
