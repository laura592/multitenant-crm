<?php

namespace App\Filament\Resources;

use App\Filament\Actions\ChiediRecensione;
use App\Filament\Actions\ContattaCliente;
use App\Filament\Forms\CustomerContactFields;
use App\Filament\Forms\CustomerFiscalFields;
use App\Filament\Forms\ItalianAddressFields;
use App\Filament\Resources\CustomerResource\Pages;
use App\Filament\Resources\CustomerResource\RelationManagers\DocumentiRelationManager;
use App\Filament\Resources\CustomerResource\RelationManagers\LavaggiRelationManager;
use App\Filament\Resources\CustomerResource\RelationManagers\MacchinariRelationManager;
use App\Filament\Resources\CustomerResource\RelationManagers\NoleggiRelationManager;
use App\Filament\Resources\CustomerResource\RelationManagers\QuotesRelationManager;
use App\Filament\Resources\CustomerResource\RelationManagers\RichiesteRelationManager;
use App\Filament\Resources\CustomerResource\RelationManagers\ServiceReportsRelationManager;
use App\Models\Agente;
use App\Models\Customer;
use App\Support\Controlli\AnagraficheDoppie;
use App\Support\Controlli\ClientiSenzaDatiFiscali;
use App\Support\DisplayName;
use App\Support\Gestionale\EurekaClient;
use App\Support\Pdf\SchedaAnagraficaData;
use App\Support\Pdf\SchedaAnagraficaPdf;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists\Components\Section as InfolistSection;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'Vendite';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Clienti';

    protected static ?string $modelLabel = 'Cliente';

    protected static ?string $pluralModelLabel = 'Clienti';

    /**
     * Precarica le relazioni che l'elenco legge per ogni riga.
     *
     * Senza, Filament fa una query per riga per ciascuna relazione: sui
     * rapportini erano 56 query per 25 righe invece di 8, e il conto cresce
     * con la paginazione.
     *
     * billingCustomer serve a invoiceRecipient(), usato dove si mostra chi
     * paga per questo cliente.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['billingCustomer'])
            // Quando e' partita la richiesta di recensione, presa in una
            // volta sola per tutta la pagina: la colonna la chiederebbe
            // riga per riga.
            ->withMax(
                ['richiesteRecensione as recensione_chiesta_il' => fn (Builder $query) => $query->where('status', 'sent')],
                'created_at',
            );
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Anagrafica')
                ->columns(2)
                ->extraAttributes(['data-tour' => 'customers-field-anagrafica'])
                ->schema([
                    // Nessuno dei due era obbligatorio: si poteva salvare un
                    // cliente senza alcun nome/ragione sociale, pur essendo la
                    // base di full_name usato ovunque nell'app. Richiesto
                    // almeno uno dei due (ragione sociale B2B, o nome
                    // referente se non c'e' un'azienda).
                    Forms\Components\TextInput::make('first_name')->label('Nome')->maxLength(255)
                        ->live(onBlur: true)
                        ->required(fn (Forms\Get $get) => blank($get('company_name'))),
                    Forms\Components\TextInput::make('last_name')->label('Cognome')->maxLength(255),
                    Forms\Components\TextInput::make('company_name')->label('Ragione sociale')->maxLength(255)->columnSpanFull()
                        ->live(onBlur: true)
                        ->required(fn (Forms\Get $get) => blank($get('first_name')))
                        ->helperText('Obbligatoria la ragione sociale oppure almeno il nome del referente.'),
                    ...CustomerContactFields::schema(),
                    Forms\Components\TextInput::make('website')->label('Sito web')->url()->maxLength(255),
                    // Chi segue il cliente. Dall'elenco si assegna anche a
                    // gruppi (azione di massa "Assegna agente"): 1.500
                    // clienti uno alla volta non li compila nessuno.
                    Forms\Components\Select::make('agente_id')
                        ->label('Agente')
                        ->relationship('agente', 'nome', fn ($query) => $query->where('attivo', true)->orderBy('nome'))
                        ->getOptionLabelFromRecordUsing(fn (Agente $record) => $record->etichetta())
                        ->searchable()
                        ->preload()
                        ->createOptionForm([
                            Forms\Components\TextInput::make('nome')->label('Nome')->required()->maxLength(255),
                            Forms\Components\TextInput::make('zona')->label('Zona')->maxLength(255),
                        ])
                        ->helperText('Chi segue questo cliente. Si gestiscono in Vendite → Agenti.'),
                ]),
            Forms\Components\Section::make('Indirizzo')
                ->columns(3)
                ->extraAttributes(['data-tour' => 'customers-field-address'])
                ->schema(ItalianAddressFields::schema(withGeocoding: true)),
            Forms\Components\Hidden::make('latitude'),
            Forms\Components\Hidden::make('longitude'),
            Forms\Components\Section::make('Dati fiscali')
                ->columns(3)
                ->schema([
                    ...CustomerFiscalFields::schema(),
                    Forms\Components\TextInput::make('sdi')->label('Codice SDI')->maxLength(255),
                    Forms\Components\TextInput::make('pec')->label('PEC')->email()->maxLength(255),
                    Forms\Components\TextInput::make('gestionale_code')
                        ->label('Codice gestionale (Eureka)')
                        ->numeric()
                        ->unique(ignoreRecord: true)
                        ->disabled()
                        ->dehydrated(false)
                        ->helperText('Usa "Cerca su Eureka" nella tabella per collegarlo.'),
                    Forms\Components\Select::make('billing_customer_id')
                        ->label('Fatturare a')
                        ->relationship('billingCustomer', 'company_name', modifyQueryUsing: fn ($query, ?Customer $record) => $query
                            ->when($record, fn ($q) => $q->whereKeyNot($record->id))
                            ->orderBy('company_name'))
                        ->getOptionLabelFromRecordUsing(fn ($record) => DisplayName::titleCase($record->full_name))
                        ->searchable(['search_name', 'company_name', 'first_name', 'last_name'])
                        ->preload()
                        ->columnSpanFull()
                        ->helperText('Lascia vuoto se il cliente paga per se stesso. Imposta un altro cliente se qualcun altro paga al posto suo (es. un gestore che ha messo una macchina in comodato presso questo cliente): preventivi e rapportini restano su questo cliente, ma verranno intestati/inviati al cliente scelto qui.')
                        ->extraAttributes(['data-tour' => 'customers-field-billing']),
                ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            InfolistSection::make('Anagrafica')
                ->columns(2)
                ->schema([
                    TextEntry::make('company_name')->label('Ragione sociale')->placeholder('—')
                        ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state)),
                    TextEntry::make('full_name')->label('Referente')->placeholder('—')
                        ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state)),
                    TextEntry::make('emails')->label('Email')->listWithLineBreaks()->placeholder('—'),
                    TextEntry::make('phones')->label('Telefoni')->listWithLineBreaks()->placeholder('—'),
                    TextEntry::make('website')->label('Sito web')->placeholder('—')
                        ->url(fn (Customer $record) => $record->website, shouldOpenInNewTab: true),
                ]),
            InfolistSection::make('Indirizzo')
                ->columns(3)
                ->schema([
                    TextEntry::make('street')->label('Via')->placeholder('—')->columnSpanFull(),
                    TextEntry::make('postal_code')->label('CAP')->placeholder('—'),
                    TextEntry::make('city')->label('Città')->placeholder('—'),
                    TextEntry::make('province')->label('Provincia')->placeholder('—'),
                ]),
            InfolistSection::make('Dati fiscali')
                ->columns(3)
                ->schema([
                    TextEntry::make('tax_code')->label('Codice fiscale')->placeholder('—'),
                    TextEntry::make('vat_number')->label('P.IVA')->placeholder('—'),
                    TextEntry::make('sdi')->label('Codice SDI')->placeholder('—'),
                    TextEntry::make('pec')->label('PEC')->placeholder('—'),
                    TextEntry::make('billingCustomer.full_name')->label('Fatturare a')->placeholder('Se stesso')
                        ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state)),
                ]),
            InfolistSection::make('Gestionale')
                ->columns(3)
                ->schema([
                    TextEntry::make('source')
                        ->label('Origine')
                        ->badge()
                        ->formatStateUsing(fn (string $state) => $state === Customer::SOURCE_GESTIONALE ? 'Gestionale' : 'App'),
                    TextEntry::make('gestionale_code')->label('Codice gestionale')->placeholder('—'),
                    TextEntry::make('approved_for_gestionale_at')->label('Pronto per invio dal')->date()->placeholder('—'),
                    TextEntry::make('sent_to_gestionale_at')->label('Inviato il')->date()->placeholder('—'),
                    TextEntry::make('gestionale_review_flagged_at')->label('Da aggiornare su Eureka dal')->date()->placeholder('—'),
                    TextEntry::make('gestionale_review_note')->label('Cosa è cambiato')->placeholder('—')->columnSpanFull(),
                    // Sola lettura: la riscrive il sync a ogni giro da Eureka
                    // (GestionaleSyncRunner::syncEurekaNotes()). Spesso contiene
                    // chi paga per questo cliente — utile da confrontare a occhio
                    // con "Fatturare a" qui sopra, che e' invece il dato del CRM.
                    TextEntry::make('eureka_note')->label('Note su Eureka')->placeholder('—')
                        ->helperText('Testo libero letto da Eureka, non modificabile qui')
                        ->columnSpanFull(),
                ]),
        ]);
    }

    /**
     * Ricerca per nome come la scrive una persona: "alex s.r.l." deve
     * trovare "Alex SRL", "bar roma treviso" il Bar Roma di Treviso. Ogni
     * parola cercata deve comparire nella ragione sociale, nel nome, nel
     * cognome o nel paese, ignorando punti, apostrofi, trattini e spazi.
     */
    public static function cercaPerNome(Builder $query, string $search): Builder
    {
        $pulisci = fn (string $colonna) => "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE({$colonna}, ''), '.', ''), '''', ''), '-', ''), ',', ''), ' ', ''))";
        $parole = collect(preg_split('/\s+/', mb_strtolower(trim($search))))
            ->map(fn (string $parola) => str_replace(['.', "'", '-', ','], '', $parola))
            ->filter(fn (string $parola) => $parola !== '');

        if ($parole->isEmpty()) {
            return $query;
        }

        foreach ($parole as $parola) {
            $query->where(function (Builder $q) use ($parola, $pulisci) {
                foreach (['company_name', 'first_name', 'last_name', 'city'] as $colonna) {
                    $q->orWhereRaw($pulisci($colonna).' LIKE ?', ['%'.$parola.'%']);
                }
            });
        }

        return $query;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('company_name')->wrap()->label('Ragione sociale')->sortable()
                    ->searchable(query: fn (Builder $query, string $search) => static::cercaPerNome($query, $search))
                    ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state)),
                Tables\Columns\TextColumn::make('emails')->visibleFrom('md')
                    ->label('Email')
                    ->listWithLineBreaks()
                    // LIKE sul testo del JSON invece di JSON_SEARCH: stesso
                    // risultato, senza maiuscole/minuscole, e gira anche su
                    // sqlite (i test).
                    ->searchable(query: fn ($query, string $search) => $query
                        ->whereRaw('LOWER(CAST(emails AS CHAR)) LIKE ?', ['%'.mb_strtolower($search).'%'])),
                // Visibile di default (21/09/2026): il telefono e' il dato che
                // si cerca di piu' nell'elenco, non va aperto il cliente per
                // leggerlo. Per chiamare c'e' "Contatta" in fondo alla riga.
                Tables\Columns\TextColumn::make('phones')
                    ->label('Telefoni')
                    ->formatStateUsing(fn (?string $state) => PhoneNumber::display($state))
                    ->listWithLineBreaks()
                    ->placeholder('—')
                    ->copyable()
                    ->copyableState(fn (?string $state) => PhoneNumber::display($state))
                    ->copyMessage('Telefono copiato')
                    // Solo se nella ricerca ci sono almeno 3 cifre: senza, il
                    // filtro diventava "%%" e trovava TUTTI i clienti con un
                    // telefono (cercando "alex s.r.l." usciva mezzo elenco).
                    ->searchable(query: fn ($query, string $search) => strlen($cifre = preg_replace('/\D/', '', $search)) >= 3
                        ? $query->whereRaw('CAST(phones AS CHAR) LIKE ?', ["%{$cifre}%"])
                        : $query->whereRaw('1 = 0'))
                    ->toggleable(),
                Tables\Columns\TextColumn::make('website')
                    ->label('Sito web')
                    ->placeholder('—')
                    ->url(fn (Customer $record) => $record->website, shouldOpenInNewTab: true)
                    ->limit(30)
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('city')->label('Città')->sortable(),
                Tables\Columns\TextColumn::make('agente.nome')
                    ->label('Agente')
                    ->description(fn (Customer $record) => $record->agente?->zona)
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\IconColumn::make('source')->visibleFrom('md')
                    ->label('Eureka')
                    // Uniformato con la colonna "Da Eureka" di MachineUnitResource
                    // e "Eureka" di ServiceReportResource: icona invece del badge
                    // testuale "Gestionale"/"App", stesso sì/no a colpo d'occhio.
                    ->icon(fn (Customer $record) => match (true) {
                        $record->source === Customer::SOURCE_GESTIONALE, $record->sent_to_gestionale_at !== null => 'heroicon-o-check-circle',
                        default => 'heroicon-o-x-circle',
                    })
                    ->color(fn (Customer $record) => match (true) {
                        $record->source === Customer::SOURCE_GESTIONALE => 'gray',
                        $record->sent_to_gestionale_at !== null => 'success',
                        $record->approved_for_gestionale_at !== null => 'warning',
                        default => 'danger',
                    })
                    ->tooltip(fn (Customer $record) => match (true) {
                        $record->source === Customer::SOURCE_GESTIONALE => 'Origine gestionale',
                        $record->sent_to_gestionale_at !== null => 'Inviato al gestionale il '.$record->sent_to_gestionale_at->format('d/m/Y'),
                        $record->approved_for_gestionale_at !== null => 'Pronto per invio al gestionale (preventivo accettato)',
                        default => 'Non ancora inviato al gestionale',
                    }),
                // Chiesta / non chiesta, come la colonna "Inviato" delle
                // casette. Nascosta di default: serve quando si lavora sulle
                // recensioni, non tutti i giorni.
                Tables\Columns\IconColumn::make('recensione')
                    ->label('Recensione')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (Customer $record) => $record->getAttribute('recensione_chiesta_il') !== null)
                    ->trueIcon('heroicon-s-star')
                    ->falseIcon('heroicon-o-star')
                    ->trueColor('warning')
                    ->falseColor('gray')
                    ->tooltip(fn (Customer $record) => ($quando = $record->getAttribute('recensione_chiesta_il'))
                        ? 'Recensione chiesta il '.Carbon::parse($quando)->format('d/m/Y')
                        : 'Recensione mai chiesta'),
            ])
            ->defaultSort('company_name')
            ->filters([
                // I tre filtri che fanno atterrare la pagina dei controlli
                // (/admin/alex/controlli) sulle sue righe. Prima portavano
                // all'elenco nudo: "vedi tutti i clienti? come faccio a
                // capire i possibili problemi?" (Laura, 27/11/2026). La
                // condizione non e' riscritta qui — e' la stessa che
                // conta sulla scheda, altrimenti il numero annunciato e le
                // righe che si aprono prenderebbero strade diverse.
                //
                // L'etichetta e' una frase e non una parola: chi arriva da
                // un link la legge fra i filtri attivi, in cima alla
                // tabella, ed e' l'unico posto che gli dice perche' sta
                // guardando proprio quelle righe.
                Tables\Filters\Filter::make('controllo_anagrafiche_doppie')
                    ->label('Controllo: stessa P.IVA, stesso nome e stessa citta\'')
                    ->query(fn (Builder $query) => $query->whereIn('id', AnagraficheDoppie::ids())),
                Tables\Filters\Filter::make('controllo_codici_fiscali_ripetuti')
                    ->label('Controllo: stesso codice fiscale su piu\' anagrafiche')
                    ->query(fn (Builder $query) => $query->whereIn('id', AnagraficheDoppie::idsCodiciFiscaliRipetuti())),
                Tables\Filters\Filter::make('controllo_senza_dati_fiscali')
                    ->label('Controllo: lavoro aperto e nessun dato fiscale')
                    ->query(fn (Builder $query) => ClientiSenzaDatiFiscali::applica($query)),
                // "Tutti i clienti di Guirotto": e' il motivo per cui
                // l'agente e' un'anagrafica e non un campo di testo.
                Tables\Filters\SelectFilter::make('agente_id')
                    ->label('Agente')
                    ->relationship('agente', 'nome', fn ($query) => $query->orderBy('nome'))
                    ->getOptionLabelFromRecordUsing(fn (Agente $record) => $record->etichetta())
                    ->searchable()
                    ->preload(),
                Tables\Filters\Filter::make('senza_agente')
                    ->label('Senza agente')
                    ->query(fn ($query) => $query->whereNull('agente_id')),
                Tables\Filters\Filter::make('no_location')
                    ->label('Senza posizione GPS')
                    ->query(fn ($query) => $query->where(function ($inner) {
                        $inner->whereNull('latitude')->orWhereNull('longitude');
                    })),
                Tables\Filters\SelectFilter::make('source')
                    ->label('Origine')
                    ->options([
                        Customer::SOURCE_GESTIONALE => 'Gestionale',
                        Customer::SOURCE_APP => 'App',
                    ]),
                Tables\Filters\Filter::make('ready_for_gestionale')
                    ->label('Pronti per invio al gestionale')
                    ->query(fn ($query) => $query
                        ->where('source', Customer::SOURCE_APP)
                        ->whereNotNull('approved_for_gestionale_at')
                        ->whereNull('sent_to_gestionale_at')),
                Tables\Filters\Filter::make('da_aggiornare_gestionale')
                    ->label('Da aggiornare su Eureka')
                    ->query(fn ($query) => $query->whereNotNull('gestionale_review_flagged_at')),
                Tables\Filters\Filter::make('gestionale_suggested_code')
                    ->label('Collegamento proposto')
                    ->query(fn ($query) => $query->whereNotNull('gestionale_suggested_code')),
                // I due filtri con cui si lavora sulle recensioni: chi ha
                // una Franke installata (33 clienti su 35 la macchina ce
                // l'hanno da prima che il CRM esistesse, quindi partire dai
                // preventivi non li troverebbe) e a chi non e' ancora stata
                // chiesta. Usati insieme danno la lista di lavoro.
                Tables\Filters\Filter::make('ha_franke')
                    ->label('Ha una macchina Franke')
                    ->query(fn ($query) => $query->whereHas(
                        'installedMachineUnits',
                        fn ($q) => $q->whereNull('fusa_in_id')
                            ->where('model_name', 'like', '%FRANKE%')
                            ->where(fn ($m) => $m
                                ->where('model_name', 'like', '%A300%')
                                ->orWhere('model_name', 'like', '%A400%')
                                ->orWhere('model_name', 'like', '%A600%')
                                ->orWhere('model_name', 'like', '%A800%')
                                ->orWhere('model_name', 'like', '%A1000%')
                                ->orWhere('model_name', 'like', '%MYTICO%'))
                    )),
                Tables\Filters\Filter::make('recensione_da_chiedere')
                    ->label('Recensione mai chiesta')
                    ->query(fn ($query) => $query->whereDoesntHave(
                        'richiesteRecensione',
                        fn ($q) => $q->where('status', 'sent')
                    )),
                Tables\Filters\TrashedFilter::make(),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->color('gray'),
                Tables\Actions\ActionGroup::make([
                    ContattaCliente::perTabella(fn (Customer $record) => $record),
                    ChiediRecensione::perTabella(),
                    Tables\Actions\Action::make('scheda_anagrafica')
                        ->label('Scheda anagrafica')
                        ->icon('heroicon-o-document-arrow-down')
                        ->url(fn (Customer $record) => route('customers.scheda-anagrafica', $record)),
                    Tables\Actions\Action::make('cerca_eureka')
                        ->label('Cerca su Eureka')
                        ->icon('heroicon-o-magnifying-glass')
                        ->visible(fn (): bool => Filament::getTenant()?->hasGestionaleEurekaCredentials() ?? false)
                        ->fillForm(fn (Customer $record): array => ['gestionale_code' => $record->gestionale_code])
                        ->form([
                            Forms\Components\Select::make('gestionale_code')
                                ->label('Cliente Eureka')
                                ->searchable()
                                ->getSearchResultsUsing(function (string $search): array {
                                    $client = new EurekaClient(Filament::getTenant());

                                    return collect($client->cercaClienti($search))
                                        ->mapWithKeys(fn (array $item) => [
                                            $item['id'] => trim(collect([
                                                $item['rag_sociale_1'] ?? null,
                                                filled($item['partita_iva'] ?? null) ? "P.IVA {$item['partita_iva']}" : null,
                                                filled($item['citta'] ?? null) ? trim($item['citta']) : null,
                                            ])->filter()->implode(' — ')),
                                        ])
                                        ->all();
                                })
                                ->getOptionLabelUsing(fn ($value) => "Codice gestionale: {$value}")
                                ->required()
                                ->helperText('Digita la ragione sociale per cercare nell\'anagrafica Eureka.'),
                        ])
                        ->action(function (array $data, Customer $record) {
                            try {
                                $record->update(['gestionale_code' => $data['gestionale_code']]);
                                Notification::make()->title('Codice gestionale salvato')->success()->send();
                            } catch (QueryException) {
                                Notification::make()->title('Codice già usato da un altro cliente')->danger()->send();
                            }
                        }),
                    Tables\Actions\Action::make('conferma_collegamento_gestionale')
                        ->label(fn (Customer $record) => 'Conferma collegamento proposto: '.($record->gestionale_suggested_label ?? "#{$record->gestionale_suggested_code}"))
                        ->icon('heroicon-o-link')
                        ->color('warning')
                        ->visible(fn (Customer $record): bool => $record->gestionale_suggested_code !== null)
                        ->requiresConfirmation()
                        ->modalDescription('Il sync automatico ha trovato questo possibile collegamento su Eureka. Confermi?')
                        ->action(function (Customer $record) {
                            $record->update([
                                'gestionale_code' => $record->gestionale_suggested_code,
                                'gestionale_suggested_code' => null,
                                'gestionale_suggested_label' => null,
                            ]);
                            Notification::make()->title('Collegamento confermato')->success()->send();
                        }),
                    Tables\Actions\Action::make('scarta_collegamento_gestionale')
                        ->label('Scarta collegamento proposto')
                        ->icon('heroicon-o-x-mark')
                        ->visible(fn (Customer $record): bool => $record->gestionale_suggested_code !== null)
                        ->requiresConfirmation()
                        ->action(fn (Customer $record) => $record->update([
                            'gestionale_suggested_code' => null,
                            'gestionale_suggested_label' => null,
                        ])),
                    Tables\Actions\Action::make('segna_inviato_gestionale')
                        ->label('Segna come inviato al gestionale')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('success')
                        ->visible(fn (Customer $record) => $record->readyForGestionaleSync())
                        ->requiresConfirmation()
                        ->action(fn (Customer $record) => $record->markSentToGestionale()),
                    Tables\Actions\Action::make('segna_aggiornato_gestionale')
                        ->label('Segna come controllato (chiudi segnalazione)')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->visible(fn (Customer $record) => $record->gestionale_review_flagged_at !== null)
                        ->requiresConfirmation()
                        ->modalDescription('Non scrive nulla su Eureka: toglie solo la segnalazione da questo cliente, per dire "ho controllato".')
                        ->action(fn (Customer $record) => $record->dismissGestionaleReview()),
                ])
                    ->label('Eureka')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\EditAction::make()
                        ->color('gray'),
                    Tables\Actions\DeleteAction::make()
                        ->before(function (Customer $record, Tables\Actions\DeleteAction $action) {
                            if ($record->hasBlockingRelatedRecords()) {
                                Notification::make()
                                    ->title('Impossibile eliminare')
                                    ->body('Questo cliente ha ancora preventivi, offerte, rapportini o macchine installate collegate.')
                                    ->danger()
                                    ->send();

                                $action->halt();
                            }
                        }),
                    Tables\Actions\RestoreAction::make(),
                    Tables\Actions\ForceDeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                // Le schede anagrafiche in un PDF solo, da stampare e
                // spedire: una campagna si fa a pacchi, non aprendo un
                // cliente alla volta (richiesta dell'ufficio, 04/09/2026).
                // Fuori dal gruppo "azioni di massa" perche' e' l'unica non
                // distruttiva e la si cerca subito.
                // Assegnare l'agente cliente per cliente vuol dire non farlo
                // mai: sono millecinquecento. Si selezionano e si assegnano.
                Tables\Actions\BulkAction::make('assegna_agente')
                    ->label('Assegna agente')
                    ->icon('heroicon-o-identification')
                    ->color('gray')
                    ->deselectRecordsAfterCompletion()
                    ->form([
                        Forms\Components\Select::make('agente_id')
                            ->label('Agente')
                            ->options(fn () => Agente::query()
                                ->where('attivo', true)
                                ->orderBy('nome')
                                ->get()
                                ->mapWithKeys(fn (Agente $a) => [$a->getKey() => $a->etichetta()])
                                ->all())
                            ->searchable()
                            ->required()
                            ->helperText('Lo stesso agente a tutti i clienti selezionati. Per toglierlo, si svuota il campo sulla scheda.'),
                    ])
                    ->action(function (Collection $records, array $data) {
                        Customer::whereKey($records->pluck('id'))->update(['agente_id' => $data['agente_id']]);

                        Notification::make()
                            ->title($records->count().' '.($records->count() === 1 ? 'cliente assegnato' : 'clienti assegnati'))
                            ->success()
                            ->send();
                    }),
                Tables\Actions\BulkAction::make('schede_anagrafiche')
                    ->label('Stampa schede anagrafiche')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records) {
                        $schede = $records
                            ->sortBy(fn (Customer $c) => mb_strtolower((string) ($c->company_name ?: $c->full_name)))
                            ->map(fn (Customer $c) => [
                                'valori' => SchedaAnagraficaData::for($c),
                                'conteggi' => SchedaAnagraficaData::conteggi($c),
                            ])->values()->all();

                        $byte = SchedaAnagraficaPdf::moltiClienti($schede, $records->first()?->tenant);

                        // Come per la scheda singola: "attachment", perche'
                        // aperto nel visualizzatore del browser il modulo
                        // perde i campi precompilati.
                        return response()->streamDownload(
                            fn () => print ($byte),
                            'schede-anagrafiche-'.now()->format('Y-m-d').'.pdf',
                            ['Content-Type' => 'application/pdf'],
                        );
                    }),
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->before(function (Collection $records, Tables\Actions\DeleteBulkAction $action) {
                            $blocked = $records->filter(fn (Customer $record) => $record->hasBlockingRelatedRecords());

                            if ($blocked->isNotEmpty()) {
                                Notification::make()
                                    ->title('Alcuni clienti non sono stati eliminati')
                                    ->body('Hanno ancora preventivi, offerte, rapportini o macchine installate collegate: '.$blocked->pluck('full_name')->map(fn ($name) => DisplayName::titleCase($name))->implode(', ').'.')
                                    ->danger()
                                    ->send();

                                $action->halt();
                            }
                        }),
                    Tables\Actions\RestoreBulkAction::make(),
                    Tables\Actions\ForceDeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('Nessun cliente ancora')
            ->emptyStateDescription('Aggiungi il primo cliente con "Nuovo".')
            ->emptyStateIcon('heroicon-o-user-group');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'view' => Pages\ViewCustomer::route('/{record}'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            DocumentiRelationManager::class,
            MacchinariRelationManager::class,
            RichiesteRelationManager::class,
            QuotesRelationManager::class,
            NoleggiRelationManager::class,
            LavaggiRelationManager::class,
            ServiceReportsRelationManager::class,
        ];
    }
}
