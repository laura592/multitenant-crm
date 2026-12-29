<?php

namespace App\Filament\Resources;

use App\Exports\LettureCasetteExport;
use App\Filament\Actions\InviaRendicontoCasetta;
use App\Filament\Resources\LetturaCasettaResource\Pages;
use App\Models\LetturaCasetta;
use App\Models\MachineUnit;
use App\Models\Tenant;
use App\Support\Casette\RendicontoCasettePdf;
use App\Support\Dipendenti;
use App\Support\DisplayName;
use App\Support\OutsideLivewireRender;
use Closure;
use Filament\Actions\Action as PageAction;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Le letture delle casette dell'acqua (30/10/2026).
 *
 * Due casette comunali (Cessalto, Casale sul Sile) e un giro nuovo per i
 * tecnici: tre contatori da leggere, quattro operazioni da spuntare, tre
 * display da fotografare. Da qui esce il rendiconto che il Comune riceve.
 *
 * La pagina e' scritta per il telefono, in piedi davanti alla casetta: una
 * colonna sola, i numeri nell'ordine in cui si leggono sulla macchina, e
 * sotto ogni numero quanto fa la differenza con la volta prima. Se il
 * tecnico batte 3490 invece di 349 lo vede subito li', non a fine mese
 * quando il rendiconto e' gia' partito.
 *
 * Le foto stanno dentro la lettura e hanno un nome (contatore, incasso,
 * venduto). Le tre arrivate su WhatsApp il 30/10/2026 non avevano ne' data
 * negli EXIF ne' posizione ne' un nome che dicesse qualcosa: erano
 * attribuibili solo ricordandosi dove fosse stato il tecnico quel giorno.
 */
class LetturaCasettaResource extends Resource
{
    protected static ?string $model = LetturaCasetta::class;

    protected static ?string $tenantRelationshipName = 'lettureCasette';

    protected static ?string $navigationIcon = 'heroicon-o-beaker';

    protected static ?string $navigationGroup = 'Interventi tecnici';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Casette dell\'acqua';

    protected static ?string $modelLabel = 'lettura';

    protected static ?string $pluralModelLabel = 'letture delle casette';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'casette-acqua';

    /**
     * Chi riceve il rendiconto di una lettura (16/11/2026).
     *
     * E' solo il valore precompilato nel modale di invio, non un vincolo:
     * nel modale si cambia e si aggiunge. Sta qui, e non in configurazione,
     * perche' e' un indirizzo solo e cambiarlo e' una riga di codice, non
     * una funzione da costruire.
     */
    public const DESTINATARIO_RENDICONTO = 'amministrazione@prontolatte.it';

    /** @var Collection<string, string>|null */
    protected static ?Collection $casetteInCache = null;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Dove e quando')
                ->columns(['default' => 1, 'lg' => 3])
                ->schema([
                    Forms\Components\Select::make('machine_unit_id')
                        ->label('Casetta')
                        ->options(fn () => static::casette())
                        ->default(fn () => static::casette()->count() === 1 ? static::casette()->keys()->first() : null)
                        ->searchable()
                        ->required()
                        ->live()
                        ->helperText('Sono le casette censite come impianto acqua.'),
                    Forms\Components\DatePicker::make('data')
                        ->label('Giorno')
                        ->required()
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->default(now())
                        ->live()
                        // Due letture della stessa casetta nello stesso giorno
                        // raddoppiano una riga del rendiconto e azzerano la
                        // differenza di periodo: meglio dirlo subito.
                        ->rule(static fn (Get $get, ?LetturaCasetta $record) => static function (string $attributo, $valore, Closure $errore) use ($get, $record) {
                            $casetta = $get('machine_unit_id');

                            if (! $valore || ! $casetta) {
                                return;
                            }

                            // Il campo tiene una data CON L'ORA ("2026-11-16
                            // 11:39:00": ->default(now()) se la porta dietro),
                            // mentre `data` e' una colonna di sole date:
                            // whereDate() confrontava DATE(data) con un
                            // datetime e non trovava mai niente, cosi' il
                            // controllo non ha mai bloccato una doppia lettura
                            // (Laura, 16/11/2026: Cessalto letta due volte lo
                            // stesso giorno). Si normalizza al giorno.
                            $giorno = Carbon::parse($valore)->toDateString();

                            $gia = LetturaCasetta::query()
                                ->where('machine_unit_id', $casetta)
                                ->whereDate('data', $giorno)
                                ->when($record, fn (Builder $q) => $q->whereKeyNot($record->getKey()))
                                ->exists();

                            if ($gia) {
                                $errore('Per questa casetta c\'è già una lettura in questa data: correggi quella invece di aggiungerne un\'altra.');
                            }
                        }),
                    Forms\Components\Select::make('rilevata_da')
                        ->label('Chi l\'ha fatta')
                        ->options(fn (Get $get) => Dipendenti::opzioni($get('rilevata_da')))
                        ->default(fn () => auth()->id())
                        ->searchable()
                        ->preload(),
                ]),

            Forms\Components\Section::make('I tre contatori')
                ->description('Nell\'ordine in cui si leggono sulla casetta. Sotto ogni numero, quanto fa dalla volta prima.')
                ->columns(['default' => 1, 'lg' => 3])
                ->schema([
                    Forms\Components\TextInput::make('contatore_acqua')
                        ->label('Acqua erogata (contatore)')
                        ->numeric()
                        ->step('0.01')
                        ->minValue(0)
                        ->suffix(fn (Get $get) => static::unitaDi($get('machine_unit_id')))
                        ->live(onBlur: true)
                        ->helperText(fn (Get $get, ?LetturaCasetta $record) => static::differenza($get, $record, 'contatore_acqua', static::unitaDi($get('machine_unit_id')))),
                    Forms\Components\TextInput::make('incasso_totale')
                        ->label('Incasso totale')
                        ->numeric()
                        ->step('0.01')
                        ->minValue(0)
                        ->prefix('€')
                        ->live(onBlur: true)
                        ->helperText(fn (Get $get, ?LetturaCasetta $record) => static::differenza($get, $record, 'incasso_totale', '€')),
                    Forms\Components\TextInput::make('valore_vendite')
                        ->label('Val Vendite totale')
                        ->numeric()
                        ->step('0.01')
                        ->minValue(0)
                        ->prefix('€')
                        ->live(onBlur: true)
                        ->helperText(fn (Get $get, ?LetturaCasetta $record) => static::differenza($get, $record, 'valore_vendite', '€')),
                ]),

            Forms\Components\Section::make('Che cosa è stato fatto')
                ->columns(['default' => 1, 'lg' => 2])
                ->schema(
                    collect(LetturaCasetta::OPERAZIONI)
                        ->map(fn (string $etichetta, string $colonna) => Forms\Components\Toggle::make($colonna)
                            ->label($etichetta)
                            ->inline(false))
                        ->values()
                        ->all()
                ),

            Forms\Components\Section::make('Le foto')
                ->description('Scattate davanti alla casetta. Ognuna sta sotto il numero che documenta: una foto di un display senza sapere quale vale poco. Le icone sopra la foto la aprono a tutta pagina o la scaricano.')
                ->columns(['default' => 1, 'lg' => 3])
                ->schema([
                    static::foto('foto_contatore', 'Contatore dell\'acqua'),
                    static::foto('foto_incasso', 'Display incasso'),
                    static::foto('foto_vendite', 'Display Val Vendite'),
                    Forms\Components\FileUpload::make('foto_altre')
                        ->label('Altre foto')
                        ->helperText('Filtro cambiato, guasto, cartello: quello che serve a far capire.')
                        ->image()
                        ->multiple()
                        ->disk('local')
                        ->visibility('private')
                        ->directory('letture-casette')
                        ->openable()
                        ->downloadable()
                        ->maxSize(20480)
                        ->columnSpanFull(),
                ]),

            Forms\Components\Textarea::make('note')
                ->label('Note')
                ->rows(3)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('data', 'desc')
            ->emptyStateHeading('Nessuna lettura')
            ->emptyStateDescription('Le letture delle casette comunali: contatore, incasso, venduto, più le foto dei display.')
            ->columns([
                Tables\Columns\TextColumn::make('data')
                    ->label('Giorno')
                    ->date('d/m/Y')
                    ->sortable(),
                Tables\Columns\TextColumn::make('machineUnit.serial_number')
                    ->label('Casetta')
                    ->description(fn (LetturaCasetta $r) => $r->customer?->company_name)
                    ->searchable(),
                Tables\Columns\TextColumn::make('contatore_acqua')
                    ->label('Contatore')
                    ->numeric(decimalPlaces: 2, decimalSeparator: ',', thousandsSeparator: '.')
                    ->suffix(fn (LetturaCasetta $r) => ' '.$r->unitaBreve())
                    ->description(fn (LetturaCasetta $r) => static::descrizionePeriodo($r->erogato(), $r->unitaBreve()))
                    ->tooltip('Sotto: quanto e\' cambiato dalla lettura precedente')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('incasso_totale')
                    ->label('Incasso')
                    ->money('EUR')
                    ->description(fn (LetturaCasetta $r) => static::descrizionePeriodo($r->incassoPeriodo(), '€'))
                    ->tooltip('Sotto: quanto e\' cambiato dalla lettura precedente')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('valore_vendite')
                    ->label('Val Vendite')
                    ->money('EUR')
                    ->description(fn (LetturaCasetta $r) => static::descrizionePeriodo($r->vendutoPeriodo(), '€'))
                    ->tooltip('Sotto: quanto e\' cambiato dalla lettura precedente')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                // I due contatori dicono la stessa cosa da due parti: se non
                // coincidono c'e' qualcosa da spiegare prima di mandare il
                // rendiconto.
                // I parametri si DEVONO chiamare $state: Filament risolve le
                // dipendenze di queste closure per nome (o per tipo, ma solo
                // per il modello), e con $s l'elenco andava in errore 500
                // appena c'era una lettura da disegnare -- in locale, con la
                // tabella vuota, la closure non girava mai e non si vedeva
                // (produzione, 16/11/2026). Stesso inciampo del filtro
                // "periodo" piu' sotto.
                Tables\Columns\TextColumn::make('scarto')
                    ->label('Scarto')
                    ->state(fn (LetturaCasetta $r) => $r->scarto())
                    ->formatStateUsing(fn (?float $state) => $state === null ? null : number_format($state, 2, ',', '.').' €')
                    ->badge()
                    ->color(fn (?float $state) => $state === null || abs($state) < 0.01 ? 'gray' : 'warning')
                    ->tooltip('Incasso del periodo meno venduto del periodo')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('operazioni')
                    ->label('Fatto')
                    ->state(fn (LetturaCasetta $r) => static::operazioniBrevi($r))
                    ->badge()
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('filtro')
                    ->label('Filtro')
                    ->state(fn (LetturaCasetta $r) => static::statoFiltro($r))
                    ->badge()
                    ->color(fn (LetturaCasetta $r) => static::coloreFiltro($r))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('foto')
                    ->label('Foto')
                    ->state(fn (LetturaCasetta $r) => $r->quanteFoto() ?: null)
                    ->icon('heroicon-m-camera')
                    ->placeholder('nessuna')
                    ->color(fn (LetturaCasetta $r) => $r->quanteFoto() ? null : 'warning'),
                // Il segnale che prima dava il colore della freccia, da
                // quando l'invio e' dentro il menu a tre puntini (Laura,
                // 16/12/2026): quali rendiconti sono partiti si vede a riga
                // chiusa, senza aprire niente.
                Tables\Columns\IconColumn::make('inviato')
                    ->label('Inviato')
                    ->state(fn (LetturaCasetta $r) => $r->getAttribute('rendiconto_inviato_il') !== null)
                    ->boolean()
                    ->trueIcon('heroicon-m-paper-airplane')
                    ->falseIcon('heroicon-o-paper-airplane')
                    ->trueColor('success')
                    ->falseColor('warning')
                    ->tooltip(fn (LetturaCasetta $r) => ($quando = $r->getAttribute('rendiconto_inviato_il'))
                        ? 'Mandato il '.Carbon::parse($quando)->format('d/m/Y')
                        : 'Non ancora mandato'),
                Tables\Columns\TextColumn::make('rilevataDa.name')
                    ->label('Tecnico')
                    ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('machine_unit_id')
                    ->label('Casetta')
                    ->options(fn () => static::casette()),
                Tables\Filters\Filter::make('periodo')
                    ->form([
                        // Il rendiconto va al Comune mese per mese, quindi il
                        // mese si sceglie da un menu' e non componendolo con
                        // due calendari. Dal/Al restano sotto per i casi fuori
                        // schema (un trimestre, un periodo a cavallo).
                        Forms\Components\Select::make('mese')
                            ->label('Mese')
                            ->placeholder('Tutti')
                            ->options(fn (): array => collect(range(0, 23))
                                ->mapWithKeys(function (int $i): array {
                                    $m = now()->startOfMonth()->subMonths($i);

                                    return [$m->format('Y-m') => ucfirst($m->translatedFormat('F Y'))];
                                })
                                ->all())
                            ->native(false),
                        Forms\Components\DatePicker::make('dal')->label('Dal')->native(false)->displayFormat('d/m/Y'),
                        Forms\Components\DatePicker::make('al')->label('Al')->native(false)->displayFormat('d/m/Y'),
                    ])
                    // Il parametro si DEVE chiamare $data: Filament risolve le
                    // dipendenze di queste closure per nome, e con $dati
                    // l'elenco andava in errore 500 appena aperto
                    // (30/10/2026, in produzione).
                    // Il primo parametro si DEVE chiamare $query. Filament passa
                    // alla closure gli iniettabili 'query', 'data' e 'state': con
                    // un altro nome non trova niente, ma siccome Builder e' una
                    // CLASSE il container gliene costruisce uno nuovo e vuoto
                    // invece di sollevare. Risultato: nessun errore, nessun
                    // filtro, e l'indicatore in alto che dice "Dal... Al..."
                    // mentre l'elenco mostra tutto (verificato 17/11/2026: due
                    // letture, il filtro ne mostrava due invece di una).
                    //
                    // Le $q annidate dentro ->when() invece vanno bene: quelle
                    // le passa Laravel per posizione, non Filament per nome.
                    // Il mese, quando c'e', comanda su dal/al: sono due modi
                    // di dire la stessa cosa e combinarli darebbe un elenco
                    // vuoto senza spiegare perche'.
                    ->query(fn (Builder $query, array $data) => filled($data['mese'] ?? null)
                        ? $query->whereBetween('data', [
                            Carbon::createFromFormat('Y-m', $data['mese'])->startOfMonth()->toDateString(),
                            Carbon::createFromFormat('Y-m', $data['mese'])->endOfMonth()->toDateString(),
                        ])
                        : $query
                            ->when($data['dal'] ?? null, fn (Builder $q, string $dal) => $q->whereDate('data', '>=', $dal))
                            ->when($data['al'] ?? null, fn (Builder $q, string $al) => $q->whereDate('data', '<=', $al)))
                    ->indicateUsing(function (array $data): ?string {
                        if (filled($data['mese'] ?? null)) {
                            return ucfirst(Carbon::createFromFormat('Y-m', $data['mese'])->translatedFormat('F Y'));
                        }

                        $dal = ($data['dal'] ?? null) ? Carbon::parse($data['dal'])->format('d/m/Y') : null;
                        $al = ($data['al'] ?? null) ? Carbon::parse($data['al'])->format('d/m/Y') : null;

                        return match (true) {
                            $dal && $al => "Dal {$dal} al {$al}",
                            (bool) $dal => "Dal {$dal}",
                            (bool) $al => "Fino al {$al}",
                            default => null,
                        };
                    }),
                Tables\Filters\Filter::make('senza_foto')
                    ->label('Senza foto')
                    ->query(fn (Builder $query) => $query
                        ->whereNull('foto_contatore')
                        ->whereNull('foto_incasso')
                        ->whereNull('foto_vendite')),
                // La domanda vera quando si apre la pagina a fine mese:
                // quali rendiconti devo ancora mandare (quello del
                // 02/12/2026 e' rimasto fermo due settimane).
                Tables\Filters\Filter::make('da_mandare')
                    ->label('Rendiconto da mandare')
                    ->query(fn (Builder $query) => $query->whereDoesntHave(
                        'emails',
                        fn (Builder $q) => $q->where('status', 'sent'),
                    )),
                Tables\Filters\Filter::make('filtro_cambiato')
                    ->label('Con cambio filtro')
                    ->query(fn (Builder $query) => $query->where('sostituzione_filtro', true)),
            ])
            ->actions([
                // Tutto nel menu a tre puntini: l'invio sta qui dentro e non
                // come bottone a parte (Laura, 16/12/2026), ma resta a
                // portata dall'elenco -- aprire una lettura per volta solo
                // per premere Invia era il passaggio che faceva saltare il
                // rendiconto (quello del 02/12/2026 e' rimasto fermo due
                // settimane).
                Tables\Actions\ActionGroup::make([
                    InviaRendicontoCasetta::perTabella(),
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\DeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * I due rendiconti, da mettere nell'intestazione della PAGINA e non
     * sopra la tabella.
     *
     * Stavano fra il titolo e la riga di ricerca, in una fascia tutta loro:
     * due bordi orizzontali in piu' che tagliavano la pagina senza separare
     * niente (Laura, 16/12/2026). Accanto a "Nuova lettura" dicono la
     * stessa cosa e la pagina respira.
     *
     * Lavorano sempre sulle righe filtrate e ordinate come si vedono a
     * schermo: se uno filtra la casetta di Casale e scarica, nel rendiconto
     * c'e' Casale.
     *
     * @return array<int, PageAction>
     */
    public static function azioniRendiconto(): array
    {
        return [
            // Il rendiconto che va al Comune, su carta: una pagina per
            // casetta, carta intestata, pronto da allegare o da mettere
            // in un fascicolo. E' il formato giusto perche' il Comune
            // non ci fa i conti sopra, lo archivia (Laura, 30/11/2026).
            PageAction::make('rendiconto_pdf')
                ->label('Rendiconto PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                // Il rendiconto al Comune si manda un mese per volta, e chi
                // scarica ha in testa "dicembre", non il filtro che aveva
                // lasciato sulla tabella. Il mese si sceglie qui, al momento
                // di stampare, e si somma a quello che e' gia' filtrato a
                // schermo (la casetta, per dirne una), non lo sostituisce.
                ->modalHeading('Rendiconto PDF')
                ->modalDescription('Una pagina per casetta, su carta intestata.')
                ->modalSubmitActionLabel('Scarica')
                ->modalWidth('md')
                ->form([
                    Forms\Components\Select::make('mese')
                        ->label('Mese delle letture')
                        ->placeholder('Tutte quelle che vedo a schermo')
                        // Solo i mesi che hanno davvero delle letture, col
                        // quante: un elenco fisso degli ultimi due anni
                        // sarebbe quasi tutto vuoto e non direbbe dove
                        // guardare.
                        ->options(fn (): array => static::mesiConLetture())
                        ->native(false),
                ])
                ->action(function (array $data, $livewire) {
                    $letture = $livewire->getFilteredSortedTableQuery()
                        ->with(['machineUnit', 'customer', 'rilevataDa'])
                        ->when(
                            filled($data['mese'] ?? null),
                            fn (Builder $q) => $q->whereBetween('data', [
                                Carbon::createFromFormat('Y-m', $data['mese'])->startOfMonth()->toDateString(),
                                Carbon::createFromFormat('Y-m', $data['mese'])->endOfMonth()->toDateString(),
                            ]),
                        )
                        ->get();

                    // Meglio dirlo che consegnare un PDF di sole
                    // intestazioni: capita scegliendo un mese insieme a un
                    // filtro casetta che in quel mese non ha giri.
                    if ($letture->isEmpty()) {
                        Notification::make()
                            ->title('Nessuna lettura in questo mese')
                            ->body('Con i filtri attivi non c\'e\' niente da stampare.')
                            ->warning()
                            ->send();

                        return null;
                    }

                    // OutsideLivewireRender: senza, il PDF si porta
                    // dentro i commenti <!--[if BLOCK]--> che Livewire
                    // infila attorno a ogni @if, e si vedono stampati.
                    $pdf = OutsideLivewireRender::run(
                        function () use ($letture) {
                            $tenant = Filament::getTenant();

                            return RendicontoCasettePdf::per($letture, $tenant instanceof Tenant ? $tenant : null);
                        },
                    );

                    return response()->streamDownload(
                        fn () => print $pdf->output(),
                        // Il nome del file dice il mese: in una cartella di
                        // rendiconti, "2026-12" si ritrova, la data in cui
                        // e' stato scaricato no.
                        'rendiconto-casette-'.($data['mese'] ?? now()->format('Y-m-d')).'.pdf',
                    );
                }),

            // Resta per chi i conti se li vuole rifare: il PDF si legge,
            // il foglio si ricalcola.
            PageAction::make('esporta')
                ->label('Rendiconto Excel')
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->action(fn ($livewire) => Excel::download(
                    new LettureCasetteExport(
                        $livewire->getFilteredSortedTableQuery()
                            ->with(['machineUnit', 'customer', 'rilevataDa'])
                            ->get()
                    ),
                    'rendiconto-casette-'.now()->format('Y-m-d').'.xlsx',
                )),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['machineUnit', 'customer'])
            // Quando e' partito il rendiconto, preso in una volta sola per
            // tutta la pagina: la colonna "Inviato" lo chiederebbe riga per
            // riga (dieci letture, dieci query in piu').
            ->withMax(
                ['emails as rendiconto_inviato_il' => fn (Builder $query) => $query->where('status', 'sent')],
                'created_at',
            );
    }

    /**
     * Le casette censite: MachineUnit di tipo impianto acqua, col Comune
     * accanto -- in un elenco di matricole tutte uguali
     * (CASETTA-ACQUA-Y5GBSF) il nome del cliente e' l'unica cosa che si
     * riconosce.
     *
     * @return Collection<string, string>
     */
    /**
     * I mesi che hanno almeno una lettura, dal piu' recente, col numero di
     * letture accanto.
     *
     * Non un elenco fisso degli ultimi N mesi: le casette sono partite a
     * ottobre 2026 e il giro e' mensile, quindi un elenco a calendario
     * sarebbe per nove decimi vuoto e costringerebbe a provare un mese per
     * volta per sapere dove ci sono dati.
     *
     * @return array<string, string>
     */
    public static function mesiConLetture(): array
    {
        return LetturaCasetta::query()
            ->selectRaw("DATE_FORMAT(data, '%Y-%m') AS mese, COUNT(*) AS quante")
            ->groupBy('mese')
            ->orderByDesc('mese')
            ->get()
            ->mapWithKeys(function (LetturaCasetta $riga): array {
                $mese = (string) $riga->getAttribute('mese');
                $quante = (int) $riga->getAttribute('quante');

                return [$mese => ucfirst(Carbon::createFromFormat('Y-m', $mese)->translatedFormat('F Y'))
                    .' — '.$quante.' '.($quante === 1 ? 'lettura' : 'letture')];
            })
            ->all();
    }

    public static function casette(): Collection
    {
        // Memorizzata: il form la chiede tre volte per disegnare un solo
        // campo (opzioni, valore di default, filtro dell'elenco).
        if (static::$casetteInCache instanceof Collection) {
            return static::$casetteInCache;
        }

        return static::$casetteInCache = MachineUnit::query()
            ->where('machine_units.type', MachineUnit::TYPE_IMPIANTO_ACQUA)
            ->leftJoin('customers', 'customers.id', '=', 'machine_units.current_customer_id')
            ->orderBy('machine_units.serial_number')
            ->get(['machine_units.id', 'machine_units.serial_number', 'customers.company_name as comune'])
            ->mapWithKeys(fn (MachineUnit $m) => [
                (string) $m->getKey() => trim($m->serial_number.' — '.($m->comune ?? 'senza cliente')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLettureCasette::route('/'),
            'create' => Pages\CreateLetturaCasetta::route('/create'),
            'edit' => Pages\EditLetturaCasetta::route('/{record}/edit'),
        ];
    }

    protected static function foto(string $campo, string $etichetta): Forms\Components\FileUpload
    {
        // Disco `local` (storage/app/private): non sono documenti riservati ma
        // non hanno motivo di stare a un URL indovinabile.
        //
        // ->visibility('private') non nasconde niente di piu': dice a Filament
        // di chiedere al disco una URL FIRMATA (temporaryUrl, che il driver
        // locale sa fare perche' config/filesystems.php ha 'serve' => true)
        // invece di /storage/<percorso> nudo. Senza, l'anteprima e il bottone
        // "apri" puntavano a un indirizzo non firmato e tornavano 403: le
        // foto si vedevano solo come un rettangolo grigio col nome del file
        // (Laura, 16/11/2026: "come apro le foto?").
        return Forms\Components\FileUpload::make($campo)
            ->label($etichetta)
            ->image()
            ->disk('local')
            ->visibility('private')
            ->directory('letture-casette')
            ->openable()
            ->downloadable()
            ->maxSize(20480);
    }

    /**
     * Quanto fa la differenza con la lettura precedente, mentre il tecnico
     * sta ancora battendo il numero. E' il controllo che manca ai fogli di
     * calcolo: uno zero di troppo si vede qui, non a fine mese.
     */
    protected static function differenza(Get $get, ?LetturaCasetta $record, string $colonna, string $unita): ?string
    {
        $casetta = $get('machine_unit_id');
        $valore = $get($colonna);

        if (! $casetta || $valore === null || $valore === '') {
            return null;
        }

        $precedente = LetturaCasetta::query()
            ->where('machine_unit_id', $casetta)
            ->whereNotNull($colonna)
            // In modifica il confronto non va fatto con se stessa: senza
            // questo, correggere una lettura mostrava sempre "+0".
            ->when($record, fn (Builder $q) => $q->whereKeyNot($record->getKey()))
            ->when($get('data'), fn (Builder $q, $data) => $q->whereDate('data', '<=', Carbon::parse($data)->toDateString()))
            ->orderByDesc('data')
            ->orderByDesc('created_at')
            ->first();

        if (! $precedente) {
            return 'Prima lettura di questa casetta: nessun confronto.';
        }

        $differenza = (float) $valore - (float) $precedente->{$colonna};
        $quando = $precedente->data->format('d/m/Y');

        if ($differenza < 0) {
            return "Attenzione: meno del {$quando} (".number_format($precedente->{$colonna}, 2, ',', '.')." {$unita}). Contatore azzerato o numero sbagliato?";
        }

        return '+'.number_format($differenza, 2, ',', '.')." {$unita} dal {$quando}.";
    }

    protected static function unitaDi(?string $machineUnitId): string
    {
        if (! $machineUnitId) {
            return 'm³';
        }

        $unita = MachineUnit::query()->whereKey($machineUnitId)->value('unita_contatore');

        return $unita === LetturaCasetta::UNITA_LITRI ? 'l' : 'm³';
    }

    /**
     * La differenza con la lettura precedente, sotto il numero.
     *
     * Diceva "+96,50 m3 nel periodo", tre volte per riga: dieci righe e la
     * stessa frase scritta trenta volte (Laura, 16/12/2026). Il numero da
     * solo si legge in un colpo, e cos'e' lo dice il tooltip della colonna.
     */
    protected static function descrizionePeriodo(?float $valore, string $unita): ?string
    {
        if ($valore === null) {
            return null;
        }

        return ($valore >= 0 ? '+' : '').number_format($valore, 2, ',', '.').' '.$unita;
    }

    /** @return array<int, string> */
    protected static function operazioniBrevi(LetturaCasetta $lettura): array
    {
        return collect([
            'controllo_pulizia' => 'Pulizia',
            'sanificazione' => 'Sanificazione',
            'ricarica_co2' => 'CO2',
            'sostituzione_filtro' => 'Filtro',
        ])
            ->filter(fn (string $breve, string $colonna) => (bool) $lettura->{$colonna})
            ->values()
            ->all();
    }

    protected static function statoFiltro(LetturaCasetta $lettura): ?string
    {
        $manca = $lettura->mancaAlFiltro();

        if ($manca === null) {
            return null;
        }

        $unita = $lettura->unitaBreve();

        return $manca <= 0
            ? 'da cambiare ('.number_format(abs($manca), 0, ',', '.')." {$unita} oltre)"
            : 'fra '.number_format($manca, 0, ',', '.')." {$unita}";
    }

    protected static function coloreFiltro(LetturaCasetta $lettura): ?string
    {
        $manca = $lettura->mancaAlFiltro();
        $autonomia = (float) ($lettura->machineUnit->filtro_ogni ?? 0);

        if ($manca === null) {
            return null;
        }

        if ($manca <= 0) {
            return 'danger';
        }

        // L'ultimo decimo dell'autonomia: il momento di caricare il filtro
        // sul furgone prima di partire, non quello di tornare indietro.
        return $autonomia > 0 && $manca <= $autonomia / 10 ? 'warning' : 'success';
    }
}
