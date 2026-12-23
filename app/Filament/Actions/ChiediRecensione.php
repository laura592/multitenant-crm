<?php

namespace App\Filament\Actions;

use App\Mail\RichiestaRecensioneMail;
use App\Models\Customer;
use App\Models\RichiestaRecensioneEmail;
use App\Support\OutsideLivewireRender;
use Closure;
use Filament\Actions\Action as PageAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action as TableAction;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;

/**
 * Chiede a un cliente una recensione su Google.
 *
 * Si manda a mano, uno per volta, e non c'e' nessun automatismo dietro: e'
 * una scelta, non un limite. Google rimuove le recensioni incentivate e
 * insospettisce di fronte alle raffiche, quindi venti richieste in tre
 * giorni dopo anni di silenzio fanno danno invece che bene. Qui si decide
 * cliente per cliente, guardando se il lavoro e' andato bene davvero.
 *
 * Il destinatario e' precompilato con la prima email dell'anagrafica ma
 * resta modificabile: in albergo l'indirizzo generale lo legge chi sta in
 * reception, e la recensione la lascia chi sta al banco.
 *
 * Perche' sul cliente e non sul preventivo: la recensione e' una per
 * cliente. L'Hotel Vidi Miramare ha quattro preventivi accettati e deve
 * ricevere una mail sola. In piu' le macchine Franke installate prima che
 * il CRM partisse un preventivo non ce l'hanno proprio -- 33 clienti su 35
 * (Laura, 16/12/2026).
 */
class ChiediRecensione
{
    /** @param  Closure(): ?Customer  $cliente */
    public static function perPagina(Closure $cliente): PageAction
    {
        return self::componi(PageAction::make('chiedi_recensione'), $cliente);
    }

    /** In tabella il record arriva come argomento dell'azione, non da fuori. */
    public static function perTabella(): TableAction
    {
        $azione = TableAction::make('chiedi_recensione');

        return self::componi(
            $azione,
            fn (): ?Customer => $azione->getRecord() instanceof Customer
                ? $azione->getRecord()
                : null,
        );
    }

    /**
     * @template T of PageAction|TableAction
     *
     * @param  T  $azione
     * @param  Closure(): ?Customer  $cliente
     * @return T
     */
    private static function componi(PageAction|TableAction $azione, Closure $cliente): PageAction|TableAction
    {
        return $azione
            ->label('Chiedi la recensione')
            ->icon('heroicon-o-star')
            // Gia' chiesta: il colore lo dice prima di aprire il modale.
            ->color(fn () => self::giaChiesta($cliente()) ? 'gray' : 'warning')
            // Senza un indirizzo non si manda niente: meglio non mostrarla
            // affatto che far aprire un modale vuoto.
            ->visible(fn () => filled(self::tutteLeEmail($cliente())))
            ->modalWidth('4xl')
            ->modalHeading('Chiedi una recensione su Google')
            ->modalSubmitActionLabel('Manda la richiesta')
            ->form(self::modulo($cliente))
            ->action(fn (array $data) => self::invia($cliente(), $data));
    }

    /**
     * @param  Closure(): ?Customer  $cliente
     * @return array<int, Forms\Components\Component>
     */
    private static function modulo(Closure $cliente): array
    {
        return [
            Forms\Components\Placeholder::make('riepilogo')
                ->hiddenLabel()
                ->content(fn (): HtmlString => self::riepilogo($cliente())),
            Forms\Components\TagsInput::make('destinatari')
                ->label('A')
                ->default(fn () => self::emailCliente($cliente()))
                ->suggestions(fn () => self::tutteLeEmail($cliente()))
                ->splitKeys([',', ' ', 'Tab', 'Enter'])
                ->required()
                ->rules([fn () => self::regolaEmail()]),
            Forms\Components\TagsInput::make('cc')
                ->label('CC (opzionale)')
                ->splitKeys([',', ' ', 'Tab', 'Enter'])
                ->rules([fn () => self::regolaEmail()]),
            Forms\Components\RichEditor::make('messaggio')
                ->label('Testo della mail (modificabile)')
                ->helperText('Questo testo parte davvero. Il pulsante con il link a Google si aggiunge da solo: non serve scriverlo.')
                ->toolbarButtons(['bold', 'italic', 'bulletList', 'link', 'undo', 'redo'])
                ->live(debounce: 500)
                ->default(fn () => ($c = $cliente()) ? RichiestaRecensioneMail::testoStandard($c) : null),
            Forms\Components\Placeholder::make('promemoria')
                ->hiddenLabel()
                ->content(new HtmlString(
                    '<div style="background:#fffbeb;border-left:3px solid #f59e0b;padding:10px 12px;font-size:12px;line-height:1.6;color:#78350f;">'
                    .'<strong>Tre cose da non fare.</strong> Non offrire sconti o omaggi in cambio: Google rimuove le '
                    .'recensioni incentivate. Non chiederla solo a chi sai già che è contento. Non mandarne tante '
                    .'in pochi giorni: poche per volta, in continuo.</div>'
                )),
            Forms\Components\Tabs::make('anteprime')
                ->tabs([
                    Forms\Components\Tabs\Tab::make('Come arriva la mail')
                        ->icon('heroicon-o-envelope')
                        ->schema([
                            Forms\Components\Placeholder::make('anteprima_email')
                                ->hiddenLabel()
                                ->content(fn (Forms\Get $get): HtmlString => self::anteprimaEmail($cliente(), $get('messaggio'))),
                        ]),
                ]),
        ];
    }

    /**
     * La mail come la vedra' chi la riceve, testo compreso.
     *
     * Vedi App\Support\OutsideLivewireRender: il Placeholder e' reattivo
     * (->live() sull'editor), quindi questo render parte mentre Livewire
     * sta ridisegnando il pannello.
     */
    private static function anteprimaEmail(?Customer $cliente, mixed $messaggio): HtmlString
    {
        if (! $cliente) {
            return new HtmlString('');
        }

        $html = OutsideLivewireRender::run(fn () => (new RichiestaRecensioneMail(
            $cliente,
            is_string($messaggio) ? $messaggio : null,
        ))->render());

        return new HtmlString(
            '<iframe srcdoc="'.e($html).'" style="width:100%;height:60vh;border:0;border-radius:0.5rem;background:#fff;"></iframe>'
        );
    }

    /** @param  array<string, mixed>  $data */
    /**
     * Manda la richiesta e ne tiene traccia. Qui non si notifica niente a
     * schermo: lo fa chi chiama, che sa se sta mandando una mail sola o
     * trenta. L'eccezione si lascia uscire, con la riga gia' segnata come
     * fallita.
     *
     * @param  array<int, string>  $destinatari
     * @param  array<int, string>  $cc
     */
    public static function manda(Customer $cliente, array $destinatari, array $cc = [], ?string $messaggio = null): void
    {
        $richiesta = $cliente->richiesteRecensione()->create([
            'user_id' => auth()->id(),
            'recipient_email' => implode(', ', $destinatari),
            'cc_email' => $cc !== [] ? implode(', ', $cc) : null,
            'subject' => RichiestaRecensioneMail::oggetto(),
            'message' => $messaggio,
            'status' => 'sent',
        ]);

        try {
            OutsideLivewireRender::run(fn () => Mail::to($destinatari)
                ->cc($cc)
                ->send(new RichiestaRecensioneMail($cliente, $messaggio)));
        } catch (\Throwable $e) {
            $richiesta->update(['status' => 'failed', 'error_message' => $e->getMessage()]);

            throw $e;
        }
    }

    private static function invia(?Customer $cliente, array $data): void
    {
        if (! $cliente) {
            Notification::make()->title('Cliente non trovato')->danger()->send();

            return;
        }

        $destinatari = self::indirizzi($data['destinatari'] ?? []);
        $cc = self::indirizzi($data['cc'] ?? []);

        if ($destinatari === []) {
            Notification::make()->title('Nessun destinatario valido')->danger()->send();

            return;
        }

        try {
            self::manda($cliente, $destinatari, $cc, $data['messaggio'] ?? null);

            Notification::make()
                ->title('Richiesta mandata')
                ->body(implode(', ', $destinatari))
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Invio fallito')->body($e->getMessage())->danger()->send();
        }
    }

    /**
     * Che cosa sta per partire, detto prima di premere: quante macchine ha
     * questo cliente e se la recensione gli e' gia' stata chiesta.
     */
    private static function riepilogo(?Customer $cliente): HtmlString
    {
        if (! $cliente) {
            return new HtmlString('');
        }

        $macchine = $cliente->installedMachineUnits()->count();

        $righe = [
            '<strong>'.e($cliente->full_name).'</strong>'
                .($macchine > 0
                    ? ' — '.$macchine.' '.($macchine === 1 ? 'macchina installata' : 'macchine installate')
                    : ' — <span style="color:#b45309;">nessuna macchina risulta installata presso questo cliente</span>'),
        ];

        /** @var RichiestaRecensioneEmail|null $riuscita */
        $riuscita = $cliente->richiesteRecensione()->where('status', 'sent')->first();
        /** @var RichiestaRecensioneEmail|null $fallita */
        $fallita = $cliente->richiesteRecensione()->where('status', 'failed')->first();

        if ($riuscita) {
            $righe[] = '<span style="color:#b45309;">Già chiesta il <strong>'
                .e($riuscita->created_at?->format('d/m/Y \a\l\l\e H:i') ?? '').'</strong> a '
                .e($riuscita->recipient_email).'. Chiederla di nuovo infastidisce.</span>';
        }

        if ($fallita && (! $riuscita || $fallita->created_at > $riuscita->created_at)) {
            $righe[] = '<span style="color:#b91c1c;">Ultimo tentativo <strong>FALLITO</strong> il '
                .e($fallita->created_at?->format('d/m/Y \a\l\l\e H:i') ?? '').' verso '.e($fallita->recipient_email)
                .(filled($fallita->error_message) ? ' — '.e(mb_substr($fallita->error_message, 0, 160)) : '').'</span>';
        }

        return new HtmlString(implode('<br>', $righe));
    }

    public static function giaChiesta(?Customer $cliente): bool
    {
        return $cliente !== null && $cliente->richiesteRecensione()->where('status', 'sent')->exists();
    }

    /**
     * Quella che il modale propone: la prima email vera dell'anagrafica.
     *
     * Le PEC saltano il turno. Una casella certificata la apre il
     * commercialista o chi fa le fatture, non chi sta al banco, e una
     * richiesta di recensione mandata li' non la legge nessuno. Restano
     * fra i suggerimenti: se e' l'unico indirizzo che abbiamo, si sceglie
     * a mano sapendo cosa si sta facendo.
     */
    private static function emailCliente(?Customer $cliente): array
    {
        $prima = collect(self::tutteLeEmail($cliente))
            ->reject(fn (string $e) => str_contains(mb_strtolower($e), '@pec.') || str_ends_with(mb_strtolower($e), '.pec.it'))
            ->first();

        return $prima === null ? [] : [$prima];
    }

    /** @return array<int, string> */
    private static function tutteLeEmail(?Customer $cliente): array
    {
        if ($cliente === null) {
            return [];
        }

        return collect($cliente->emails)
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn (string $v) => filter_var($v, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Gli indirizzi scritti nel modale, ripuliti: TagsInput non valida nulla
     * da solo.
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
