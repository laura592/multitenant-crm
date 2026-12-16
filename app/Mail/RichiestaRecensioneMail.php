<?php

namespace App\Mail;

use App\Models\Customer;
use App\Support\DisplayName;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * La richiesta di una recensione su Google a un cliente.
 *
 * Non e' una newsletter e non parte in automatico: la manda una persona,
 * una per volta, dalla scheda del cliente. Google vieta di incentivare le
 * recensioni e penalizza le raffiche, quindi la via lenta non e' una
 * limitazione tecnica, e' il modo giusto di farlo.
 */
class RichiestaRecensioneMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Customer $cliente,
        public ?string $customMessage = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::oggetto());
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.richiesta-recensione',
            with: [
                'cliente' => $this->cliente,
                'customMessage' => $this->customMessage,
                'urlRecensione' => self::url(),
            ],
        );
    }

    public static function oggetto(): string
    {
        return 'Come sta andando la macchina?';
    }

    /** Il link alla finestra delle stelle, da config/recensioni.php. */
    public static function url(): string
    {
        return (string) config('recensioni.url');
    }

    /**
     * Il testo che parte quando non se ne scrive uno a mano.
     *
     * Chiede prima come va, non la recensione: chi ha un problema risponde
     * e lo si risolve -- ed e' una recensione negativa evitata. Chi sta
     * bene trova il link sotto. Non promette niente in cambio, perche'
     * Google rimuove le recensioni incentivate (Laura, 16/12/2026).
     */
    public static function testoStandard(Customer $cliente): string
    {
        // "Ciao Hotel Cambridge Srl," non lo scriverebbe nessuno: il nome di
        // persona c'e' solo su 130 clienti su 2.224, quindi la forma normale
        // e' il buongiorno. Il tu resta dove c'e' un nome vero.
        $nome = DisplayName::titleCase(trim($cliente->first_name.' '.$cliente->last_name));
        $saluto = filled($nome) ? 'Ciao '.e($nome).',' : 'Buongiorno,';

        return implode('', [
            '<p>'.$saluto.'</p>',
            '<p>è passato un po\' di tempo da quando abbiamo messo in funzione la macchina da voi. ',
            'Volevamo solo sapere come sta andando: se c\'è qualcosa che non vi convince, ',
            'ditecelo pure, ci mettiamo le mani.</p>',
            '<p>Se invece siete contenti del lavoro, ci farebbe davvero comodo una vostra recensione. ',
            'Per chi come noi lavora su passaparola e zona, il giudizio di chi sta dietro al banco ',
            'vale più di qualsiasi pubblicità.</p>',
        ]);
    }
}
