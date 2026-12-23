<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\NoleggioResource;
use App\Filament\Widgets\Concerns\SiNascondeSeVuoto;
use App\Models\Customer;
use App\Models\Noleggio;
use App\Models\NoleggioEmail;
use App\Support\Noleggi\Solleciti;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * I noleggi proposti e mai tornati, sotto i preventivi, nella stessa
 * pagina "Da sollecitare".
 *
 * PERCHE' QUI E NON IN UNA PAGINA SUA. "Da sollecitare" e' il posto dove si
 * va per sapere chi richiamare: una seconda pagina con lo stesso mestiere
 * avrebbe voluto dire ricordarsi di guardare in due posti, e la cosa che si
 * dimentica e' sempre la seconda. Il 23/12/2026 i preventivi il sollecito
 * ce l'avevano e i noleggi no, mentre sei proposte erano ferme da ottobre
 * per 314.593,24 EUR — fra cui una da 137.563,20 e una da 94.260,60.
 *
 * PERCHE' UN WIDGET E NON RIGHE NELLA STESSA TABELLA. Quella dei preventivi
 * e' una query aggregata per trattativa (GROUP BY offerta) su quotes; un
 * noleggio e' un contratto solo su un'altra tabella, con altre colonne —
 * canone e mesi al posto di imponibile e alternative. Mescolarli avrebbe
 * voluto dire una UNION fra due aggregati diversi e una riga che mente su
 * meta' delle colonne. Due tabelle, una pagina.
 *
 * Si nasconde da solo quando non c'e' niente da richiamare.
 */
class NoleggiDaSollecitareWidget extends BaseWidget
{
    use SiNascondeSeVuoto;

    protected static ?string $heading = 'Noleggi da sollecitare';

    /*
     * Caricato subito, non in differita.
     *
     * I widget di Filament nascono lazy: la pagina si apre e loro
     * arrivano dopo, con un riquadro grigio al posto loro. Ha senso su una
     * dashboard con nove blocchi che interrogano mezza base dati; qui
     * sotto ci sono sei righe su una tabella di otto, e il riquadro vuoto
     * durava piu' della query che doveva coprire.
     */
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return (Auth::user()?->can('view_any_noleggio') ?? false) && static::haDati();
    }

    protected static function contaDati(): int
    {
        return static::daRichiamare()->count();
    }

    /**
     * Da quando il cliente tace: l'ultima mail che gli e' partita —
     * contratto o sollecito, la piu' recente — e, se non ne e' mai partita
     * nessuna, la data in cui il noleggio e' stato creato.
     *
     * Quell'ultimo caso non e' teorico: un contratto consegnato a mano o
     * mandato dalla casella personale non ha nessun invio in archivio, e
     * scartarlo vorrebbe dire non richiamare proprio quelli piu' vecchi.
     */
    private const SILENZIO = 'COALESCE((SELECT MAX(ne.created_at) FROM noleggio_emails ne'
        ." WHERE ne.noleggio_id = noleggi.id AND ne.status = 'sent'), noleggi.created_at)";

    /** Quante volte abbiamo gia' chiesto una risposta su questo contratto. */
    private const SOLLECITI = '(SELECT COUNT(*) FROM noleggio_emails ns'
        ." WHERE ns.noleggio_id = noleggi.id AND ns.status = 'sent'"
        ." AND ns.tipo = '".NoleggioEmail::TIPO_SOLLECITO."')";

    /** L'ultima volta che gli e' arrivato il CONTRATTO, non il sollecito. */
    private const ULTIMO_INVIO = '(SELECT MAX(ni.created_at) FROM noleggio_emails ni'
        ." WHERE ni.noleggio_id = noleggi.id AND ni.status = 'sent'"
        ." AND ni.tipo <> '".NoleggioEmail::TIPO_SOLLECITO."')";

    /**
     * I contratti mandati e mai tornati.
     *
     * Fuori restano le bozze (mai uscite di qui), tutto cio' che una
     * risposta l'ha avuta — attivo, rifiutato, chiuso — e chi ha gia'
     * ricevuto i due solleciti concessi.
     *
     * @return Builder<Noleggio>
     */
    public static function daRichiamare(): Builder
    {
        return Noleggio::query()
            ->where('stato', Noleggio::STATO_INVIATO)
            ->whereRaw('DATEDIFF(?, '.self::SILENZIO.') >= ?', [now()->toDateString(), Solleciti::GIORNI_MINIMI])
            ->whereRaw(self::SOLLECITI.' < ?', [Solleciti::SOLLECITI_MASSIMI]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                static::daRichiamare()
                    ->with(['customer', 'emails'])
                    ->addSelect([
                        'noleggi.*',
                        'silenzio_da' => Noleggio::selectRaw(self::SILENZIO)->whereColumn('id', 'noleggi.id')->limit(1),
                        'ultimo_invio' => Noleggio::selectRaw(self::ULTIMO_INVIO)->whereColumn('id', 'noleggi.id')->limit(1),
                        'solleciti_fatti' => Noleggio::selectRaw(self::SOLLECITI)->whereColumn('id', 'noleggi.id')->limit(1),
                    ])
                    // Per PESO, come i preventivi da sollecitare: valore per
                    // giorni di silenzio. Centotrentasettemila euro fermi da
                    // ottobre vengono prima di cinquecento euro fermi da una
                    // settimana, perche' e' quella la telefonata che conta.
                    ->orderByRaw('COALESCE(canone, 0) * COALESCE(mesi, 1) * DATEDIFF(?, '.self::SILENZIO.') DESC', [now()->toDateString()])
            )
            ->columns([
                Tables\Columns\TextColumn::make('number')
                    ->label('Numero')
                    ->weight('medium')
                    ->url(fn (Noleggio $record): string => NoleggioResource::getUrl('edit', ['record' => $record])),
                Tables\Columns\TextColumn::make('customer.company_name')
                    ->label('Cliente')
                    ->wrap()
                    // instanceof e non un ?->: la relazione customer() non
                    // porta il tipo, e senza il controllo l'analisi statica
                    // non sa che quel Model ha una citta' (stessa ragione di
                    // PreventiviDaSollecitare::tenantId()).
                    ->description(fn (Noleggio $record): ?string => $record->customer instanceof Customer
                        ? $record->customer->city
                        : null),
                Tables\Columns\TextColumn::make('valore')
                    ->label('In ballo')
                    ->alignEnd()
                    ->weight('medium')
                    // Il valore del contratto, non il canone: e' la cifra
                    // che si perde se il cliente non risponde piu'.
                    ->state(fn (Noleggio $record): string => '€ '.number_format(
                        (float) $record->canone * max(1, (int) $record->mesi), 2, ',', '.'
                    ))
                    ->description(fn (Noleggio $record): ?string => filled($record->prezzo_battuta)
                        ? '€ '.number_format((float) $record->prezzo_battuta, 2, ',', '.').' a erogazione'
                        : (filled($record->canone)
                            ? '€ '.number_format((float) $record->canone, 2, ',', '.').' × '.((int) $record->mesi).' mesi'
                            : null)),
                Tables\Columns\TextColumn::make('ultimo_invio')
                    ->label('Mandato')
                    // Il testo del "mai" sta nel placeholder e non dentro
                    // formatStateUsing, che su uno stato nullo Filament non
                    // chiama affatto: la colonna restava vuota, e una cella
                    // vuota si legge come "non lo so" invece che come "non
                    // gliel'abbiamo mai mandato da qui". Non e' un
                    // rimprovero: un contratto consegnato a mano o mandato
                    // dalla casella personale e' normale.
                    ->placeholder('mai dal CRM')
                    ->formatStateUsing(fn (string $state): string => 'il '.Carbon::parse($state)->format('d/m/Y')),
                Tables\Columns\TextColumn::make('silenzio_da')
                    ->label('Tace da')
                    ->badge()
                    ->color(fn (?string $state): string => match (true) {
                        $state === null => 'gray',
                        self::giorni($state) >= 60 => 'danger',
                        self::giorni($state) >= 30 => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => $state === null
                        ? '—'
                        : self::giorni($state).' giorni'),
                Tables\Columns\TextColumn::make('solleciti_fatti')
                    ->label('Chiesto')
                    ->formatStateUsing(fn (?int $state): string => match ((int) $state) {
                        0 => 'mai',
                        1 => '1 volta',
                        default => $state.' volte',
                    })
                    ->description(fn (Noleggio $record): ?string => ($ultimo = Solleciti::ultimoSollecito($record))
                        ? 'il '.Carbon::parse($ultimo)->format('d/m/Y')
                        : null),
            ])
            ->actions([
                Tables\Actions\Action::make('sollecita')
                    ->label('Sollecita')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->modalHeading('Chiedi una risposta sul noleggio')
                    ->modalDescription('Il cliente riceve un promemoria, senza allegato. Di ogni sollecito resta traccia sul contratto.')
                    ->modalSubmitActionLabel('Manda')
                    ->form(Solleciti::formSchema())
                    ->action(fn (Noleggio $record, array $data) => Solleciti::invia($record, $data)),
            ])
            ->paginated(false)
            ->emptyStateHeading('Nessun noleggio da richiamare');
    }

    /**
     * Giorni di CALENDARIO da una data: startOfDay su tutti e due i capi,
     * come su PreventiviDaSollecitare. Con diffInDays, che conta le ore,
     * una riga entrata in elenco a sette giorni mostrava il badge "6
     * giorni" — un numero sotto la soglia che la pagina stessa dichiara.
     */
    private static function giorni(string $data): int
    {
        return (int) Carbon::parse($data)->startOfDay()->diffInDays(now()->startOfDay());
    }
}
