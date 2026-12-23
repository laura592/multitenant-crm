<?php

namespace App\Support\Noleggi;

use App\Mail\SollecitoNoleggioMail;
use App\Models\Customer;
use App\Models\Noleggio;
use App\Models\NoleggioEmail;
use App\Models\Tenant;
use Filament\Forms;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;

/**
 * Chiedere un si' o un no su un contratto di noleggio gia' mandato.
 *
 * Il gemello di App\Support\Preventivi\Solleciti, nato il 23/12/2026
 * perche' i preventivi avevano il sollecito e i noleggi no — e intanto sei
 * proposte erano ferme da ottobre per 314.593,24 EUR, fra cui una da
 * 137.563,20 e una da 94.260,60 che nessuno stava richiamando.
 *
 * Come li', la manda una persona premendo un pulsante: nessun automatismo
 * sollecita da solo.
 *
 * PIU' SEMPLICE DEI PREVENTIVI, per due motivi che vengono dai dati e non
 * dallo stile:
 *
 *  - niente trattativa aggregata. Un'offerta con sei alternative e' una
 *    telefonata sola e sei righe in tabella, e li' serviva un GROUP BY per
 *    non mentire sul valore in ballo. Un noleggio e' un contratto solo;
 *
 *  - niente pagina del cliente dove rispondere. Il noleggio non ce l'ha,
 *    quindi non c'e' un clientUrl da mandare ne' aperture da contare.
 */
class Solleciti
{
    /**
     * Quante volte si chiede, prima di smettere.
     *
     * Due, come sui preventivi (indicazione di Laura, 27/11/2026: "non
     * posso tormentarli per sempre"). Smettere non vuol dire chiudere: lo
     * stato resta "inviato", perche' un rifiuto non detto non si scrive in
     * bocca al cliente.
     */
    public const SOLLECITI_MASSIMI = 2;

    /**
     * Sotto questa soglia non si sollecita: una proposta di tre giorni fa
     * non e' un silenzio, e' un cliente che sta ancora valutando. Sette
     * giorni, come sui preventivi.
     */
    public const GIORNI_MINIMI = 7;

    /**
     * A chi scrivere: l'ultimo indirizzo che ha davvero ricevuto il
     * contratto, e in mancanza quello del cliente.
     *
     * Mai il pagante, come su preventivi e rapportini: la proposta e' di
     * chi l'ha chiesta, anche quando la fattura andra' a un altro.
     */
    public static function destinatario(Noleggio $noleggio): ?string
    {
        $ultimo = $noleggio->emails()
            ->where('status', 'sent')
            ->orderByDesc('created_at')
            ->value('recipient_email');

        if (is_string($ultimo) && $ultimo !== '') {
            return $ultimo;
        }

        $cliente = $noleggio->customer;

        return $cliente instanceof Customer ? $cliente->primaryEmail() : null;
    }

    /**
     * Chi riceve copia di ogni sollecito, oltre al CC scelto sul momento:
     * gli stessi destinatari fissi dell'invio del contratto (Impostazioni >
     * Notifiche, voce "Noleggi"). Senza, il sollecito sarebbe l'unica mail
     * che esce verso un cliente senza lasciare copia in ufficio, e chi
     * risponde al telefono il giorno dopo non saprebbe che gli abbiamo
     * scritto.
     *
     * @return array<int, string>
     */
    public static function inCopiaSempre(Noleggio $noleggio): array
    {
        $tenant = $noleggio->tenant;

        return $tenant instanceof Tenant ? $tenant->notificationRecipients('noleggio') : [];
    }

    /** Quante volte abbiamo gia' chiesto una risposta su questo contratto. */
    public static function quantiSolleciti(Noleggio $noleggio): int
    {
        return $noleggio->emails()
            ->where('tipo', NoleggioEmail::TIPO_SOLLECITO)
            ->where('status', 'sent')
            ->count();
    }

    /** Quando e' partito l'ultimo sollecito, se ne e' partito uno. */
    public static function ultimoSollecito(Noleggio $noleggio): ?string
    {
        return $noleggio->emails()
            ->where('tipo', NoleggioEmail::TIPO_SOLLECITO)
            ->where('status', 'sent')
            ->max('created_at');
    }

    /**
     * L'ultima volta che il cliente ha ricevuto il CONTRATTO (non il
     * sollecito): la data da citare al telefono, "come da nostra mail
     * del...".
     */
    public static function ultimoInvio(Noleggio $noleggio): ?string
    {
        return $noleggio->emails()
            ->where('status', 'sent')
            ->where('tipo', '!=', NoleggioEmail::TIPO_SOLLECITO)
            ->max('created_at');
    }

    /**
     * Il modulo d'invio: destinatario, copia, oggetto e testo.
     *
     * Niente spunta per l'allegato, al contrario dell'invio del contratto:
     * un sollecito non rimanda la proposta, chiede una risposta.
     *
     * @return array<int, Forms\Components\Component>
     */
    public static function formSchema(): array
    {
        return [
            Forms\Components\TextInput::make('recipient_email')
                ->label('Email destinatario')
                ->email()
                ->required()
                // Si precompila solo se e' davvero UN indirizzo: in
                // anagrafica alcuni clienti hanno due mail separate da ";"
                // o del testo libero nel primo campo, e il modulo si
                // apriva con un valore che la sua stessa validazione
                // rifiuta (vedi Preventivi\Solleciti).
                ->default(fn (?Noleggio $record) => $record ? self::unIndirizzo(self::destinatario($record)) : null)
                ->helperText(function (?Noleggio $record): ?string {
                    if (! $record instanceof Noleggio) {
                        return null;
                    }

                    $trovato = self::destinatario($record);

                    if ($trovato && ! self::unIndirizzo($trovato)) {
                        return 'In anagrafica c\'è scritto: '.$trovato;
                    }

                    $cliente = $record->customer;

                    if ($cliente instanceof Customer && $cliente->haSoloPec()) {
                        return 'In anagrafica c\'è solo la PEC ('.implode(', ', $cliente->emails ?? []).'): '
                            .'è la casella della fattura elettronica, un sollecito mandato lì non lo legge nessuno. '
                            .'Scrivi qui l\'indirizzo vero e aggiungilo anche in anagrafica, così la prossima volta c\'è già.';
                    }

                    return null;
                }),
            Forms\Components\TextInput::make('cc_email')
                ->label('CC (facoltativo)')
                ->email()
                ->helperText(fn (?Noleggio $record): ?string => $record && ($fissi = self::inCopiaSempre($record)) !== []
                    ? 'In copia anche: '.implode(', ', $fissi)
                    : null),
            Forms\Components\TextInput::make('subject')
                ->label('Oggetto')
                ->required()
                ->maxLength(255)
                ->default(fn (?Noleggio $record) => $record ? SollecitoNoleggioMail::oggettoPredefinito($record) : null),
            Forms\Components\RichEditor::make('custom_message')
                ->label('Testo')
                ->toolbarButtons(['bold', 'italic', 'bulletList', 'orderedList', 'link', 'undo', 'redo'])
                ->default(fn (?Noleggio $record) => $record ? SollecitoNoleggioMail::corpoPredefinito($record) : null),
        ];
    }

    /** L'indirizzo, se quello che c'e' scritto e' un indirizzo solo. */
    private static function unIndirizzo(?string $valore): ?string
    {
        $valore = trim((string) $valore);

        return $valore !== '' && filter_var($valore, FILTER_VALIDATE_EMAIL) ? $valore : null;
    }

    /**
     * Manda il sollecito e lo registra.
     *
     * NON tocca lo stato e NON riscrive le date del contratto, per la
     * stessa ragione dei preventivi: un sollecito che allunga da se' la
     * validita' rimetterebbe in piedi un prezzo che la mail, poche righe
     * sopra, ha appena dichiarato da riconfermare.
     *
     * @param  array<string, mixed>  $dati
     */
    public static function invia(Noleggio $noleggio, array $dati): void
    {
        // Si annota PRIMA di mandare, come sull'invio del contratto: una
        // mail partita e non registrata e' peggio di una registrata e non
        // partita, perche' la prima non la scopre nessuno.
        $email = $noleggio->emails()->create([
            'user_id' => Auth::id(),
            'tipo' => NoleggioEmail::TIPO_SOLLECITO,
            'recipient_email' => $dati['recipient_email'],
            'cc_email' => $dati['cc_email'] ?? null,
            'subject' => $dati['subject'],
            'message' => $dati['custom_message'] ?? null,
            'status' => 'sent',
        ]);

        try {
            Mail::to($dati['recipient_email'])
                ->cc(array_values(array_unique(array_filter([
                    $dati['cc_email'] ?? null,
                    ...self::inCopiaSempre($noleggio),
                ]))))
                ->send(new SollecitoNoleggioMail(
                    $noleggio,
                    $dati['custom_message'] ?? null,
                    $dati['subject'],
                ));

            Notification::make()
                ->title('Sollecito inviato')
                ->body('A '.$dati['recipient_email'].'.')
                ->success()
                ->send();
        } catch (\Throwable $e) {
            report($e);

            // Segnato come fallito: cosi' non conta fra i due solleciti
            // concessi, e il contratto resta nell'elenco da richiamare.
            $email->update(['status' => 'failed', 'error_message' => $e->getMessage()]);

            Notification::make()
                ->title('Invio fallito')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }
}
