<?php

namespace App\Filament\Resources;

use App\Filament\Actions\ContattaCliente;
use App\Filament\Concerns\ApreStampeInNuovaScheda;
use App\Filament\Forms\CustomerContactFields;
use App\Filament\Forms\CustomerFiscalFields;
use App\Filament\Forms\ItalianAddressFields;
use App\Filament\Resources\InformationRequestResource\Pages;
use App\Filament\Resources\InformationRequestResource\RelationManagers;
use App\Models\Customer;
use App\Models\InformationRequest;
use App\Models\InformationRequestAppointment;
use App\Support\DisplayName;
use App\Support\OutsideLivewireRender;
use App\Support\PhoneNumber;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class InformationRequestResource extends Resource
{
    use ApreStampeInNuovaScheda;

    protected static ?string $model = InformationRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $navigationGroup = 'Clienti';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Richieste informazioni';

    protected static ?string $modelLabel = 'Richiesta informazioni';

    protected static ?string $pluralModelLabel = 'Richieste informazioni';

    /**
     * Stesso conteggio di PrioritaWidget ("Richieste da gestire"), ma visibile
     * direttamente in sidebar senza dover aprire la Dashboard.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = InformationRequest::whereIn('status', InformationRequest::DA_GESTIRE)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Richiesta')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('number')
                        ->label('Numero')
                        ->disabled()
                        ->dehydrated(false)
                        ->visibleOn('edit')
                        ->default(fn () => InformationRequest::nextNumberForTenant(Filament::getTenant()?->id)),
                    Forms\Components\Select::make('customer_id')
                        ->label('Cliente')
                        ->relationship('customer', 'company_name', modifyQueryUsing: fn ($query) => $query->orderBy('company_name'))
                        // Tante ragioni sociali identiche tra clienti diversi (catene/
                        // franchising con più punti vendita): la città in coda aiuta a
                        // distinguerli nell'elenco invece di vederli tutti uguali.
                        ->getOptionLabelFromRecordUsing(fn ($record) => DisplayName::customerOption($record))
                        ->searchable(['search_name', 'company_name', 'first_name', 'last_name'])
                        ->preload()
                        ->required()
                        ->extraAttributes(['data-tour' => 'information-requests-field-customer'])
                        // Serve al placeholder "Contatti cliente" sotto, che deve
                        // aggiornarsi subito quando si cambia/crea/modifica il cliente.
                        ->live()
                        ->createOptionForm([
                            Forms\Components\TextInput::make('company_name')->label('Ragione sociale'),
                            Forms\Components\TextInput::make('first_name')->label('Nome'),
                            Forms\Components\TextInput::make('last_name')->label('Cognome'),
                            ...CustomerContactFields::schema(),
                            ...CustomerFiscalFields::schema(),
                            ...ItalianAddressFields::schema(),
                        ])
                        // Come in ServiceReportResource: permette di correggere email/
                        // telefono del cliente già selezionato senza uscire da questa
                        // richiesta per cercarlo in CustomerResource.
                        ->editOptionForm([
                            Forms\Components\TextInput::make('company_name')->label('Ragione sociale'),
                            Forms\Components\TextInput::make('first_name')->label('Nome'),
                            Forms\Components\TextInput::make('last_name')->label('Cognome'),
                            ...CustomerContactFields::schema(),
                            ...CustomerFiscalFields::schema(),
                            ...ItalianAddressFields::schema(),
                        ])
                        ->editOptionAction(fn (Forms\Components\Actions\Action $action) => $action->after(
                            fn (Forms\Components\Select $component) => $component->getSelectedRecord()
                                ?->notifyGestionaleReviewIfLinked(array_keys($component->getSelectedRecord()->getChanges()))
                        )),
                    Forms\Components\Placeholder::make('customer_contact_info')
                        ->label('Contatti cliente')
                        ->content(function (Forms\Get $get) {
                            $customer = $get('customer_id') ? Customer::find($get('customer_id')) : null;

                            if (! $customer) {
                                return '— (seleziona un cliente)';
                            }

                            // Cliccabili: dal telefono si chiama, dal PC si apre la mail.
                            $link = fn (string $href, string $testo) => '<a class="text-primary-600 underline" href="'.e($href).'">'.e($testo).'</a>';

                            return new HtmlString(collect([
                                ...collect($customer->emails)->map(fn ($m) => '✉️ '.$link("mailto:{$m}", $m)),
                                ...collect($customer->phones)->map(fn ($n) => '📞 '.$link("tel:{$n}", PhoneNumber::display($n))),
                                e($customer->city
                                    ? trim($customer->city.($customer->province ? " ({$customer->province})" : ''))
                                    : ($customer->province ?: '')) ?: null,
                            ])->filter()->implode('&emsp;') ?: '— (nessun contatto salvato)');
                        }),
                    Forms\Components\Select::make('status')
                        ->label('Stato')
                        ->options(static::statusLabels())
                        ->default('nuova')
                        ->required(),
                    Forms\Components\Select::make('products')
                        ->label('Prodotti di interesse')
                        ->relationship('products', 'name')
                        ->multiple()
                        ->searchable()
                        ->preload(),
                    Forms\Components\Textarea::make('request_details')
                        ->label('Dettagli richiesta')
                        // autosize: rows() resta il minimo e il campo cresce
                        // fino a contenere tutto. Qui dentro finisce anche
                        // un'email incollata dal cliente (vedi RI-2026-0257,
                        // un preventivo per una A600 lungo due paragrafi):
                        // con tre righe fisse si leggeva da uno spioncino.
                        ->rows(3)
                        ->autosize()
                        ->columnSpanFull()
                        ->extraAttributes(['data-tour' => 'information-requests-field-details']),
                ]),
            Forms\Components\Section::make('Appuntamenti')
                ->description('Se ne possono tenere piu\' d\'uno: in elenco e in stampa compare il prossimo.')
                ->schema([
                    Forms\Components\Repeater::make('appointments')
                        ->relationship()
                        ->label('')
                        ->schema([
                            Forms\Components\DateTimePicker::make('scheduled_at')
                                ->label('Data e ora')
                                ->native(false)
                                ->displayFormat('d/m/Y H:i')
                                ->seconds(false)
                                ->required()
                                ->columnSpan(1),
                            Forms\Components\Textarea::make('notes')
                                ->label('Note')
                                ->rows(2)
                                ->autosize()
                                ->columnSpan(2),
                        ])
                        ->columns(3)
                        ->defaultItems(0)
                        ->addActionLabel('Aggiungi appuntamento')
                        ->reorderable(false)
                        ->itemLabel(fn (array $state) => filled($state['scheduled_at'] ?? null)
                            ? Carbon::parse($state['scheduled_at'])->format('d/m/Y H:i')
                                .(filled($state['notes'] ?? null) ? ' — '.Str::limit((string) $state['notes'], 60) : '')
                            : 'Nuovo appuntamento')
                        ->collapsed()
                        ->collapsible()
                        // Cancellare una riga cancella l'appuntamento: e' il
                        // modo che mancava quando il campo era uno solo.
                        ->deletable()
                        ->cloneable(false),
                ]),
            Forms\Components\Section::make('Note')
                ->schema([
                    // Diario libero (es. "mandata mail con listino il 20/08"):
                    // a differenza dell'appuntamento sopra (un solo prossimo
                    // evento programmato), qui si accumula lo storico di cosa
                    // e' gia' stato fatto, una riga per contatto.
                    Forms\Components\Repeater::make('notes')
                        ->relationship()
                        ->label('')
                        ->schema([
                            Forms\Components\DatePicker::make('logged_at')
                                ->label('Data')
                                ->native(false)
                                ->displayFormat('d/m/Y')
                                ->default(now())
                                ->required(),
                            Forms\Components\Textarea::make('body')
                                ->label('Nota')
                                ->rows(2)
                                ->autosize()
                                ->required(),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->addActionLabel('Aggiungi nota')
                        ->reorderable(false)
                        ->itemLabel(fn (array $state) => filled($state['logged_at'] ?? null)
                            ? Carbon::parse($state['logged_at'])->format('d/m/Y').(filled($state['body'] ?? null) ? " — {$state['body']}" : '')
                            : null)
                        ->collapsed()
                        ->collapsible(),
                ])
                ->visibleOn('edit'),
            Forms\Components\Section::make('Gestione')
                ->schema([
                    Forms\Components\Select::make('handled_by_user_id')
                        ->label('Gestita da')
                        ->relationship('handledByUser', 'name')
                        ->searchable()
                        ->preload(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            // customer/notes gia' usati da piu' colonne sotto (email, telefono,
            // ultima nota): senza eager load sarebbe una query per riga.
            ->modifyQueryUsing(fn ($query) => $query->with(['customer', 'notes', 'quotes.quoteGroup']))
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Numero')->searchable()->sortable(),
                // Ragione sociale E persona: con la sola ragione sociale le
                // schede dei privati restavano righe vuote, e dove ci sono
                // entrambe serve sapere chi chiedere (richiesta dell'ufficio,
                // 19/10/2026). La persona non si ripete quando la ragione
                // sociale e' gia' il suo nome.
                Tables\Columns\TextColumn::make('customer.company_name')->wrap()->label('Cliente')
                    ->getStateUsing(function (InformationRequest $record) {
                        $cliente = $record->customer;

                        if (! $cliente) {
                            return null;
                        }

                        $ditta = DisplayName::titleCase($cliente->company_name);
                        $persona = DisplayName::titleCase(trim(($cliente->first_name ?? '').' '.($cliente->last_name ?? '')));

                        if (blank($ditta)) {
                            return $persona ?: null;
                        }

                        if (blank($persona) || str_contains(mb_strtolower($ditta), mb_strtolower($persona))) {
                            return $ditta;
                        }

                        return $ditta.' — '.$persona;
                    })
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas(
                        'customer',
                        fn (Builder $cliente) => $cliente
                            ->where('company_name', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%"),
                    ))
                    ->sortable(query: fn (Builder $query, string $direction) => $query
                        ->orderBy(
                            Customer::query()->selectRaw('COALESCE(NULLIF(company_name, ""), CONCAT_WS(" ", first_name, last_name))')
                                ->whereColumn('customers.id', 'information_requests.customer_id')
                                ->limit(1),
                            $direction,
                        )),
                // Provincia in tabella: le richieste arrivano da tutto il
                // Veneto e oltre, e capire "dov'e'" senza aprire il cliente
                // e' il primo filtro mentale quando si decide chi richiamare.
                Tables\Columns\TextColumn::make('customer.province')->visibleFrom('md')
                    ->label('Prov.')
                    ->badge()
                    ->color('gray')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),
                // Il paese della sede, non solo la provincia: quando si
                // decide chi andare a trovare conta se sta sulla strada del
                // giro, e "Belluno" o "Auronzo" sono due viaggi diversi.
                // Sta al posto dell'email, che da qui si apre comunque dal
                // menu Contatta (richiesta dell'ufficio, 19/10/2026).
                Tables\Columns\TextColumn::make('customer.city')->visibleFrom('md')
                    ->label('Paese')
                    ->wrap()
                    ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state))
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),
                // Recapiti diretti in tabella: prima bisognava aprire il cliente per
                // vedere email/telefono, ora sono a colpo d'occhio e copiabili.
                // Delle due resta accesa la sola colonna telefono: una richiesta
                // informazioni si richiama, non si scrive, e con undici colonne
                // l'elenco era diventato illeggibile. L'email si riaccende dal
                // menu delle colonne quando serve.
                // Tutti i contatti, non solo il primo: 99 clienti hanno piu'
                // di un'email e 19 piu' di un numero, e chi richiama da questa
                // pagina deve vederli tutti invece di aprire l'anagrafica.
                // Con l'elenco su piu' righe ogni valore e' copiabile per
                // conto suo: si copia il numero che serve, non tutti insieme.
                //
                // L'email torna fuori dall'elenco (19/10/2026): al suo posto
                // c'e' il paese della sede, e per scrivere c'e' il menu
                // Contatta. Si riaccende dal menu delle colonne.
                Tables\Columns\TextColumn::make('customer_email')->visibleFrom('md')
                    ->label('Email')
                    ->getStateUsing(fn (InformationRequest $record) => $record->customer?->emails ?: null)
                    ->listWithLineBreaks()
                    ->placeholder('—')
                    ->copyable()
                    ->copyMessage('Email copiata')
                    ->icon('heroicon-o-envelope')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('customer_phone')
                    ->label('Telefono')
                    ->getStateUsing(fn (InformationRequest $record) => $record->customer?->phones ?: null)
                    ->formatStateUsing(fn (?string $state) => PhoneNumber::display($state))
                    ->listWithLineBreaks()
                    ->placeholder('—')
                    ->copyable()
                    ->copyableState(fn (?string $state) => PhoneNumber::display($state))
                    ->copyMessage('Telefono copiato')
                    ->icon('heroicon-o-phone')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Stato')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => static::statusLabels()[$state] ?? ucfirst($state))
                    ->color(fn (string $state) => static::statusColors()[$state] ?? 'gray'),
                // Lo stato della richiesta segue gia' i preventivi collegati
                // (InformationRequest::syncStatusFromQuotes); qui basta il
                // si'/no, come per le colonne Eureka: numeri, stati e offerta
                // stanno nel tooltip e a un clic di distanza.
                Tables\Columns\IconColumn::make('has_quote')->visibleFrom('md')
                    ->label('Prev.')
                    ->alignCenter()
                    ->state(fn (InformationRequest $record) => $record->quotes->isNotEmpty())
                    ->icon(fn (bool $state) => $state ? 'heroicon-o-check-circle' : 'heroicon-o-x-circle')
                    // Grigio e non rosso quando manca: le richieste senza
                    // preventivo sono la maggioranza (una richiesta appena
                    // arrivata non ne ha), un elenco tutto rosso non
                    // segnalerebbe niente.
                    ->color(fn (bool $state) => $state ? 'success' : 'gray')
                    ->tooltip(fn (InformationRequest $record) => $record->quotes->isEmpty()
                        ? 'Nessun preventivo collegato'
                        : $record->quotes->map(function ($quote) {
                            $status = QuoteResource::statusLabels()[$quote->status] ?? $quote->status;

                            return $quote->quoteGroup
                                ? "{$quote->number} · {$status} · {$quote->quoteGroup->number}"
                                : "{$quote->number} · {$status}";
                        })->implode(' | '))
                    ->url(fn (InformationRequest $record) => $record->quotes->count() === 1
                        ? QuoteResource::getUrl('edit', ['record' => $record->quotes->first()])
                        : null),
                Tables\Columns\TextColumn::make('appointment_at')->visibleFrom('md')
                    ->label('Appuntamento')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    // Rosso se l'appuntamento è passato e la richiesta è ancora
                    // aperta: segnala a colpo d'occhio cosa richiede attenzione.
                    //
                    // Prima la regola era "tutto tranne gestita e chiusa", e
                    // cosi' restava rosso anche l'appuntamento di una
                    // trattativa accettata o rifiutata: la risposta e' gia'
                    // arrivata, non c'e' niente da richiamare.
                    ->color(fn (?InformationRequest $record) => $record?->appointment_at
                        && $record->appointment_at->isPast()
                        && in_array($record->status, InformationRequest::OPEN_STATUSES, true)
                            ? 'danger'
                            : null),
                // Le note sono il "cosa e' successo finora" della richiesta
                // (richiamato il 20/08, mandata mail...): nascoste dietro il
                // menu delle colonne non le leggeva nessuno. Ora si vedono
                // quando ci sono — l'ultima in chiaro, le precedenti contate
                // e per intero nel tooltip.
                Tables\Columns\TextColumn::make('latest_note')->visibleFrom('md')
                    ->label('Note')
                    ->getStateUsing(function (InformationRequest $record) {
                        $note = $record->notes->first();

                        if (! $note) {
                            return null;
                        }

                        $altre = $record->notes->count() - 1;

                        return $note->logged_at->format('d/m/Y').' — '.$note->body
                            .($altre > 0 ? " (+{$altre})" : '');
                    })
                    ->limit(60)
                    ->tooltip(fn (InformationRequest $record) => $record->notes->isEmpty()
                        ? null
                        : $record->notes
                            ->map(fn ($note) => $note->logged_at->format('d/m/Y').' — '.$note->body)
                            ->implode(' | '))
                    ->placeholder('—')
                    // Fuori di default (14/10/2026): la colonna e' larga, e in
                    // elenco serve sapere QUANDO e' arrivata la richiesta piu'
                    // di cosa ci si e' scritto sopra. Resta nel menu colonne.
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('handledByUser.name')->label('Gestita da')->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                // In chiaro dal 14/10/2026: "la data della richiesta non la vedo
                // mai". Il numero RI- e' cronologico, ma non dice il giorno, e
                // su un elenco da venti pagine l'eta' del contatto e' la prima
                // cosa che serve. Solo la data: l'ora allunga la colonna e non
                // la guarda nessuno.
                Tables\Columns\TextColumn::make('created_at')->label('Ricevuta il')->date('d/m/Y')->sortable()
                    ->toggleable(),
                // Quale annuncio ha portato il contatto. Fino al 15/12/2026
                // il dato c'era ma stava dentro l'URL di provenienza, e
                // nessuno poteva contarlo: sette lead da Google Ads erano
                // indistinguibili da chi arriva digitando il sito. Nascosta
                // di default perche' serve a chi guarda le campagne, non a
                // chi lavora la richiesta.
                Tables\Columns\TextColumn::make('utm_source')
                    ->label('Campagna')
                    ->placeholder('diretto')
                    ->badge()
                    ->color(fn (?string $state) => $state === null ? 'gray' : 'info')
                    ->formatStateUsing(fn (InformationRequest $record) => $record->campagna()->etichetta())
                    ->description(fn (InformationRequest $record) => $record->utm_term ?: null)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                // Lista da stampare e portarsi in giro: gli appuntamenti presi
                // sulle richieste, in ordine di giorno e ora, con riferimenti
                // (numero richiesta, contatti) e zona (citta'/provincia) —
                // gli stessi dati che altrimenti si ricopiano a mano su
                // un'agenda prima di uscire.
                Tables\Actions\Action::make('stampaAppuntamenti')
                    ->label('Stampa appuntamenti')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->form([
                        Forms\Components\DatePicker::make('from')
                            ->label('Dal')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->default(now()->startOfDay())
                            ->required(),
                        Forms\Components\DatePicker::make('to')
                            ->label('Al')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->default(now()->addDays(30))
                            ->afterOrEqual('from')
                            ->required(),
                    ])
                    ->action(fn (array $data, $livewire) => static::stampaAppuntamenti($data, $livewire)),
            ])
            ->filters([
                // Serve a rispondere a una domanda sola, ma che vale soldi:
                // quante delle richieste che paghiamo diventano preventivi.
                // Incrociato col filtro Stato da' il tasso di conversione
                // delle campagne senza tirare fuori un foglio di calcolo.
                Tables\Filters\TernaryFilter::make('da_campagna')
                    ->label('Arrivata da una campagna')
                    ->placeholder('Tutte')
                    ->trueLabel('Solo da campagna')
                    ->falseLabel('Solo dirette')
                    ->queries(
                        true: fn ($query) => $query->where(fn ($q) => $q->whereNotNull('utm_source')->orWhereNotNull('click_id')),
                        false: fn ($query) => $query->whereNull('utm_source')->whereNull('click_id'),
                        blank: fn ($query) => $query,
                    ),
                Tables\Filters\SelectFilter::make('status')
                    ->label('Stato')
                    ->options(static::statusLabels())
                    // Scelta multipla da quando gli stati sono undici: "le
                    // proposte in attesa di risposta" sono tre stati diversi
                    // (preventivo, offerta, noleggio) e con la scelta singola
                    // bisognava guardarle una alla volta.
                    ->multiple(),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                    ContattaCliente::perTabella(fn (InformationRequest $record) => $record->customer),
                    // Fissare/spostare l'appuntamento è l'azione più frequente su una
                    // richiesta già presa in carico: un modal rapido evita di aprire
                    // tutto il form di modifica solo per questo.
                    Tables\Actions\Action::make('setAppointment')
                        ->label('Aggiungi appuntamento')
                        ->icon('heroicon-o-calendar-days')
                        ->form([
                            Forms\Components\DateTimePicker::make('scheduled_at')
                                ->label('Data e ora')
                                ->native(false)
                                ->displayFormat('d/m/Y H:i')
                                ->seconds(false)
                                ->required(),
                            Forms\Components\Textarea::make('notes')
                                ->label('Note')
                                ->rows(2)
                                ->autosize(),
                        ])
                        // Non sovrascrive piu' quello che c'e': se ne aggiunge
                        // un altro, e la richiesta puo' averne due aperti
                        // insieme (20/10/2026).
                        ->action(function (InformationRequest $record, array $data) {
                            $record->appointments()->create([
                                'tenant_id' => $record->tenant_id,
                                'scheduled_at' => $data['scheduled_at'],
                                'notes' => $data['notes'] ?? null,
                            ]);
                        }),
                    // Senza questa voce l'appuntamento non si poteva togliere:
                    // il calendario non ha una X e svuotare il campo a mano
                    // non viene in mente a nessuno (19/10/2026).
                    Tables\Actions\Action::make('clearAppointment')
                        ->label('Cancella il prossimo appuntamento')
                        ->icon('heroicon-o-calendar')
                        ->color('danger')
                        ->visible(fn (InformationRequest $record) => $record->appointments()->exists())
                        ->requiresConfirmation()
                        ->modalHeading('Cancellare l\'appuntamento?')
                        ->modalDescription(fn (InformationRequest $record) => 'Si cancella quello del '
                            .($record->appointment_at?->format('d/m/Y H:i') ?? '')
                            .($record->appointment_notes ? ' — '.$record->appointment_notes : '')
                            .'. Gli altri appuntamenti della richiesta restano.')
                        ->modalSubmitActionLabel('Cancella')
                        ->action(function (InformationRequest $record) {
                            $appuntamenti = $record->appointments()->get();
                            $prossimo = $appuntamenti->first(fn ($a) => $a->scheduled_at->isFuture()) ?? $appuntamenti->last();
                            $prossimo?->delete();
                        }),
                    // Come sopra: loggare "mandata mail il 20/08" non deve
                    // richiedere di aprire tutto il form di modifica.
                    Tables\Actions\Action::make('addNote')
                        ->label('Aggiungi nota')
                        ->icon('heroicon-o-pencil-square')
                        ->form([
                            Forms\Components\DatePicker::make('logged_at')
                                ->label('Data')
                                ->native(false)
                                ->displayFormat('d/m/Y')
                                ->default(now())
                                ->required(),
                            Forms\Components\Textarea::make('body')
                                ->label('Nota')
                                ->rows(2)
                                ->autosize()
                                ->required(),
                        ])
                        ->action(fn (InformationRequest $record, array $data) => $record->notes()->create($data)),
                    // Il preventivo nasce gia' agganciato alla richiesta e
                    // con il cliente dentro; i prodotti di interesse
                    // diventano le prime righe (CreateQuote::afterCreate()).
                    Tables\Actions\Action::make('creaPreventivo')
                        ->label('Crea preventivo')
                        ->icon('heroicon-o-document-plus')
                        ->visible(fn () => Auth::user()?->can('create_quote') ?? false)
                        ->url(fn (InformationRequest $record) => QuoteResource::getUrl('create', [
                            'customer_id' => $record->customer_id,
                            'information_request_id' => $record->id,
                        ])),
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
     * Il PDF si genera qui, con il tenant corrente gia' risolto, e si apre in
     * una scheda nuova invece di scaricarsi (vedi ApreStampeInNuovaScheda).
     */
    protected static function stampaAppuntamenti(array $data, $livewire): void
    {
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();

        // Si stampa l'ELENCO degli appuntamenti, non la richiesta: una
        // richiesta con due appuntamenti nel periodo deve comparire due
        // volte, ciascuna col suo orario e le sue note (20/10/2026).
        $requests = InformationRequestAppointment::query()
            ->whereBetween('scheduled_at', [$from, $to])
            ->with(['informationRequest.customer', 'informationRequest.products'])
            ->orderBy('scheduled_at')
            ->get()
            ->map(function (InformationRequestAppointment $appuntamento) {
                $richiesta = $appuntamento->informationRequest;

                if (! $richiesta) {
                    return null;
                }

                // Copia di lavoro per la stampa: porta l'orario e le note di
                // QUESTO appuntamento, e non viene mai salvata.
                $perStampa = clone $richiesta;
                $perStampa->appointment_at = $appuntamento->scheduled_at;
                $perStampa->appointment_notes = $appuntamento->notes;

                return $perStampa;
            })
            ->filter()
            ->values();

        static::apriPdfInNuovaScheda(
            fn () => OutsideLivewireRender::run(fn () => Pdf::loadView('pdf.appuntamenti', [
                'requests' => $requests,
                'from' => $from,
                'to' => $to,
                'tenant' => Filament::getTenant(),
            ])),
            'appuntamenti-'.$from->format('Y-m-d').'-'.$to->format('Y-m-d').'.pdf',
            $livewire,
        );
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\QuotesRelationManager::class,
            RelationManagers\NoleggiRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInformationRequests::route('/'),
            'create' => Pages\CreateInformationRequest::route('/create'),
            'edit' => Pages\EditInformationRequest::route('/{record}/edit'),
        ];
    }

    /**
     * Centralizzato come QuoteResource::statusLabels(): la colonna tabella
     * mostrava il valore grezzo del DB (es. "in_lavorazione") invece di
     * un'etichetta leggibile, a differenza delle altre risorse a stato.
     */
    public static function statusLabels(): array
    {
        return [
            'nuova' => 'Nuova',
            'in_lavorazione' => 'In lavorazione',
            // I nove stati "documento" li mette da solo quello che e'
            // attaccato alla richiesta (InformationRequest::syncStatusFromQuotes):
            // dicono insieme che cosa abbiamo proposto e com'e' finita.
            'preventivo_inviato' => 'Preventivo inviato',
            'preventivo_accettato' => 'Preventivo accettato',
            'preventivo_rifiutato' => 'Preventivo non accettato',
            'offerta_inviata' => 'Offerta inviata',
            'offerta_accettata' => 'Offerta accettata',
            'offerta_rifiutata' => 'Offerta non accettata',
            'noleggio_inviato' => 'Noleggio inviato',
            'noleggio_accettato' => 'Noleggio accettato',
            'noleggio_rifiutato' => 'Noleggio non accettato',
            'gestita' => 'Gestita',
            'chiusa' => 'Chiusa',
        ];
    }

    public static function statusColors(): array
    {
        return [
            'nuova' => 'gray',
            'in_lavorazione' => 'warning',
            // Il colore dice solo com'e' finita, non con che documento:
            // blu = aspetta una risposta, verde = si', rosso = no. Tre
            // colori su undici stati, e l'elenco si legge da lontano.
            'preventivo_inviato' => 'info',
            'preventivo_accettato' => 'success',
            'preventivo_rifiutato' => 'danger',
            'offerta_inviata' => 'info',
            'offerta_accettata' => 'success',
            'offerta_rifiutata' => 'danger',
            'noleggio_inviato' => 'info',
            'noleggio_accettato' => 'success',
            'noleggio_rifiutato' => 'danger',
            // Grigi, non verdi: sono i due stati che non dicono se la
            // trattativa l'abbiamo vinta o persa. Erano entrambi 'success',
            // e 173 richieste su 330 stavano su "Chiusa" verde — un elenco
            // tutto verde che conteneva anche tutti i no (Laura, 27/11/2026).
            // Il verde resta solo per un si' incassato.
            'gestita' => 'gray',
            'chiusa' => 'gray',
        ];
    }
}
