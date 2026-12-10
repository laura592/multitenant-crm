<?php

namespace App\Filament\Resources;

use App\Filament\Actions\ConfigureMachineAction;
use App\Filament\Forms\Components\AllegatiEmail;
use App\Filament\Resources\ContrattoAssistenzaResource\Pages;
use App\Mail\ContrattoAssistenzaMail;
use App\Models\ContrattoAssistenza;
use App\Models\Customer;
use App\Models\MachineUnit;
use App\Models\OffertaCaffe;
use App\Models\Product;
use App\Support\Assistenza\ContrattoAssistenza as Tariffa;
use App\Support\Assistenza\ContrattoAssistenzaPdf;
use App\Support\DisplayName;
use App\Support\Pdf\OffertaCaffePdf;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/**
 * I contratti di assistenza firmati: Full-Service ed Easy-Service.
 *
 * Prima di questa pagina un contratto esisteva solo come una colonna dentro
 * una riga di preventivo. Si sceglieva il tipo, il programma calcolava il
 * canone, stampava il PDF da far firmare — e li' finiva. Un preventivo
 * accettato nessuno lo riapre piu', quindi non c'era modo di sapere quali
 * contratti fossero attivi, dove fosse la copia firmata, ne' quando tornare
 * a fatturare il canone, che si paga ogni anno (Laura, 01/12/2026).
 *
 * Il contratto nasce quando torna indietro firmato, non all'accettazione del
 * preventivo: si registra dal preventivo stesso, con l'azione "Contratto
 * firmato" sulla riga della macchina, che porta qui dentro cliente,
 * macchina, tipo e canone gia' compilati.
 */
class ContrattoAssistenzaResource extends Resource
{
    protected static ?string $model = ContrattoAssistenza::class;

    // Senza, Filament farebbe "contratto-assistenzas".
    protected static ?string $slug = 'contratti-assistenza';

    // Il nome italiano della relazione su Tenant: Filament se lo costruisce
    // da solo al plurale inglese ("contrattoAssistenzas") e senza questa riga
    // il pulsante "Crea" moriva con un 500, anche se l'ELENCO funzionava --
    // lo stesso inciampo delle casette dell'acqua (vedi Tenant::categories()).
    protected static ?string $tenantRelationshipName = 'contrattiAssistenza';

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationGroup = 'Vendite';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Contratti di assistenza';

    protected static ?string $modelLabel = 'Contratto di assistenza';

    protected static ?string $pluralModelLabel = 'Contratti di assistenza';

    // Senza, Filament mette la maiuscola a ogni parola e nelle briciole di
    // pane esce "Contratti Di Assistenza".
    protected static ?string $breadcrumb = 'Contratti di assistenza';

    /**
     * Quanti ne aspettano la fattura del canone: e' l'unico numero per cui
     * vale la pena un pallino sul menu, perche' un canone non fatturato non
     * se ne accorge nessuno.
     */
    public static function getNavigationBadge(): ?string
    {
        $quanti = ContrattoAssistenza::daFatturareQuery()->get()
            ->filter(fn (ContrattoAssistenza $c) => $c->daFatturare())
            ->count();

        return $quanti > 0 ? (string) $quanti : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            // La stessa striscia che apre il preventivo (QuoteResource::form).
            // Laura: "dovrebbe assomigliare di piu' alla pagina dei
            // preventivi" (04/12/2026). Non e' una questione di gusto: su
            // un contratto si entra per sapere a colpo d'occhio di chi e',
            // su che macchina, a che punto e' e quanto vale -- e finora
            // bisognava leggersi tutta la pagina per metterlo insieme.
            //
            // Qui dentro ci sta anche il confronto fra i due canoni, che
            // prima stava piu' in basso: e' l'unica cosa che si guarda
            // davvero, e ripeterla in due punti della stessa pagina
            // sarebbe scriverla due volte.
            Forms\Components\Section::make('Panoramica rapida')
                ->columns(5)
                ->columnSpanFull()
                ->extraAttributes([
                    'class' => 'fi-quick-overview rounded-2xl border border-slate-200 bg-gradient-to-br from-slate-50 via-white to-sky-50 shadow-sm',
                ])
                ->schema([
                    Forms\Components\Placeholder::make('riepilogo_cliente')
                        ->label('Cliente')
                        ->content(fn (?ContrattoAssistenza $record, Forms\Get $get) => static::nomeCliente($record, $get)),
                    Forms\Components\Placeholder::make('riepilogo_macchina')
                        ->label('Macchina')
                        ->content(fn (?ContrattoAssistenza $record, Forms\Get $get) => new HtmlString(
                            e($get('descrizione') ?: '—')
                            .($record?->machineUnit?->serial_number
                                ? '<br><span style="opacity:.65;font-size:.75rem;">matricola '.e($record->machineUnit->serial_number).'</span>'
                                : '')
                        )),
                    Forms\Components\Placeholder::make('riepilogo_stato')
                        ->label('Stato')
                        ->content(fn (?ContrattoAssistenza $record) => new HtmlString(
                            '<span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">'
                            .e($record ? ucfirst($record->stato()) : 'Nuovo')
                            .'</span>'
                        )),
                    Forms\Components\Placeholder::make('riepilogo_base')
                        ->label('Base di listino')
                        ->content(fn (Forms\Get $get) => new HtmlString(
                            '<span class="text-lg font-bold text-primary-600 dark:text-primary-400">'
                            .(static::base($get) > 0 ? '€ '.number_format(static::base($get), 2, ',', '.') : '—')
                            .'</span>'
                        )),
                    Forms\Components\Placeholder::make('riepilogo_canoni')
                        ->label('Canone annuo')
                        ->content(fn (Forms\Get $get) => static::canoni($get)),
                ]),

            Forms\Components\Section::make('Di chi e di che macchina')
                ->columns(2)
                ->extraAttributes([
                    'class' => 'rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-950',
                ])
                ->schema([
                    Forms\Components\Select::make('customer_id')
                        ->label('Cliente')
                        // In anagrafica c'e' chi la ragione sociale non ce
                        // l'ha (le iscrizioni dal sito nascono con la sola
                        // email): un'etichetta nulla fa morire la tendina con
                        // un TypeError, quindi si ripiega sull'email e, se
                        // manca anche quella, sulla parola "senza nome".
                        ->options(fn () => static::etichette(Customer::query()->orderBy('company_name')->limit(400)->get()))
                        ->getSearchResultsUsing(fn (string $search) => static::etichette(
                            Customer::query()
                                ->where(fn (Builder $q) => $q->where('company_name', 'like', "%{$search}%")
                                    ->orWhere('emails', 'like', "%{$search}%"))
                                ->orderBy('company_name')
                                ->limit(50)
                                ->get()
                        ))
                        ->getOptionLabelUsing(fn ($value) => static::etichette(Customer::query()->whereKey($value)->get())[$value] ?? null)
                        ->searchable()
                        ->required(),
                    Forms\Components\Select::make('machine_unit_id')
                        ->label('Macchina')
                        ->helperText('La matricola coperta dal contratto. Si può lasciare vuota se la macchina non è ancora censita.')
                        ->options(fn () => MachineUnit::query()
                            ->whereNotNull('serial_number')
                            ->orderByDesc('created_at')
                            ->limit(200)
                            ->get()
                            ->mapWithKeys(fn (MachineUnit $m) => [$m->id => trim($m->serial_number.' — '.($m->model_name ?: ''), ' —')])
                            ->all())
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search) => MachineUnit::query()
                            ->where('serial_number', 'like', "%{$search}%")
                            ->limit(50)
                            ->get()
                            ->mapWithKeys(fn (MachineUnit $m) => [$m->id => trim($m->serial_number.' — '.($m->model_name ?: ''), ' —')])
                            ->all())
                        ->getOptionLabelUsing(fn ($value) => MachineUnit::query()->whereKey($value)->value('serial_number')),
                ]),

            // Il canone e' una percentuale del listino, quindi la domanda
            // vera non e' "quanto costa" ma "di cosa e' fatta la macchina".
            // Prima c'era una sola casella "Base di listino" da riempire a
            // mano: il totale si vedeva, il conto da cui usciva no, e per il
            // contratto di Menardi le sei voci sono state sommate fuori dal
            // programma (Laura, 04/12/2026). Come nel noleggio operativo, il
            // numero si ricostruisce dagli ingredienti.
            Forms\Components\Section::make('Com\'è fatta la macchina')
                ->extraAttributes([
                    'class' => 'rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-950',
                ])
                ->description('Le voci del listino ufficiale Franke su cui si calcola il canone. La loro somma è la base di listino.')
                // Lo stesso configuratore del preventivo: famiglia,
                // variante, un passo per slot. Scriverle a una a una si puo'
                // ancora — serve per le macchine che a catalogo non ci sono,
                // come la A400 di Menardi, la cui configurazione e' arrivata
                // dalla proforma Franke — ma non e' piu' la strada
                // obbligata (Laura, 04/12/2026).
                ->headerActions([
                    ConfigureMachineAction::perContratto(),
                ])
                ->schema([
                    Forms\Components\TextInput::make('descrizione')
                        ->label('Oggetto del contratto')
                        ->helperText('Come comparirà sul contratto, es. "Franke A400 FM CM con unità di raffreddamento SU05 CM".')
                        ->maxLength(255)
                        ->columnSpanFull(),
                    // Elementi e sotto-elementi, come le righe di un
                    // preventivo: la macchina e', sotto di lei, le sue
                    // opzioni (Laura, 04/12/2026). Prima era una lista
                    // piatta in cui la macchina e un paio di piedini
                    // stavano sullo stesso piano, e di una configurazione
                    // da sette voci non si capiva piu' com'era fatta.
                    Forms\Components\Repeater::make('configurazione')
                        ->label('Macchine')
                        ->addActionLabel('Aggiungi una macchina')
                        // Senza, il confronto fra i due canoni in cima non
                        // si aggiorna mentre si compila: Filament ricalcola i
                        // Placeholder solo quando qualcosa e' live.
                        ->live()
                        ->defaultItems(0)
                        ->collapsible()
                        ->collapsed(fn (string $operation): bool => $operation === 'edit')
                        ->itemLabel(fn (array $state): ?string => static::etichettaMacchina($state))
                        ->schema([
                            Forms\Components\Grid::make(12)->schema(static::campiVoce(macchina: true)),
                            // Le opzioni della macchina sopra. Annidato e
                            // non una colonna "appartiene a": chi guarda
                            // deve vedere la gerarchia, non ricostruirla.
                            Forms\Components\Repeater::make('opzioni')
                                ->label('Opzioni di questa macchina')
                                ->addActionLabel('Aggiungi un\'opzione')
                                ->live()
                                ->defaultItems(0)
                                ->collapsible()
                                ->collapsed(fn (string $operation): bool => $operation === 'edit')
                                ->itemLabel(fn (array $state): ?string => filled($state['voce'] ?? null)
                                    ? $state['voce'].' — € '.number_format((float) ($state['prezzo'] ?? 0), 2, ',', '.')
                                    : null)
                                ->schema([
                                    Forms\Components\Grid::make(12)->schema(static::campiVoce(macchina: false)),
                                ])
                                ->columnSpanFull(),
                        ])
                        ->columnSpanFull(),
                ]),

            Forms\Components\Section::make('I due contratti')
                ->columns(3)
                ->extraAttributes([
                    'class' => 'rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-950',
                ])
                ->schema([
                    // Il confronto fra i due canoni NON sta piu' qui: e' la
                    // prima cosa che si guarda, quindi e' salito nella
                    // Panoramica rapida in cima. Tenerlo anche qui vorrebbe
                    // dire scrivere lo stesso numero due volte nella stessa
                    // pagina, ed e' il difetto che l'avevamo gia' tolto
                    // dalla scheda del preventivo.
                    Forms\Components\Select::make('tipo')
                        ->label('Tipo')
                        ->helperText('Vuoto se sono partite tutte e due le bozze e il cliente deve ancora scegliere. Finché non c\'è una firma il canone non si fattura comunque.')
                        ->placeholder('Non ancora scelto')
                        ->options(fn (Forms\Get $get) => collect(Tariffa::TIPI)
                            ->map(function (array $t) use ($get) {
                                $canone = static::base($get) * $t['percentuale'] / 100;

                                return $t['nome'].' ('.(int) $t['percentuale'].'%)'
                                    .($canone > 0 ? ' — € '.number_format($canone, 2, ',', '.').'/anno' : '');
                            })
                            ->all())
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                            if ($state && ! $get('canone')) {
                                $set('canone', round(static::base($get) * Tariffa::percentuale($state) / 100, 2));
                            }
                        }),
                    Forms\Components\TextInput::make('canone')
                        ->label('Canone annuo')
                        ->helperText('Quello concordato alla firma: il contratto lo lega al listino in vigore quel giorno.')
                        ->numeric()
                        ->prefix('€')
                        ->required(fn (Forms\Get $get): bool => filled($get('tipo'))),
                    // Con le voci elencate non si vede: il totale sta in
                    // cima, in evidenza, e qui restava una casella grigia
                    // che ripeteva lo stesso numero senza potersi toccare.
                    // Nascosta non si perde: il modello la ricalcola dalla
                    // configurazione a ogni salvataggio.
                    Forms\Components\TextInput::make('base_listino')
                        ->label('Base di listino')
                        ->helperText('Senza voci elencate la si scrive a mano.')
                        ->numeric()
                        ->prefix('€')
                        ->visible(fn (Forms\Get $get): bool => blank(array_filter((array) $get('configurazione')))),
                    Forms\Components\DatePicker::make('decorrenza')
                        ->label('Decorrenza')
                        ->helperText('La data di attivazione: da qui partono l\'anno di contratto e tutti i rinnovi.')
                        ->required()
                        ->default(now()),
                    Forms\Components\DatePicker::make('firmato_il')
                        ->label('Firmato il'),
                    Forms\Components\Toggle::make('doppia_firma')
                        ->label('Firmato anche il riquadro artt. 1341-1342')
                        ->helperText('La seconda firma in fondo al contratto. Senza, il rinnovo automatico, gli interessi di mora e il foro non sono opponibili.')
                        ->inline(false),
                    Forms\Components\FileUpload::make('copia_firmata_path')
                        ->label('Copia firmata')
                        ->helperText('Il PDF o la scansione che è tornata indietro.')
                        ->disk('local')
                        ->visibility('private')
                        ->directory('contratti-assistenza/copie-firmate')
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                        ->downloadable()
                        ->columnSpanFull(),
                    // Il campo qui sopra salva sul disco privato, che non sa
                    // costruire URL: l'anteprima di Filament resta muta e il
                    // file sembra non esserci. Il link vero sta qui.
                    Forms\Components\Placeholder::make('copia_firmata_link')
                        ->label('')
                        ->visible(fn (?ContrattoAssistenza $record): bool => (bool) $record?->copia_firmata_path)
                        ->content(fn (?ContrattoAssistenza $record) => new HtmlString(
                            '<a class="text-primary-600 underline" target="_blank" href="'
                            .e(route('contratti-assistenza.copia-firmata', $record)).'">Apri la copia firmata</a>'
                        ))
                        ->columnSpanFull(),
                    // Firmato dal link: la copia sta sul disco privato e si
                    // apre dalla rotta, non da /storage.
                    Forms\Components\Placeholder::make('firma_online')
                        ->label('Firmato online')
                        ->visible(fn (?ContrattoAssistenza $record): bool => (bool) $record?->firmatoOnline())
                        ->content(fn (?ContrattoAssistenza $record) => new HtmlString(
                            e($record->firma_nome).', '.e($record->firma_luogo).', il '
                            .$record->firmato_online_at?->timezone(config('app.timezone'))->format('d/m/Y \a\l\l\e H:i')
                            .' (IP '.e($record->firma_ip).') · <a class="text-primary-600 underline" target="_blank" href="'
                            .e(route('contratti-assistenza.firmato', $record)).'">Scarica il contratto firmato</a>'
                        ))
                        ->columnSpanFull(),
                    Forms\Components\Placeholder::make('link_firma')
                        ->label('Link per la firma')
                        ->visible(fn (?ContrattoAssistenza $record): bool => (bool) $record?->public_token && $record->proposta())
                        ->content(fn (?ContrattoAssistenza $record) => new HtmlString(
                            '<a class="text-primary-600 underline" target="_blank" href="'.e($record->linkFirma()).'">'
                            .e($record->linkFirma()).'</a>'
                            .($record->client_view_count ? ' · aperto '.$record->client_view_count.' volte, l\'ultima il '
                                .$record->client_last_viewed_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') : ' · non ancora aperto')
                        ))
                        ->columnSpanFull(),
                ]),

            Forms\Components\Section::make('Vita del contratto')
                ->columns(3)
                ->extraAttributes([
                    'class' => 'rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-950',
                ])
                ->schema([
                    Forms\Components\DatePicker::make('fatturato_fino_al')
                        ->label('Canone fatturato fino al')
                        ->helperText('Si aggiorna a ogni fattura del canone: è questa data che accende l\'avviso.'),
                    Forms\Components\DatePicker::make('disdetto_il')
                        ->label('Disdetto il'),
                    Forms\Components\Select::make('disdetta_mezzo')
                        ->label('Disdetta arrivata per')
                        ->helperText('Il contratto accetta solo questi due.')
                        ->options(['pec' => 'PEC', 'raccomandata' => 'Raccomandata A/R'])
                        ->visible(fn (Forms\Get $get) => filled($get('disdetto_il'))),
                    Forms\Components\Textarea::make('note')
                        ->label('Note')
                        ->rows(2)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('decorrenza', 'desc')
            // Quattro colonne al posto di undici. Le undici non ci stavano:
            // a schermo intero lo Stato era gia' tagliato a meta' e le tre
            // spunte, i pulsanti e tutto il resto finivano oltre il bordo —
            // cioe' proprio le cose per cui si apre questa pagina. Il
            // criterio e' quello dei noleggi: una colonna per ogni domanda
            // che ci si fa scorrendo l'elenco (chi e', quanto vale, a che
            // punto e', cosa devo fare), e il contorno accorpato nella
            // description sotto la colonna principale invece che in colonne
            // sue (Laura, 04/12/2026).
            ->columns([
                // Cliente, macchina e matricola sono l'identita' della riga:
                // una cosa sola, non tre colonne. Niente ->wrap() per la
                // stessa ragione dei noleggi: "Hotel Rose & Crown Societa' a
                // Responsabilita' Limitata Semplificata" si spezzava su sei
                // righe e da sola decideva l'altezza di tutta la riga.
                Tables\Columns\TextColumn::make('customer.company_name')
                    ->label('Cliente')
                    ->weight('medium')
                    ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state) ?: $state)
                    ->limit(30)
                    ->tooltip(fn (ContrattoAssistenza $record) => static::perEsteso($record))
                    ->description(fn (ContrattoAssistenza $record) => static::oggetto($record))
                    ->sortable()
                    // Si cerca quello che si legge: oggetto e matricola non
                    // hanno piu' una colonna, ma restano cercabili da qui,
                    // perche' la matricola e' il modo in cui un contratto si
                    // ritrova quando chiama il tecnico.
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->whereHas('customer', fn ($q) => $q->where('company_name', 'like', '%'.$search.'%'))
                        ->orWhere('descrizione', 'like', '%'.$search.'%')
                        ->orWhereHas('machineUnit', fn ($q) => $q->where('serial_number', 'like', '%'.$search.'%'))),
                // Il numero che conta cambia col momento del contratto: a
                // tipo scelto e' il canone, su una proposta e' la base di
                // listino — l'unico importo che esiste finche' il cliente non
                // decide. Prima la colonna Canone restava vuota proprio sulle
                // righe che saranno la maggioranza, e i 14.465 euro su cui si
                // sta trattando non si leggevano da nessuna parte.
                Tables\Columns\TextColumn::make('canone')
                    ->label('Canone annuo')
                    // "da scegliere" e' lo stato, non un ->placeholder():
                    // Filament il placeholder lo mette AL POSTO della cella,
                    // descrizione compresa, e la base di listino sulle
                    // proposte — l'unica cosa che su quelle righe c'e' — non
                    // si vedeva piu'.
                    ->state(fn (ContrattoAssistenza $record) => $record->canone === null
                        ? 'da scegliere'
                        : static::euro((float) $record->canone))
                    ->color(fn (ContrattoAssistenza $record) => $record->canone === null ? 'gray' : null)
                    ->description(fn (ContrattoAssistenza $record) => static::sottoCanone($record))
                    ->sortable(),
                // Un badge solo. Prima ce n'erano due — tipo e stato — e si
                // facevano concorrenza: "Full-Service" in verde accanto a
                // "proposto" diceva che era tutto a posto su un contratto che
                // nessuno aveva firmato. Il tipo adesso sta sotto il canone,
                // dove serve a spiegare l'importo.
                Tables\Columns\TextColumn::make('stato')
                    ->label('Stato')
                    ->badge()
                    ->state(fn (ContrattoAssistenza $record) => $record->stato())
                    // Sotto, la data che quello stato rende importante. La
                    // colonna "Prossimo rinnovo" e' sparita qui dentro: da
                    // sola scriveva una scadenza e un "anno 1" anche sulle
                    // bozze, cioe' annunciava il rinnovo di un contratto che
                    // non esiste ancora.
                    ->description(fn (ContrattoAssistenza $record) => static::sottoStato($record))
                    ->color(fn (string $state) => match ($state) {
                        'attivo' => 'success',
                        'in scadenza' => 'warning',
                        'disdetto', 'terminato' => 'gray',
                        'bozza' => 'gray',
                        'proposto' => 'info',
                        // "firma da registrare" cadeva nel default e usciva
                        // rosso acceso, forte come un errore: ma e' solo un
                        // contratto rientrato a cui manca una data, non un
                        // guaio. Il rosso resta per gli stati imprevisti,
                        // che a quel punto un guaio lo sono davvero.
                        'firma da registrare' => 'warning',
                        default => 'danger',
                    }),
                // Quello che resta da fare su quella riga, detto a parole e
                // in un posto solo. Prima erano tre colonne di icone —
                // canone da fatturare, copia firmata, 2ª firma — cioe' tre
                // spunte da decodificare, e due di quelle su una proposta non
                // vogliono dire niente: non c'e' ancora una firma di cui
                // chiedere la copia. Il canone sta sopra perche' sono soldi
                // non fatturati; le carte si sistemano con calma.
                Tables\Columns\TextColumn::make('da_fare')
                    ->label('Da fare')
                    // Sotto il medio sparisce, come la provincia nei noleggi:
                    // su un telefono ci stanno tre colonne, e le tre sono
                    // chi e', quanto vale e a che punto e'. Le cose da fare
                    // si vedono comunque dai pulsanti in fondo alla riga.
                    ->visibleFrom('md')
                    ->state(fn (ContrattoAssistenza $record) => static::daFare($record)[0] ?? null)
                    ->description(fn (ContrattoAssistenza $record) => static::daFare($record)[1] ?? null)
                    // Il colore lo decide il canone: le carte mancanti sono
                    // una nota, non un allarme, e in arancione griderebbero
                    // quanto una fattura non emessa.
                    ->color(fn (ContrattoAssistenza $record) => $record->daFatturare() ? 'warning' : 'gray')
                    ->icon(fn (ContrattoAssistenza $record) => $record->daFatturare()
                        ? 'heroicon-m-exclamation-circle'
                        : null)
                    ->placeholder('—')
                    ->tooltip(fn (ContrattoAssistenza $record) => $record->doppia_firma
                        ? null
                        : 'Il riquadro degli artt. 1341-1342: senza la seconda firma il rinnovo automatico non è opponibile.'),
                // Serve a rileggere un contratto vecchio, non a scorrere
                // l'elenco: su una proposta la decorrenza e' una data
                // ipotetica, e su un contratto attivo quella che si guarda e'
                // il rinnovo, che sta sotto lo stato.
                Tables\Columns\TextColumn::make('decorrenza')
                    ->label('Decorrenza')
                    ->date('d/m/Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                // La divisione vera dell'elenco non e' Full contro Easy: e'
                // quello che il cliente deve ancora decidere contro quello
                // che e' gia' firmato. Le due meta' si leggono in modi
                // diversi, e finche' stanno insieme meta' delle righe sembra
                // sempre incompleta.
                Tables\Filters\SelectFilter::make('situazione')
                    ->label('Situazione')
                    ->options([
                        'proposte' => 'Solo le proposte',
                        'firmati' => 'Solo i firmati',
                    ])
                    // Le stesse due condizioni di proposta(), in SQL: senza
                    // firma e senza copia rientrata.
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'proposte' => $query->whereNull('firmato_il')->whereNull('copia_firmata_path')->whereNull('firmato_pdf_path'),
                        'firmati' => $query->where(fn (Builder $q) => $q
                            ->whereNotNull('firmato_il')
                            ->orWhereNotNull('copia_firmata_path')
                            ->orWhereNotNull('firmato_pdf_path')),
                        default => $query,
                    }),
                Tables\Filters\SelectFilter::make('tipo')
                    ->label('Tipo')
                    ->options(collect(Tariffa::TIPI)->map(fn (array $t) => $t['nome'])->all()),
                Tables\Filters\Filter::make('da_fatturare')
                    ->label('Col canone da fatturare')
                    ->query(fn (Builder $query) => $query
                        ->whereNull('disdetto_il')
                        ->whereKey(ContrattoAssistenza::daFatturareQuery()->get()
                            ->filter(fn (ContrattoAssistenza $c) => $c->daFatturare())
                            ->modelKeys())),
                Tables\Filters\Filter::make('senza_copia')
                    ->label('Senza copia firmata')
                    ->query(fn (Builder $query) => $query->whereNull('copia_firmata_path')->whereNull('firmato_pdf_path')),
                Tables\Filters\Filter::make('senza_seconda_firma')
                    ->label('Senza la seconda firma')
                    ->query(fn (Builder $query) => $query->where('doppia_firma', false)),
                Tables\Filters\TrashedFilter::make(),
            ])
            ->actions([
                // Partono tutte e due insieme: il cliente sceglie rimandando
                // indietro quella che preferisce, e con loro puo' viaggiare
                // l'offerta caffe', perche' al cliente arriva una mail sola
                // (Laura, 04/12/2026).
                Tables\Actions\Action::make('manda_bozze')
                    ->label('Manda le bozze')
                    // Solo l'icona: due pulsanti con la scritta erano larghi
                    // quanto una colonna e la spingevano fuori dallo schermo.
                    // Si escludono a vicenda — una proposta si manda, un
                    // contratto si fattura — quindi su ogni riga se ne vede
                    // comunque una sola, e il tooltip dice cos'e'.
                    ->iconButton()
                    ->tooltip('Manda al cliente le due bozze di contratto')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('primary')
                    ->visible(fn (ContrattoAssistenza $record) => $record->proposta())
                    ->modalHeading('Manda al cliente le due bozze di contratto')
                    ->modalSubmitActionLabel('Invia')
                    ->form(fn (ContrattoAssistenza $record) => static::formInvio($record))
                    ->action(fn (ContrattoAssistenza $record, array $data) => static::invia($record, $data)),
                Tables\Actions\Action::make('fatturato')
                    ->label('Fatturato')
                    ->iconButton()
                    ->tooltip('Segna come fatturato il canone di quest\'anno')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (ContrattoAssistenza $record) => $record->daFatturare())
                    ->requiresConfirmation()
                    ->modalDescription(fn (ContrattoAssistenza $record) => 'Segna come fatturata l\'annualità che scade il '
                        .$record->prossimaScadenza()->format('d/m/Y').'. Non emette nessuna fattura: aggiorna solo la data.')
                    ->action(fn (ContrattoAssistenza $record) => $record->update([
                        'fatturato_fino_al' => $record->prossimaScadenza(),
                    ])),
                // Come nei noleggi: in riga restano le due azioni che fanno
                // avanzare il contratto — e si escludono a vicenda, una
                // proposta si manda e un contratto si fattura — mentre
                // modifica e cancellazione vanno sotto i tre puntini.
                // Quattro pulsanti in fila erano larghi quanto tre colonne e
                // spingevano lo stato fuori dallo schermo.
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\EditAction::make()
                        ->color('gray'),
                    Tables\Actions\DeleteAction::make()
                        ->color('gray'),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                    Tables\Actions\RestoreBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('Nessun contratto di assistenza')
            ->emptyStateDescription('Si parte da qui: si elenca com\'è fatta la macchina, si guardano i due canoni e si mandano al cliente tutte e due le bozze. Il tipo lo sceglie lui, rimandandone indietro una firmata.');
    }

    /** Gli importi dell'elenco si scrivono all'italiana: € 14.465,00. */
    protected static function euro(float $importo): string
    {
        return '€ '.number_format($importo, 2, ',', '.');
    }

    /**
     * Di che macchina si parla, sotto il nome del cliente: un cliente puo'
     * avere piu' di un contratto, e il nome da solo non basta a riconoscere
     * la riga.
     *
     * Tagliata, perche' il modello completo di una Franke arriva a quaranta
     * caratteri e da solo allargava la colonna fino a spingere i pulsanti
     * fuori dallo schermo. Quello che si guarda scorrendo l'elenco e' il
     * locale in fondo ("— bar hall"), quindi si taglia nel mezzo del codice.
     */
    protected static function oggetto(ContrattoAssistenza $record): ?string
    {
        return str($record->descrizione ?: '')->limit(34)->toString() ?: null;
    }

    /**
     * Il per esteso, nel tooltip: la ragione sociale intera e la matricola.
     *
     * La matricola non sta in colonna per la stessa ragione per cui nei
     * noleggi non ci sta l'indirizzo: tredici cifre sono la cosa piu' larga
     * della tabella e non rispondono a nessuna domanda che ci si faccia
     * scorrendo l'elenco — la macchina si riconosce dal modello e dal
     * locale. Per ritrovarla da una matricola c'e' la ricerca, che la legge.
     */
    protected static function perEsteso(ContrattoAssistenza $record): ?string
    {
        $matricola = $record->machineUnit?->serial_number;

        $pezzi = array_filter([
            DisplayName::titleCase($record->customer?->company_name),
            $record->descrizione,
            filled($matricola) ? 'matr. '.$matricola : null,
        ]);

        return $pezzi === [] ? null : implode(' · ', $pezzi);
    }

    /**
     * Da dove viene l'importo: la tariffa scelta, o — se il cliente non ha
     * ancora scelto — la base di listino su cui si stanno calcolando tutti e
     * due i canoni.
     */
    protected static function sottoCanone(ContrattoAssistenza $record): ?string
    {
        if ($record->tipo !== null) {
            $tipo = (string) $record->tipo;

            return Tariffa::nome($tipo).' · '.(int) Tariffa::percentuale($tipo).'% del listino';
        }

        $base = (float) $record->base_listino;

        return $base > 0 ? 'su '.static::euro($base).' di listino' : null;
    }

    /**
     * La data che quello stato rende importante, e nessun'altra.
     *
     * Una proposta non ha un rinnovo ne' una scadenza: ha una data d'invio, e
     * finche' resta senza risposta e' quella l'unica cosa da sapere. Scrivere
     * una scadenza anche li' era il difetto piu' grosso della vecchia
     * tabella.
     */
    protected static function sottoStato(ContrattoAssistenza $record): ?string
    {
        return match ($record->stato()) {
            'bozza' => 'ancora da mandare',
            'proposto' => $record->proposta_inviata_il === null
                ? null
                : 'inviata il '.$record->proposta_inviata_il->format('d/m/Y'),
            'firma da registrare' => 'manca la data di firma',
            'disdetto' => $record->disdetto_il === null
                ? null
                : 'dal '.$record->disdetto_il->format('d/m/Y'),
            'terminato' => 'quinto anno compiuto',
            // Attivo e in scadenza: qui il rinnovo c'e' davvero.
            default => 'rinnovo '.$record->prossimaScadenza()->format('d/m/Y')
                .' · anno '.$record->annoInCorso(),
        };
    }

    /**
     * Quello che resta da fare su un contratto, in ordine di urgenza: prima
     * i soldi, poi la carta. La prima voce finisce in colonna, la seconda
     * nella riga sotto — se ce n'e' una terza non esiste, sono solo queste.
     *
     * @return array<int, string>
     */
    protected static function daFare(ContrattoAssistenza $record): array
    {
        $cose = [];

        if ($record->daFatturare()) {
            $cose[] = 'emettere il canone';
        }

        $carte = static::carteMancanti($record);

        if ($carte !== null) {
            $cose[] = $carte;
        }

        return $cose;
    }

    /**
     * Cosa manca negli allegati, detto a parole. Su una proposta non manca
     * niente: non c'e' ancora una firma di cui chiedere la copia.
     */
    protected static function carteMancanti(ContrattoAssistenza $record): ?string
    {
        if ($record->proposta()) {
            return null;
        }

        $mancano = [];

        if (! $record->haCopiaFirmata()) {
            $mancano[] = 'la copia firmata';
        }

        if (! $record->doppia_firma) {
            $mancano[] = 'la 2ª firma';
        }

        return match (count($mancano)) {
            0 => null,
            1 => 'manca '.$mancano[0],
            default => 'mancano copia e 2ª firma',
        };
    }

    /**
     * Il modulo d'invio: a chi va, cosa parte, cosa c'e' scritto.
     *
     * @return array<int, Forms\Components\Component>
     */
    protected static function formInvio(ContrattoAssistenza $record): array
    {
        return [
            Forms\Components\TextInput::make('recipient_email')
                ->label('Destinatario')
                ->email()
                ->required()
                ->default(fn () => $record->customer?->primaryEmail()),
            Forms\Components\TextInput::make('cc_email')
                ->label('CC (opzionale)')
                ->email()
                ->helperText('I destinatari fissi dei preventivi (Impostazioni > Notifiche) ricevono comunque una copia.'),
            // Qui si attaccano le offerte caffe': sono gia' documenti
            // numerati del cliente, e rifarle a mano come allegato sciolto
            // vorrebbe dire due versioni della stessa offerta in giro.
            Forms\Components\Select::make('offerte_caffe')
                ->label('Allega anche un\'offerta caffè')
                ->multiple()
                ->options(fn () => OffertaCaffe::query()
                    ->where('customer_id', $record->customer_id)
                    ->latest('date')
                    ->get()
                    ->mapWithKeys(fn (OffertaCaffe $o) => [$o->id => $o->etichetta()])
                    ->all())
                ->placeholder('Nessuna')
                ->live()
                ->columnSpanFull(),
            Forms\Components\FileUpload::make('altri_allegati')
                ->label('Altri allegati')
                ->multiple()
                ->disk('local')
                ->directory('tmp-allegati-contratti')
                ->acceptedFileTypes(['application/pdf'])
                ->live()
                ->columnSpanFull(),
            // Spento di default, come sui preventivi dal 26/11/2026: col
            // solo link il cliente firma online e si sa quando apre la
            // pagina, mentre di un PDF in allegato non si sa niente. Acceso
            // torna la coppia di contratti attaccata alla mail, per chi
            // preferisce stampare.
            Forms\Components\Toggle::make('allega_pdf')
                ->label('Allega anche i PDF dei contratti')
                ->helperText('Spento, il cliente li apre e li firma dalla sua pagina e sappiamo quando lo fa. Acceso, viaggiano in allegato e di aperture non si sa niente.')
                ->default(false)
                ->live(),
            AllegatiEmail::make(fn (Forms\Get $get) => static::nomiAllegati($record, (bool) $get('allega_pdf'), (array) $get('offerte_caffe'), (array) $get('altri_allegati'))),
            Forms\Components\RichEditor::make('custom_message')
                ->label('Testo email (modificabile)')
                ->toolbarButtons(['bold', 'italic', 'bulletList', 'orderedList', 'link', 'undo', 'redo'])
                ->default(fn () => static::testoEmail($record))
                ->columnSpanFull(),
        ];
    }

    /**
     * Il testo di partenza: i due canoni scritti per esteso, perche' il
     * cliente deve poter scegliere leggendo la mail, non aprendo due PDF.
     */
    protected static function testoEmail(ContrattoAssistenza $record): string
    {
        $nome = DisplayName::titleCase($record->customer?->company_name) ?: 'Cliente';
        $euro = fn (?float $n) => '€ '.number_format((float) $n, 2, ',', '.');

        $tipi = $record->tipiDaFirmare();
        $due = count($tipi) > 1;

        $righe = ['<p>Gentile '.e($nome).',</p>'];
        // Non si nomina l'allegato: i PDF partono solo se glielo si chiede
        // nel modulo d'invio, mentre il link sotto c'e' sempre.
        $righe[] = '<p>le proponiamo '.($due ? 'i due contratti' : 'il contratto').' di assistenza Franke'
            .($record->descrizione ? ' per '.e($record->descrizione) : '').'.</p>';
        $righe[] = '<ul>';

        foreach (array_intersect_key($record->opzioni(), array_flip($tipi)) as $opzione) {
            $righe[] = '<li><strong>'.e($opzione['nome']).'</strong> — '
                .(int) $opzione['percentuale'].'% del valore di listino, '
                .$euro($opzione['canone']).' + IVA all\'anno'
                .($opzione['tipo'] === Tariffa::EASY ? ', attivabile dal secondo anno, alla scadenza della garanzia' : '')
                .'.</li>';
        }

        $righe[] = '</ul>';
        // Il link per firmare lo aggiunge la mail stessa, sotto questo testo.
        $righe[] = '<p>'.($due ? 'Può scegliere quello che preferisce e firmarlo' : 'Può firmarlo')
            .' direttamente online, dal pulsante qui sotto. Se preferisce la carta, basta stamparlo, '
            .'firmarlo e rimandarcelo: sull\'ultima pagina ci sono due firme, servono entrambe.</p>';
        $righe[] = '<p>Restiamo a disposizione per qualsiasi chiarimento.</p>';
        $righe[] = '<p>Grazie,<br>'.e($record->tenant?->legal_name ?: ($record->tenant?->name ?: config('app.name'))).'</p>';

        return implode('', $righe);
    }

    /**
     * I nomi dei file che partono, per il riquadro "In allegato".
     *
     * @param  array<int, string>  $offerte
     * @param  array<int|string, mixed>  $altri
     * @return array<int, string>
     */
    protected static function nomiAllegati(ContrattoAssistenza $record, bool $conPdf, array $offerte, array $altri): array
    {
        $nomi = $conPdf
            ? collect($record->tipiDaFirmare())
                ->map(fn (string $tipo) => ContrattoAssistenzaPdf::nomeFile($record, $tipo))
                ->all()
            : [];

        foreach (OffertaCaffe::query()->whereIn('id', array_filter($offerte))->get() as $offerta) {
            $nomi[] = OffertaCaffePdf::nomeFile($offerta);
        }

        foreach ($altri as $file) {
            $nomi[] = basename(is_string($file) ? $file : (string) ($file?->getClientOriginalName() ?? 'allegato.pdf'));
        }

        return $nomi;
    }

    /**
     * Manda le due bozze e annota la data: da li' in poi il contratto e'
     * "proposto" e non piu' "bozza".
     *
     * @param  array<string, mixed>  $data
     */
    protected static function invia(ContrattoAssistenza $record, array $data): void
    {
        try {
            $allegati = [];

            // Gli stessi contratti che il cliente trova da firmare nel link:
            // tutti e due, o solo quello gia' scelto sulla riga del
            // preventivo. Partono in allegato solo se glielo si chiede:
            // altrimenti vivono sulla sua pagina, dove li firma.
            foreach ($data['allega_pdf'] ?? false ? $record->tipiDaFirmare() : [] as $tipo) {
                $allegati[] = [
                    'nome' => ContrattoAssistenzaPdf::nomeFile($record, $tipo),
                    'contenuto' => ContrattoAssistenzaPdf::creaDaContratto($record, $tipo),
                ];
            }

            foreach (OffertaCaffe::query()->whereIn('id', array_filter((array) ($data['offerte_caffe'] ?? [])))->get() as $offerta) {
                $allegati[] = [
                    'nome' => OffertaCaffePdf::nomeFile($offerta),
                    'contenuto' => OffertaCaffePdf::perOfferta($offerta)->output(),
                ];
            }

            foreach ((array) ($data['altri_allegati'] ?? []) as $percorso) {
                $allegati[] = [
                    'nome' => basename((string) $percorso),
                    'contenuto' => Storage::disk('local')->get((string) $percorso),
                ];
            }

            $cc = array_values(array_unique(array_filter([
                $data['cc_email'] ?? null,
                ...($record->tenant?->notificationRecipients('quote') ?? []),
            ])));

            Mail::to($data['recipient_email'])
                ->cc($cc)
                ->send(new ContrattoAssistenzaMail($record, $allegati, $data['custom_message'] ?? null, $record->linkFirma()));

            $record->forceFill(['proposta_inviata_il' => now()])->save();

            Notification::make()->title('Bozze inviate')->success()->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title('Invio fallito')->body($e->getMessage())->danger()->send();
        }
    }

    /**
     * Le macchine e gli optional a catalogo da cui si pescano le voci.
     *
     * Solo i tipi che fanno fornitura: i servizi restano fuori perche' la
     * manodopera non entra nella base del canone — nessuno dei due contratti
     * la nomina, e l'installazione di PRV-2026-0133 gonfiava il canone di
     * 150 euro l'anno prima che la si escludesse (01/12/2026).
     *
     * @return array<string, string>
     */
    protected static function catalogo(): array
    {
        return Product::query()
            ->whereIn('type', [
                Product::TYPE_MACHINE,
                Product::TYPE_AUXILIARY_UNIT,
                Product::TYPE_OPTION,
                Product::TYPE_ACCESSORY,
            ])
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * I quattro campi di una voce, uguali per la macchina e per le sue
     * opzioni: un solo posto da correggere quando cambiano.
     *
     * @return array<int, Forms\Components\Component>
     */
    protected static function campiVoce(bool $macchina): array
    {
        return [
            // Pescare dal catalogo evita di ribattere nome e prezzo, ma la
            // voce resta una COPIA: un listino aggiornato non deve cambiare
            // il conto di un contratto gia' firmato (artt. 8 e 9: la base e'
            // quella in vigore alla stipula).
            Forms\Components\Select::make('product_id')
                ->label('Dal catalogo')
                ->options(fn () => static::catalogo())
                ->searchable()
                ->live()
                ->afterStateUpdated(function ($state, Forms\Set $set) {
                    $prodotto = $state ? Product::query()->find($state) : null;

                    if (! $prodotto) {
                        return;
                    }

                    $set('voce', $prodotto->name);
                    $set('prezzo', (float) ($prodotto->getCurrentPrice()->price ?? 0));
                    $set('perche', $prodotto->type === Product::TYPE_MACHINE
                        ? 'macchina'
                        : (Tariffa::eSistemaLatte($prodotto) ? 'sistema latte' : 'optional'));
                })
                ->columnSpan(4),
            Forms\Components\TextInput::make('voce')
                ->label($macchina ? 'Macchina' : 'Voce')
                ->required()
                ->columnSpan(4),
            Forms\Components\Select::make('perche')
                ->label('Rientra come')
                ->options([
                    'macchina' => 'Macchina',
                    'sistema latte' => 'Sistema latte',
                    'optional' => 'Optional',
                ])
                ->default($macchina ? 'macchina' : 'optional')
                ->columnSpan(2),
            Forms\Components\TextInput::make('prezzo')
                ->label('Listino')
                ->numeric()
                ->prefix('€')
                ->required()
                ->live(onBlur: true)
                ->columnSpan(2),
        ];
    }

    /**
     * L'etichetta di una macchina chiusa: quanto vale lei con tutte le sue
     * opzioni, perche' e' il numero che si cerca scorrendo l'elenco.
     *
     * @param  array<string, mixed>  $stato
     */
    protected static function etichettaMacchina(array $stato): ?string
    {
        if (blank($stato['voce'] ?? null)) {
            return null;
        }

        $opzioni = array_filter((array) ($stato['opzioni'] ?? []));
        $totale = (float) ($stato['prezzo'] ?? 0)
            + collect($opzioni)->sum(fn ($o) => (float) ($o['prezzo'] ?? 0));

        return $stato['voce']
            .' — € '.number_format($totale, 2, ',', '.')
            .($opzioni === [] ? '' : ' · '.count($opzioni).' '.(count($opzioni) === 1 ? 'opzione' : 'opzioni'));
    }

    /**
     * La base di listino mentre si compila: macchine piu' le loro opzioni.
     *
     * Legge l'albero cosi' com'e' nel modulo, non dal record salvato: i due
     * canoni in cima devono muoversi mentre si aggiunge una voce, non dopo
     * aver premuto Salva.
     */
    protected static function base(Forms\Get $get): float
    {
        $macchine = array_filter((array) $get('configurazione'));

        if ($macchine === []) {
            return (float) $get('base_listino');
        }

        $totale = 0.0;

        foreach ($macchine as $macchina) {
            $totale += (float) ($macchina['prezzo'] ?? 0);

            foreach (array_filter((array) ($macchina['opzioni'] ?? [])) as $opzione) {
                $totale += (float) ($opzione['prezzo'] ?? 0);
            }
        }

        return round($totale, 2);
    }

    /**
     * Il nome del cliente per la striscia in cima.
     *
     * Dal record quando c'e'; in creazione dalla tendina appena scelta,
     * cosi' la striscia si popola mentre si compila invece di restare un
     * trattino fino al primo salvataggio.
     */
    protected static function nomeCliente(?ContrattoAssistenza $record, Forms\Get $get): string
    {
        $cliente = $record?->customer;

        if ($cliente === null && $get('customer_id')) {
            $cliente = Customer::query()->find($get('customer_id'));
        }

        return DisplayName::titleCase($cliente?->company_name)
            ?: ($cliente?->company_name ?: '—');
    }

    /**
     * I due canoni, in due righe, per la striscia in cima.
     *
     * Quello scelto in grassetto: a contratto firmato la domanda non e'
     * piu' "quale conviene" ma "quanto si fattura quest'anno".
     */
    protected static function canoni(Forms\Get $get): HtmlString
    {
        $base = static::base($get);

        if ($base <= 0) {
            return new HtmlString('<span style="opacity:.6;">—</span>');
        }

        $out = '';
        foreach (Tariffa::TIPI as $tipo => $t) {
            $scelto = $get('tipo') === $tipo;
            $out .= '<div style="white-space:nowrap;'.($scelto ? 'font-weight:700;' : 'opacity:.7;').'">'
                .'<span style="font-size:.7rem;">'.e(explode('-', $t['nome'])[0]).'</span> '
                .'€ '.number_format($base * $t['percentuale'] / 100, 2, ',', '.')
                .'</div>';
        }

        return new HtmlString($out);
    }

    /**
     * Nome da mostrare per ogni cliente, mai nullo.
     *
     * @param  Collection<int, Customer>  $clienti
     * @return array<string, string>
     */
    private static function etichette($clienti): array
    {
        return $clienti
            ->mapWithKeys(fn (Customer $c) => [
                $c->getKey() => DisplayName::titleCase($c->company_name)
                    ?: ($c->company_name ?: (collect($c->emails)->first() ?: 'Cliente senza nome')),
            ])
            ->all();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['customer', 'machineUnit']);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListContrattiAssistenza::route('/'),
            'create' => Pages\CreateContrattoAssistenza::route('/create'),
            'edit' => Pages\EditContrattoAssistenza::route('/{record}/edit'),
        ];
    }
}
