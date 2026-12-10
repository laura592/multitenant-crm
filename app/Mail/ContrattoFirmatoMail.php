<?php

namespace App\Mail;

use App\Models\ContrattoAssistenza;
use App\Support\Assistenza\ContrattoAssistenzaPdf;
use App\Support\DisplayName;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * Il contratto di assistenza appena firmato online, con la copia firmata in
 * allegato: al cliente, che deve averne una, e all'ufficio, che lo archivia.
 */
class ContrattoFirmatoMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ContrattoAssistenza $contratto,
        public string $pdf,
        public bool $perUfficio = false,
    ) {}

    public function envelope(): Envelope
    {
        $cliente = DisplayName::titleCase($this->contratto->customer?->company_name) ?: 'Cliente';

        return new Envelope(subject: $this->perUfficio
            ? 'Contratto '.$this->contratto->nome().' firmato online: '.$cliente
            : 'Il suo contratto '.$this->contratto->nome().' firmato');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.contratto-firmato',
            with: [
                'contratto' => $this->contratto,
                'cliente' => $this->contratto->customer,
                'perUfficio' => $this->perUfficio,
            ],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        $nome = Str::replaceLast('.pdf', '-firmato.pdf', ContrattoAssistenzaPdf::nomeFile($this->contratto, (string) $this->contratto->tipo));

        return [Attachment::fromData(fn () => $this->pdf, $nome)->withMime('application/pdf')];
    }
}
