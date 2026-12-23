<?php

namespace App\Mail;

use App\Models\Customer;
use App\Models\Noleggio;
use App\Models\NoleggioEmail;
use App\Support\DisplayName;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * La mail che chiede un si' o un no su un contratto di noleggio gia'
 * mandato. Il gemello di SollecitoPreventivoMail, con una differenza che
 * cambia il testo.
 *
 * NIENTE PULSANTI DI RISCONTRO. Il sollecito di un preventivo porta a una
 * pagina dove il cliente risponde con un clic — accetto, non mi interessa,
 * richiamatemi. Il noleggio quella pagina non ce l'ha (vedi
 * NoleggioResource::inviaFormSchema, dove il PDF parte acceso proprio per
 * questo): l'unico modo in cui il contratto gli e' arrivato e' l'allegato
 * della mail di allora. Quindi qui si chiede una risposta e basta, e si
 * ricorda che il contratto va restituito firmato.
 *
 * NESSUN ALLEGATO, come sui preventivi: ri-allegare il PDF dice "guarda di
 * nuovo", mentre qui si chiede di decidere. Chi l'ha perso lo richiede, e
 * glielo si rimanda con l'invio normale.
 *
 * La manda una persona premendo un pulsante: nessun automatismo sollecita
 * da solo.
 */
class SollecitoNoleggioMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Noleggio $noleggio,
        public ?string $customMessage = null,
        public ?string $subjectText = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectText ?: self::oggettoPredefinito($this->noleggio));
    }

    /**
     * "Promemoria", non una domanda: stessa scelta dei preventivi (Laura,
     * 27/11/2026). Un promemoria ricorda una cosa nostra, mentre la domanda
     * nell'oggetto chiede al cliente di giustificarsi.
     */
    public static function oggettoPredefinito(Noleggio $noleggio): string
    {
        return 'Promemoria noleggio'.($noleggio->number ? ' '.$noleggio->number : '');
    }

    /**
     * Il testo gia' pronto nella finestra d'invio, da modificare prima di
     * mandare. Ricalca quello dei preventivi, che l'ha scritto Laura: e' la
     * lingua con cui l'azienda parla ai suoi clienti, e la mail la firma
     * lei.
     *
     * La chiusura ("La ringraziamo... Cordiali saluti") NON sta qui: e'
     * prestampata nel template, dopo il testo. Dentro il testo modificabile
     * si saluterebbe prima di aver chiesto.
     */
    public static function corpoPredefinito(Noleggio $noleggio): string
    {
        $inviato = $noleggio->emails
            ->where('status', 'sent')
            ->where('tipo', '!=', NoleggioEmail::TIPO_SOLLECITO)
            ->max('created_at');

        $quando = $inviato
            ? Carbon::parse($inviato)->locale('it')->isoFormat('D MMMM')
            : null;

        // Su un contratto a erogazione il canone non esiste: scriverlo qui
        // era meta' dell'equivoco di Stalon, contratto a 0,50 a battuta e
        // mail che parlava di canone (vedi NoleggioResource::testoEmail).
        $quanto = filled($noleggio->prezzo_battuta)
            ? ', con corrispettivo di € '.number_format((float) $noleggio->prezzo_battuta, 2, ',', '.').' a erogazione'
            : (filled($noleggio->canone)
                ? ', con canone di € '.number_format((float) $noleggio->canone, 2, ',', '.').' al mese'
                : '');

        $numero = $noleggio->number ? ' '.$noleggio->number : '';

        return '<p>Buongiorno,</p>'
            .'<p>'.($quando ? "lo scorso {$quando} Le abbiamo inviato " : 'Le abbiamo inviato ')
            ."la nostra proposta di noleggio operativo{$numero}{$quanto}.</p>"
            .'<p>Volevamo sapere se ha avuto modo di valutarla e se può essere ancora di suo interesse.</p>'
            .'<p>Qualunque sia la sua decisione, ci farebbe piacere ricevere un suo riscontro, '
            .'così da sapere se proseguire o se, per il momento, possiamo archiviare la proposta.</p>'
            .'<p>Se le condizioni sono di suo gradimento, è sufficiente restituirci il contratto '
            .'firmato per accettazione.</p>';
    }

    /**
     * Il testo si chiama 'testo' e non 'customMessage', e NON e' un
     * capriccio di nomi.
     *
     * Laravel costruisce i dati della vista partendo da with() e poi ci
     * scrive sopra TUTTE le proprieta' pubbliche del Mailable
     * (Mailable::buildViewData). Con una proprieta' pubblica di nome
     * $customMessage, il valore calcolato qui veniva puntualmente
     * sovrascritto dal null del costruttore: la mail usciva con il riquadro
     * del testo vuoto — intestazione, saluti e firma, e in mezzo niente.
     * Visto in anteprima il 23/12/2026 prima che partisse a qualcuno.
     *
     * Un nome che nessuna proprieta' pubblica porta non puo' essere
     * sovrascritto da niente.
     */
    /**
     * Come si chiama il cliente nell'intestazione.
     *
     * instanceof e non un ?->: la relazione customer() non porta il tipo, e
     * senza il controllo l'analisi statica non sa che quel Model ha una
     * ragione sociale.
     */
    private static function nomeCliente(Noleggio $noleggio): ?string
    {
        $cliente = $noleggio->customer;

        if (! $cliente instanceof Customer) {
            return null;
        }

        return DisplayName::titleCase($cliente->company_name)
            ?: DisplayName::titleCase($cliente->full_name);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.sollecito-noleggio',
            with: [
                'noleggio' => $this->noleggio,
                'testo' => $this->customMessage ?: self::corpoPredefinito($this->noleggio),
                'tenant' => $this->noleggio->tenant,
                'nomeCliente' => self::nomeCliente($this->noleggio),
            ],
        );
    }
}
