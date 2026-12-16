<?php

namespace App\Filament\Actions;

use App\Filament\Resources\LetturaCasettaResource;
use App\Mail\LetturaCasettaMail;
use App\Models\LetturaCasetta;
use App\Models\LetturaCasettaEmail;
use App\Support\Casette\RendicontoLetturaPdf;
use App\Support\OutsideLivewireRender;
use Closure;
use Filament\Actions\Action as PageAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action as TableAction;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;

/**
 * Il rendiconto della lettura all'amministrazione.
 *
 * Le foto arrivavano su WhatsApp, slegate dalla data e dalla casetta; qui
 * partono in un PDF solo, con la data della lettura in testa. Il
 * destinatario e' precompilato ma resta modificabile: le casette sono due
 * oggi, ma la lista di chi le fattura non e' scolpita.
 *
 * Vive qui e non piu' dentro EditLetturaCasetta perche' si manda da due
 * posti: dalla lettura aperta e dall'elenco. Dall'elenco e' la via corta —
 * le letture arrivano a gruppi e aprirle una per una per premere un bottone
 * era il passaggio che faceva saltare l'invio (quella del 02/12/2026 e'
 * rimasta ferma due settimane). La logica resta una sola: cambia il tipo di
 * Action, non quello che succede.
 */
class InviaRendicontoCasetta
{
    /** @param  Closure(): ?LetturaCasetta  $lettura */
    public static function perPagina(Closure $lettura): PageAction
    {
        return self::componi(PageAction::make('invia'), $lettura);
    }

    /**
     * In tabella il record arriva come argomento dell'azione, non da fuori:
     * la closure riceve la riga su cui si e' premuto.
     *
     * Sta dentro il menu a tre puntini insieme alle altre azioni di riga
     * (Laura, 16/12/2026): da fuori era un bottone in piu' su ogni riga in
     * una pagina gia' piena. Chi deve ancora mandare il rendiconto lo vede
     * lo stesso, perche' la voce resta grigia finche' e' partito.
     */
    public static function perTabella(): TableAction
    {
        $azione = TableAction::make('invia');

        return self::componi(
            $azione,
            fn (): ?LetturaCasetta => $azione->getRecord() instanceof LetturaCasetta
                ? $azione->getRecord()
                : null,
        );
    }

    /**
     * @template T of PageAction|TableAction
     *
     * @param  T  $azione
     * @param  Closure(): ?LetturaCasetta  $lettura
     * @return T
     */
    private static function componi(PageAction|TableAction $azione, Closure $lettura): PageAction|TableAction
    {
        return $azione
            ->label('Invia il rendiconto')
            ->icon('heroicon-o-paper-airplane')
            // Gia' partito una volta: il colore lo dice prima di aprire il
            // modale, cosi' dall'elenco si vede a colpo d'occhio quali
            // letture restano da mandare.
            ->color(fn () => self::giaInviato($lettura()) ? 'gray' : 'primary')
            ->modalWidth('4xl')
            ->modalHeading('Invia il rendiconto della lettura')
            ->modalSubmitActionLabel('Invia')
            ->form(self::modulo($lettura))
            ->action(fn (array $data) => self::invia($lettura(), $data));
    }

    /**
     * @param  Closure(): ?LetturaCasetta  $lettura
     * @return array<int, Forms\Components\Component>
     */
    private static function modulo(Closure $lettura): array
    {
        return [
            Forms\Components\Placeholder::make('riepilogo')
                ->hiddenLabel()
                ->content(fn (): HtmlString => self::riepilogo($lettura())),
            Forms\Components\TagsInput::make('destinatari')
                ->label('A')
                ->default([LetturaCasettaResource::DESTINATARIO_RENDICONTO])
                ->suggestions([LetturaCasettaResource::DESTINATARIO_RENDICONTO])
                ->splitKeys([',', ' ', 'Tab', 'Enter'])
                ->required()
                ->rules([fn () => self::regolaEmail()]),
            Forms\Components\TagsInput::make('cc')
                ->label('CC (opzionale)')
                ->splitKeys([',', ' ', 'Tab', 'Enter'])
                ->rules([fn () => self::regolaEmail()]),
            // Gia' scritto, non vuoto: il testo che parte si legge e si
            // corregge qui, invece di doverlo immaginare.
            Forms\Components\RichEditor::make('messaggio')
                ->label('Testo della mail (modificabile)')
                ->helperText('Questo testo parte davvero. Le differenze di periodo e il PDF si aggiungono da soli.')
                ->toolbarButtons(['bold', 'italic', 'bulletList', 'link', 'undo', 'redo'])
                ->live(debounce: 500)
                ->default(fn () => ($l = $lettura()) ? LetturaCasettaMail::testoStandard($l) : null),
            Forms\Components\Tabs::make('anteprime')
                ->tabs([
                    Forms\Components\Tabs\Tab::make('Come arriva la mail')
                        ->icon('heroicon-o-envelope')
                        ->schema([
                            Forms\Components\Placeholder::make('anteprima_email')
                                ->hiddenLabel()
                                ->content(fn (Forms\Get $get): HtmlString => self::anteprimaEmail($lettura(), $get('messaggio'))),
                        ]),
                    Forms\Components\Tabs\Tab::make('Il PDF allegato')
                        ->icon('heroicon-o-document-text')
                        ->schema([
                            Forms\Components\Placeholder::make('anteprima_pdf')
                                ->hiddenLabel()
                                ->content(fn (): HtmlString => ($l = $lettura())
                                    ? new HtmlString('<iframe src="'.e(route('letture-casette.rendiconto', $l))
                                        .'" style="width:100%;height:60vh;border:0;border-radius:0.5rem;background:#fff;"></iframe>')
                                    : new HtmlString('')),
                        ]),
                ]),
        ];
    }

    /**
     * La mail come la vedra' chi la riceve, testo compreso.
     *
     * Vedi App\Support\OutsideLivewireRender: il Placeholder e' reattivo
     * (->live() sull'editor), quindi questo render parte sempre mentre
     * Livewire sta ridisegnando il pannello -- senza il fix nel corpo
     * comparirebbero i commenti <!--[if BLOCK]><![endif]-->.
     */
    private static function anteprimaEmail(?LetturaCasetta $lettura, mixed $messaggio): HtmlString
    {
        if (! $lettura) {
            return new HtmlString('');
        }

        $html = OutsideLivewireRender::run(fn () => (new LetturaCasettaMail(
            $lettura,
            '',
            is_string($messaggio) ? $messaggio : null,
        ))->render());

        return new HtmlString(
            '<iframe srcdoc="'.e($html).'" style="width:100%;height:60vh;border:0;border-radius:0.5rem;background:#fff;"></iframe>'
        );
    }

    /** @param  array<string, mixed>  $data */
    private static function invia(?LetturaCasetta $lettura, array $data): void
    {
        if (! $lettura) {
            Notification::make()->title('Lettura non trovata')->danger()->send();

            return;
        }

        $destinatari = self::indirizzi($data['destinatari'] ?? []);
        $cc = self::indirizzi($data['cc'] ?? []);

        if ($destinatari === []) {
            Notification::make()->title('Nessun destinatario valido')->danger()->send();

            return;
        }

        // Vedi App\Support\OutsideLivewireRender: senza, il PDF e la parte
        // testo dell'email mostrano i commenti <!--[if BLOCK]><![endif]-->
        // che Livewire inietta attorno a ogni @if.
        $pdf = OutsideLivewireRender::run(fn () => RendicontoLetturaPdf::per($lettura));

        $email = $lettura->emails()->create([
            'user_id' => auth()->id(),
            'recipient_email' => implode(', ', $destinatari),
            'cc_email' => $cc ? implode(', ', $cc) : null,
            'subject' => RendicontoLetturaPdf::oggetto($lettura),
            'message' => $data['messaggio'] ?? null,
            'status' => 'sent',
        ]);

        try {
            OutsideLivewireRender::run(fn () => Mail::to($destinatari)
                ->cc($cc)
                ->send(new LetturaCasettaMail($lettura, $pdf->output(), $data['messaggio'] ?? null)));

            Notification::make()
                ->title('Rendiconto inviato')
                ->body(implode(', ', $destinatari))
                ->success()
                ->send();
        } catch (\Throwable $e) {
            $email->update(['status' => 'failed', 'error_message' => $e->getMessage()]);

            Notification::make()->title('Invio fallito')->body($e->getMessage())->danger()->send();
        }
    }

    /**
     * Che cosa sta per partire, detto prima di premere Invia: quante foto ci
     * sono davvero nel PDF e se e' gia' stato mandato una volta. Una lettura
     * senza foto si spedisce lo stesso, ma non di nascosto.
     */
    private static function riepilogo(?LetturaCasetta $lettura): HtmlString
    {
        if (! $lettura) {
            return new HtmlString('');
        }

        $quante = $lettura->quanteFoto();

        $righe = [
            'Lettura del <strong>'.e($lettura->data->format('d/m/Y')).'</strong>'
                .($lettura->machineUnit?->serial_number ? ' — casetta '.e($lettura->machineUnit->serial_number) : ''),
            $quante === 0
                ? '<span style="color:#b45309;">Nessuna foto: il PDF parte senza immagini.</span>'
                : $quante.' '.($quante === 1 ? 'foto allegata' : 'foto allegate').' nel PDF',
        ];

        // Riuscito e fallito vanno guardati separatamente. La riga nasce
        // 'sent' e diventa 'failed' solo se Mail::send solleva, ma resta
        // comunque la piu' recente: con un semplice ->first() un invio
        // fallito si leggeva come "Gia' inviato", e chi riapriva la lettura
        // il giorno dopo non mandava niente credendo fosse partita.
        /** @var LetturaCasettaEmail|null $riuscito */
        $riuscito = $lettura->emails()->where('status', 'sent')->first();
        /** @var LetturaCasettaEmail|null $fallito */
        $fallito = $lettura->emails()->where('status', 'failed')->first();

        if ($riuscito) {
            $righe[] = 'Già inviato il <strong>'.e($riuscito->created_at?->format('d/m/Y \a\l\l\e H:i') ?? '').'</strong> a '.e($riuscito->recipient_email);
        }

        if ($fallito && (! $riuscito || $fallito->created_at > $riuscito->created_at)) {
            $righe[] = '<span style="color:#b91c1c;">Ultimo tentativo <strong>FALLITO</strong> il '
                .e($fallito->created_at?->format('d/m/Y \a\l\l\e H:i') ?? '').' verso '.e($fallito->recipient_email)
                .(filled($fallito->error_message) ? ' — '.e(mb_substr($fallito->error_message, 0, 160)) : '').'</span>';
        }

        return new HtmlString(implode('<br>', $righe));
    }

    public static function giaInviato(?LetturaCasetta $lettura): bool
    {
        return $lettura !== null && $lettura->emails()->where('status', 'sent')->exists();
    }

    /**
     * Gli indirizzi scritti nel modale, ripuliti. TagsInput non valida nulla
     * da solo: la regola sotto avvisa, questa impedisce che una riga vuota o
     * un refuso finisca a Mail::to().
     *
     * @param  array<int, mixed>|string  $valori
     * @return array<int, string>
     */
    private static function indirizzi(array|string $valori): array
    {
        return collect((array) $valori)
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn (string $v) => filter_var($v, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    private static function regolaEmail(): Closure
    {
        return function (string $attribute, $value, Closure $fail) {
            foreach ((array) $value as $item) {
                if (! filter_var($item, FILTER_VALIDATE_EMAIL)) {
                    $fail("\"{$item}\" non e' un indirizzo email valido.");
                }
            }
        };
    }
}
