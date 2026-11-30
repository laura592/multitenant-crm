<?php

namespace App\Mail;

use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "Un lavoro automatico non funziona": quale, da quando, e perche'.
 *
 * Diversa da GestionaleSyncFailedMail, che parla di un solo lavoro
 * (gestionale:sync) e di una sola causa (Eureka irraggiungibile): questa
 * copre qualunque comando dello scheduler e arriva una volta per guasto,
 * non una per giro — vedi ControllaLavoriNotturni per le regole.
 *
 * L'oggetto porta il numero e il nome del primo lavoro: una mail intitolata
 * "Avviso di sistema" si apre domani, una intitolata "Partite aperte" si
 * apre adesso.
 */
class LavoriNotturniFallitiMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array{comando: string, etichetta: string, da: Carbon, ultimo: Carbon, quanti: int, motivo: ?string, segnalato: ?Carbon}>  $guasti
     */
    public function __construct(
        public Tenant $tenant,
        public array $guasti,
    ) {}

    public function envelope(): Envelope
    {
        $primo = $this->guasti[0]['etichetta'] ?? 'lavoro automatico';
        $altri = count($this->guasti) - 1;

        return new Envelope(
            subject: $altri > 0
                ? "Lavori automatici fermi: {$primo} e altri {$altri}"
                : "Lavoro automatico fermo: {$primo}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.lavori-notturni-falliti',
            with: [
                'tenant' => $this->tenant,
                'guasti' => $this->guasti,
            ],
        );
    }
}
