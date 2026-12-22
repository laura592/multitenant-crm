<?php

namespace App\Mail;

use App\Models\Customer;
use App\Models\Tenant;
use App\Support\DisplayName;
use App\Support\NomeMacchina;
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
     * Parole di Laura, 22/12/2026: non si entra chiedendo la recensione, si
     * entra chiedendo come va. Chi ha un problema risponde e lo si risolve
     * -- ed e' una recensione negativa evitata. Chi sta bene trova il link
     * sotto. Non si promette niente in cambio, perche' Google rimuove le
     * recensioni incentivate.
     *
     * La chiusura ("Grazie ancora per aver scelto...") NON sta qui: la
     * mette il template dopo il pulsante, altrimenti i saluti escono due
     * volte, prima e dopo le stelle.
     */
    public static function testoStandard(Customer $cliente): string
    {
        // "Ciao Hotel Cambridge Srl," non lo scriverebbe nessuno: il nome di
        // persona c'e' solo su 130 clienti su 2.224, quindi la forma normale
        // e' il buongiorno. Il tu resta dove c'e' un nome vero.
        $nome = DisplayName::titleCase(trim($cliente->first_name.' '.$cliente->last_name));
        $saluto = filled($nome) ? 'Ciao '.e($nome).',' : 'Buongiorno,';
        // instanceof e non un ?->: la relazione tenant() arriva dal trait e
        // non porta il tipo, quindi l'analisi statica non sa che quel Model
        // ha un nome (stessa ragione di Solleciti::inCopiaSempre()).
        $tenant = $cliente->tenant;
        $azienda = e($tenant instanceof Tenant ? $tenant->name : (string) config('app.name'));

        // "la vostra Franke A600FM" invece di "la macchina", quando il CRM sa
        // di quale si tratta: il cliente capisce al volo di cosa si parla, e
        // si vede che non e' una circolare mandata a tutti. Chi ha tre o piu'
        // macchine resta sul generico, elencarle in mezzo a una frase non si
        // legge (Laura, 22/12/2026).
        $macchina = NomeMacchina::perIlCliente($cliente);
        $installata = $macchina !== null ? e($macchina) : 'la macchina';
        $soggetto = $macchina !== null && str_starts_with($macchina, 'le ')
            ? 'le macchine stiano rispondendo'
            : 'la macchina stia rispondendo';

        return implode('', [
            '<p>'.$saluto.'</p>',
            '<p>è passato un po\' di tempo da quando abbiamo installato '.$installata.' e ci fa piacere ',
            'risentirvi per sapere come sta andando e se vi state trovando bene!</p>',
            '<p>Speriamo che '.$soggetto.' alle vostre esigenze e che il nostro servizio ',
            'sia stato all\'altezza delle vostre aspettative.</p>',
            '<p>Se siete soddisfatti della vostra esperienza con '.$azienda.', ci farebbe davvero piacere ',
            'se voleste dedicarci qualche minuto per lasciare una recensione.</p>',
            '<p>Il vostro riscontro è per noi molto prezioso e rappresenta una bella soddisfazione per ',
            'tutto il lavoro che facciamo ogni giorno.</p>',
        ]);
    }
}
