<?php

namespace App\Mail;

use App\Models\ContrattoAssistenza;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Le due bozze di contratto mandate al cliente perche' ne scelga una.
 *
 * Partono sempre in coppia: il Full e l'Easy sono due prezzi per la stessa
 * macchina, e mandarne uno solo vuol dire aver scelto al posto del cliente
 * (Laura, 04/12/2026). Insieme possono viaggiare altri allegati — di solito
 * l'offerta caffe' — perche' al cliente arriva una mail sola, non tre.
 */
class ContrattoAssistenzaMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array{nome: string, contenuto: string}>  $allegati
     */
    public function __construct(
        public ContrattoAssistenza $contratto,
        public array $allegati,
        public ?string $customMessage = null,
        public ?string $linkFirma = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Contratti di assistenza Franke');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.contratto-assistenza',
            with: [
                'cliente' => $this->contratto->customer,
                'contratto' => $this->contratto,
                'customMessage' => $this->customMessage,
                'linkFirma' => $this->linkFirma,
            ],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return collect($this->allegati)
            ->map(fn (array $a) => Attachment::fromData(fn () => $a['contenuto'], $a['nome'])
                ->withMime('application/pdf'))
            ->all();
    }
}
