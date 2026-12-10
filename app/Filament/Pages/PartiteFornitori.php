<?php

namespace App\Filament\Pages;

use App\Jobs\AggiornaSaldiEurekaJob;
use App\Models\EurekaPartitaAperta;
use App\Models\Tenant;
use App\Models\User;
use App\Support\DisplayName;
use App\Support\Scaduto\PosizioneAperta;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Le partite aperte verso i fornitori: quello che dobbiamo noi.
 *
 * Gemella di ScadutoClienti e volutamente NON la stessa pagina. Le due
 * leggono lo stesso archivio ma rispondono a due domande che non si
 * assomigliano, e tenerle insieme avrebbe voluto dire un filtro che
 * accende e spegne mezza schermata:
 *
 *  - di la' si decide CHI CHIAMARE, e ogni colonna serve a quella
 *    telefonata (il peso, le fatture allegabili, l'ultimo sollecito);
 *  - qui si decide COSA PAGARE, e il sollecito non esiste proprio: una
 *    pagina che chiede soldi a un fornitore non e' un sollecito, e' un
 *    errore. La stessa frase sta in DettaglioScaduto, che per i fornitori
 *    spegne il pulsante.
 *
 * Quello che invece e' identico sta in PosizioneAperta: cosa vuol dire
 * "scaduto", cosa fare delle partite senza numero di documento, da che
 * data si contano i giorni. Due pagine che danno due definizioni diverse
 * della stessa parola sono un modo sicuro di non farsi credere.
 *
 * ORDINE DI DEFAULT PER DATA, non per peso. Sui clienti conta il peso
 * (importo x ritardo) perche' si sceglie una telefonata; qui conta da
 * quanto siamo in ritardo noi, che e' l'unica cosa che fa arrabbiare un
 * fornitore a prescindere dalla cifra.
 */
class PartiteFornitori extends Page implements HasTable
{
    use HasPageShield, InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Amministrazione';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Partite fornitori';

    protected static ?string $title = 'Partite fornitori';

    protected static string $view = 'filament.pages.partite-fornitori';

    protected static ?string $slug = 'partite-fornitori';

    /**
     * Due letture dello stesso archivio — ma QUI il default e' l'opposto
     * di quello dei clienti, ed e' una scelta, non una svista.
     *
     * Di la' si parte dalle telefonate da fare, quindi solo chi e' scaduto
     * e resta a debito. Qui partire di li' mostrava SETTE fornitori su 57
     * (Laura, 10/12/2026: "sono poche"), e per due ragioni che sui
     * fornitori non valgono:
     *
     *  - non esiste NIENTE di non ancora scaduto: il filtro sullo scaduto
     *    non toglie vecchie fatture, non toglie proprio niente;
     *  - il netto maggiore di zero fa sparire fornitori interi. Vodafone
     *    ha 4.008,69 di fatture scadute e spariva, perche' si porta dietro
     *    piu' credito che debito — e quel credito e' il nodo, non la
     *    risposta: la fattura 6531118278 compare tre volte, due delle
     *    quali differiscono solo per una lettera maiuscola.
     *
     * Quindi si apre su tutte le posizioni aperte, crediti compresi, e il
     * pulsante stringe a "solo quello che dobbiamo".
     */
    public bool $tuttiISaldi = true;

    private const SENZA_NUMERO = PosizioneAperta::SENZA_NUMERO;

    private const SCADENZA_EFFETTIVA = PosizioneAperta::SCADENZA_EFFETTIVA;

    /** La scadenza si misura solo sul dare: vedi la gemella. */
    private const SCADENZA_PIU_VECCHIA = 'MIN(CASE WHEN saldo > 0 THEN '.self::SCADENZA_EFFETTIVA.' END)';

    /**
     * I totali stanno QUI e non in un sommario di colonna: la query della
     * tabella e' raggruppata per fornitore, e un Summarizer sommerebbe i
     * gruppi invece delle partite. Qui si somma l'archivio, una volta.
     */
    public function getSubheading(): ?string
    {
        $partite = EurekaPartitaAperta::query()
            ->where('tenant_id', self::tenantId())
            ->where('tipo', EurekaPartitaAperta::TIPO_FORNITORE);

        $dare = (float) (clone $partite)->where('saldo', '>', 0)->sum('saldo');
        $avere = (float) (clone $partite)->where('saldo', '<', 0)->sum('saldo');

        $scaduto = (float) PosizioneAperta::soloDaChiedere(
            EurekaPartitaAperta::query()
                ->where('tenant_id', self::tenantId())
                ->where('tipo', EurekaPartitaAperta::TIPO_FORNITORE)
        )->where('saldo', '>', 0)->sum('saldo');

        return 'Scaduto da pagare '.self::euro($scaduto)
            .' · aperto in tutto '.self::euro($dare)
            .' · a nostro favore '.self::euro(abs($avere));
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('modo')
                ->label(fn () => $this->tuttiISaldi ? 'Solo quello che dobbiamo' : 'Tutte le partite aperte')
                ->icon(fn () => $this->tuttiISaldi ? 'heroicon-o-banknotes' : 'heroicon-o-list-bullet')
                ->color('gray')
                ->action(function () {
                    $this->tuttiISaldi = ! $this->tuttiISaldi;
                    $this->resetTable();
                }),

            // Le partite girano due volte al giorno: chi sta preparando i
            // bonifici vuole la fotografia di adesso.
            Actions\Action::make('aggiorna')
                ->label('Aggiorna da Eureka')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(function () {
                    $tenant = Filament::getTenant();
                    $utente = Auth::user();

                    if (! $tenant instanceof Tenant || ! $utente instanceof User) {
                        return;
                    }

                    AggiornaSaldiEurekaJob::dispatch($tenant, $utente);

                    Notification::make()
                        ->title('Aggiornamento saldi avviato')
                        ->body('Verrai avvisato qui quando termina.')
                        ->success()
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => EurekaPartitaAperta::query()
                // MIN(id) serve solo a dare a Filament una chiave di riga.
                ->selectRaw('MIN(id) as id, gestionale_code, MAX(ragione_sociale) as ragione_sociale')
                ->selectRaw('SUM(saldo) as dovuto')
                ->selectRaw('SUM(CASE WHEN saldo > 0 THEN saldo ELSE 0 END) as lordo')
                ->selectRaw('SUM(CASE WHEN saldo < 0 THEN saldo ELSE 0 END) as crediti')
                ->selectRaw('SUM(CASE WHEN saldo > 0 AND '.self::SENZA_NUMERO.' THEN saldo ELSE 0 END) as riporti')
                ->selectRaw('SUM(CASE WHEN saldo < 0 AND '.self::SENZA_NUMERO.' THEN saldo ELSE 0 END) as nonImputati')
                ->selectRaw('SUM(CASE WHEN saldo > 0 AND NOT '.self::SENZA_NUMERO.' THEN 1 ELSE 0 END) as fatture')
                ->selectRaw(self::SCADENZA_PIU_VECCHIA.' as piu_vecchia')
                ->where('tenant_id', self::tenantId())
                ->where('tipo', EurekaPartitaAperta::TIPO_FORNITORE)
                ->when(! $this->tuttiISaldi, fn (Builder $q) => PosizioneAperta::soloDaChiedere($q))
                ->groupBy('gestionale_code')
                // Chi ha piu' credito che debito non e' qualcuno da pagare.
                // Nel modo "tutti i saldi" invece e' proprio lui il motivo
                // per cui si guarda la pagina.
                ->when(! $this->tuttiISaldi, fn (Builder $q) => $q->havingRaw('SUM(saldo) > 0')))
            ->columns([
                Tables\Columns\TextColumn::make('ragione_sociale')
                    ->label('Fornitore')
                    ->searchable()
                    // La query e' raggruppata: ogni colonna ordina con la
                    // propria espressione aggregata, o si viola
                    // ONLY_FULL_GROUP_BY.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw("MAX(ragione_sociale) {$direction}"))
                    ->weight('medium')
                    ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state))
                    ->description(fn ($record) => self::composizione($record)),

                Tables\Columns\TextColumn::make('dovuto')
                    ->label(fn () => $this->tuttiISaldi ? 'Saldo' : 'Da pagare')
                    // Verde quando il segno e' a nostro favore: sui clienti
                    // vuol dire la stessa cosa, soldi che non dobbiamo
                    // chiedere; qui soldi che non dobbiamo dare.
                    ->color(fn ($record) => (float) $record->dovuto < 0 ? 'success' : null)
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw("SUM(saldo) {$direction}"))
                    ->money('EUR')
                    ->alignEnd()
                    ->weight('bold')
                    ->description(fn ($record) => self::detrazioni($record)),

                Tables\Columns\TextColumn::make('piu_vecchia')
                    ->label('In ritardo da')
                    // La colonna mostra GIORNI, la query ordina per DATA:
                    // le scale sono invertite e la direzione va ribaltata,
                    // o la freccia sembra rotta.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw(self::SCADENZA_PIU_VECCHIA.' '.($direction === 'asc' ? 'desc' : 'asc')))
                    ->badge()
                    ->formatStateUsing(fn ($state) => self::attesa($state))
                    ->color(fn ($state) => match (true) {
                        ! $state => 'gray',
                        Carbon::parse($state)->isFuture() => 'success',
                        self::giorni($state) > 180 => 'danger',
                        self::giorni($state) > 60 => 'warning',
                        default => 'info',
                    }),
            ])
            // Il ritardo piu' lungo in cima: e' l'ordine in cui si decide
            // chi pagare per primo.
            ->defaultSort(fn (Builder $query) => $query->orderByRaw(self::SCADENZA_PIU_VECCHIA.' asc'))
            ->recordUrl(fn ($record) => DettaglioScaduto::getUrl([
                'codice' => $record->gestionale_code,
                'tipo' => EurekaPartitaAperta::TIPO_FORNITORE,
            ]))
            ->paginated([25, 50, 100])
            ->emptyStateHeading(fn () => $this->tuttiISaldi ? 'Nessuna partita aperta' : 'Niente di scaduto da pagare')
            ->description(fn () => $this->tuttiISaldi
                ? 'Tutti i fornitori con una partita aperta, crediti compresi.'
                : 'Solo chi è scaduto e resta a debito, al netto delle note di credito.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }

    /**
     * Di che cosa e' fatto il debito, sotto il nome del fornitore.
     *
     * Il riporto di apertura si nomina perche' non ha un numero di
     * documento da citare: al telefono si dice "il saldo riportato dal
     * vecchio gestionale", non un numero che non esiste.
     */
    private static function composizione(mixed $record): string
    {
        $parti = [];

        if (($fatture = (int) $record->fatture) > 0) {
            $parti[] = $fatture.' '.($fatture === 1 ? 'fattura' : 'fatture');
        }

        if ((float) $record->riporti > 0) {
            $parti[] = 'riporto di apertura '.self::euro($record->riporti);
        }

        return implode(' · ', $parti);
    }

    /**
     * Il conto in chiaro solo quando serve: senza niente ad avere, netto e
     * lordo coincidono e ripeterlo sarebbe rumore.
     *
     * Note di credito e pagamenti non imputati si nominano per quello che
     * sono: chiamare "nota di credito" un bonifico gia' partito farebbe
     * cercare al fornitore un documento che non ha mai emesso.
     */
    private static function detrazioni(mixed $record): ?string
    {
        $crediti = abs((float) $record->crediti);

        if ($crediti === 0.0) {
            return null;
        }

        $nonImputati = abs((float) $record->nonImputati);

        $voce = match (true) {
            $nonImputati === 0.0 => 'di note di credito',
            $nonImputati >= $crediti => 'di pagamenti non imputati',
            default => 'fra note di credito e pagamenti non imputati',
        };

        return self::euro($record->lordo).' − '.self::euro($crediti).' '.$voce;
    }

    /**
     * L'azienda di chi sta guardando, col tipo dichiarato: getTenant() e'
     * tipizzato ?Model, e un ?->id non direbbe all'analisi statica che quel
     * Model ha un id (stessa ragione di ScadutoClienti::tenantId).
     */
    private static function tenantId(): ?string
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant ? $tenant->id : null;
    }

    /** Gemelli di quelli in ScadutoClienti: stessa resa, stessa pagina mentale. */
    private static function euro(mixed $valore): string
    {
        return '€ '.number_format((float) $valore, 2, ',', '.');
    }

    private static function giorni(mixed $data): int
    {
        return (int) Carbon::parse($data)->diffInDays(now());
    }

    private static function attesa(mixed $piuVecchia): string
    {
        if (! $piuVecchia) {
            return '—';
        }

        return Carbon::parse($piuVecchia)->isFuture()
            ? 'scade il '.Carbon::parse($piuVecchia)->format('d/m/Y')
            : self::giorni($piuVecchia).' giorni';
    }
}
