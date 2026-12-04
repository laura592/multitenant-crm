<?php

namespace App\Filament\Resources;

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
            Forms\Components\Section::make('Di chi e di che macchina')
                ->columns(2)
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
                ->description('Le voci del listino ufficiale Franke su cui si calcola il canone. La loro somma è la base di listino.')
                ->schema([
                    Forms\Components\TextInput::make('descrizione')
                        ->label('Oggetto del contratto')
                        ->helperText('Come comparirà sul contratto, es. "Franke A400 FM CM con unità di raffreddamento SU05 CM".')
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Forms\Components\Repeater::make('configurazione')
                        ->label('Voci a listino')
                        ->addActionLabel('Aggiungi una voce')
                        ->columns(12)
                        // Senza, il confronto fra i due canoni qui sotto non
                        // si aggiorna mentre si compila: Filament ricalcola i
                        // Placeholder solo quando qualcosa e' live.
                        ->live()
                        ->defaultItems(0)
                        // Sei voci aperte sono sei blocchi da quattro campi:
                        // in modifica si cerca un numero, non si ricompila
                        // tutto. Chiuse mostrano "voce — € prezzo" su una
                        // riga sola. In creazione restano aperte, perche'
                        // lì si sta scrivendo.
                        ->collapsible()
                        ->collapsed(fn (string $operation): bool => $operation === 'edit')
                        ->itemLabel(fn (array $state): ?string => filled($state['voce'] ?? null)
                            ? $state['voce'].' — € '.number_format((float) ($state['prezzo'] ?? 0), 2, ',', '.')
                            : null)
                        ->schema([
                            // Pescare dal catalogo evita di ribattere nome e
                            // prezzo, ma la voce resta una COPIA: un listino
                            // aggiornato non deve cambiare il conto di un
                            // contratto gia' firmato (artt. 8 e 9: la base e'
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
                                ->label('Voce')
                                ->required()
                                ->columnSpan(4),
                            Forms\Components\Select::make('perche')
                                ->label('Rientra come')
                                ->options([
                                    'macchina' => 'Macchina',
                                    'sistema latte' => 'Sistema latte',
                                    'optional' => 'Optional',
                                ])
                                ->default('optional')
                                ->columnSpan(2),
                            Forms\Components\TextInput::make('prezzo')
                                ->label('Listino')
                                ->numeric()
                                ->prefix('€')
                                ->required()
                                ->live(onBlur: true)
                                ->columnSpan(2),
                        ])
                        ->columnSpanFull(),
                ]),

            Forms\Components\Section::make('I due contratti')
                ->columns(3)
                ->schema([
                    // Il confronto e' il motivo per cui si apre questa
                    // pagina: non "quanto costa il Full", ma quanto costano
                    // tutti e due, sulla stessa macchina.
                    Forms\Components\Placeholder::make('confronto')
                        ->label('Quanto costano, su questa configurazione')
                        ->content(fn (Forms\Get $get) => static::confronto($get))
                        ->columnSpanFull(),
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
                    Forms\Components\TextInput::make('base_listino')
                        ->label('Base di listino')
                        ->helperText('La somma delle voci qui sopra. Si può scrivere a mano solo se non se ne elenca nessuna.')
                        ->numeric()
                        ->prefix('€')
                        ->disabled(fn (Forms\Get $get): bool => filled(array_filter((array) $get('configurazione'))))
                        ->dehydrated(),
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
                        ->disk('public')
                        ->directory('contratti-assistenza')
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                        ->downloadable()
                        ->columnSpanFull(),
                ]),

            Forms\Components\Section::make('Vita del contratto')
                ->columns(3)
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
            ->columns([
                Tables\Columns\TextColumn::make('customer.company_name')
                    ->label('Cliente')
                    ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state) ?: $state)
                    ->wrap()
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('machineUnit.serial_number')
                    ->label('Matricola')
                    ->placeholder('—')
                    ->searchable(),
                Tables\Columns\TextColumn::make('descrizione')
                    ->label('Oggetto')
                    ->limit(34)
                    ->tooltip(fn (ContrattoAssistenza $record) => $record->descrizione)
                    ->placeholder('—')
                    ->toggleable(),
                // Nullo finche' il cliente non sceglie: una proposta e' due
                // contratti, non uno.
                Tables\Columns\TextColumn::make('tipo')
                    ->label('Tipo')
                    ->badge()
                    ->placeholder('da scegliere')
                    ->formatStateUsing(fn (?string $state) => $state ? Tariffa::nome($state) : null)
                    ->color(fn (?string $state) => $state === Tariffa::FULL ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('canone')
                    ->label('Canone')
                    ->money('EUR')
                    ->sortable(),
                Tables\Columns\TextColumn::make('decorrenza')
                    ->label('Dal')
                    ->date('d/m/Y')
                    ->sortable(),
                // Non e' una colonna del database: la scadenza si calcola
                // sempre dalla decorrenza, perche' una data salvata e non
                // aggiornata al primo rinnovo fa fatturare un contratto
                // scaduto.
                Tables\Columns\TextColumn::make('prossima_scadenza')
                    ->label('Prossimo rinnovo')
                    ->state(fn (ContrattoAssistenza $record) => $record->disdetto() || $record->esaurito()
                        ? null
                        : $record->prossimaScadenza()->format('d/m/Y'))
                    ->placeholder('—')
                    ->description(fn (ContrattoAssistenza $record) => $record->esaurito()
                        ? 'quinto anno compiuto'
                        : ($record->disdetto() ? 'disdetto' : 'anno '.$record->annoInCorso())),
                Tables\Columns\TextColumn::make('stato')
                    ->label('Stato')
                    ->badge()
                    ->state(fn (ContrattoAssistenza $record) => $record->stato())
                    ->color(fn (string $state) => match ($state) {
                        'attivo' => 'success',
                        'in scadenza' => 'warning',
                        'disdetto', 'terminato' => 'gray',
                        'bozza' => 'gray',
                        'proposto' => 'info',
                        default => 'danger',
                    }),
                Tables\Columns\IconColumn::make('da_fatturare')
                    ->label('Canone da fatturare')
                    ->state(fn (ContrattoAssistenza $record) => $record->daFatturare())
                    ->boolean()
                    ->trueIcon('heroicon-o-exclamation-circle')
                    ->falseIcon('heroicon-o-check-circle')
                    ->trueColor('warning')
                    ->falseColor('gray'),
                Tables\Columns\IconColumn::make('copia_firmata_path')
                    ->label('Copia firmata')
                    ->state(fn (ContrattoAssistenza $record) => filled($record->copia_firmata_path))
                    ->boolean()
                    ->toggleable(),
                Tables\Columns\IconColumn::make('doppia_firma')
                    ->label('2ª firma')
                    ->tooltip('Il riquadro degli artt. 1341-1342: senza, il rinnovo automatico non è opponibile.')
                    ->boolean()
                    ->toggleable(),
            ])
            ->filters([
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
                    ->query(fn (Builder $query) => $query->whereNull('copia_firmata_path')),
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
                    ->label('Manda le due bozze')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('primary')
                    ->visible(fn (ContrattoAssistenza $record) => $record->proposta())
                    ->modalHeading('Manda al cliente le due bozze di contratto')
                    ->modalSubmitActionLabel('Invia')
                    ->form(fn (ContrattoAssistenza $record) => static::formInvio($record))
                    ->action(fn (ContrattoAssistenza $record, array $data) => static::invia($record, $data)),
                Tables\Actions\Action::make('fatturato')
                    ->label('Canone fatturato')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (ContrattoAssistenza $record) => $record->daFatturare())
                    ->requiresConfirmation()
                    ->modalDescription(fn (ContrattoAssistenza $record) => 'Segna come fatturata l\'annualità che scade il '
                        .$record->prossimaScadenza()->format('d/m/Y').'. Non emette nessuna fattura: aggiorna solo la data.')
                    ->action(fn (ContrattoAssistenza $record) => $record->update([
                        'fatturato_fino_al' => $record->prossimaScadenza(),
                    ])),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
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
            AllegatiEmail::make(fn (Forms\Get $get) => static::nomiAllegati($record, (array) $get('offerte_caffe'), (array) $get('altri_allegati'))),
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

        $righe = ['<p>Gentile '.e($nome).',</p>'];
        $righe[] = '<p>in allegato i due contratti di assistenza Franke'
            .($record->descrizione ? ' per '.e($record->descrizione) : '').'.</p>';
        $righe[] = '<ul>';

        foreach ($record->opzioni() as $opzione) {
            $righe[] = '<li><strong>'.e($opzione['nome']).'</strong> — '
                .(int) $opzione['percentuale'].'% del valore di listino, '
                .$euro($opzione['canone']).' + IVA all\'anno'
                .($opzione['tipo'] === Tariffa::EASY ? ', attivabile dal secondo anno, alla scadenza della garanzia' : '')
                .'.</li>';
        }

        $righe[] = '</ul>';
        $righe[] = '<p>Se uno dei due vi interessa, basta firmarlo e rimandarcelo: sull\'ultima pagina '
            .'ci sono due firme, servono entrambe.</p>';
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
    protected static function nomiAllegati(ContrattoAssistenza $record, array $offerte, array $altri): array
    {
        $nomi = collect(Tariffa::TIPI)
            ->keys()
            ->map(fn (string $tipo) => ContrattoAssistenzaPdf::nomeFile($record, $tipo))
            ->all();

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

            foreach (array_keys(Tariffa::TIPI) as $tipo) {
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
                ->send(new ContrattoAssistenzaMail($record, $allegati, $data['custom_message'] ?? null));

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

    /** La base di listino mentre si compila: la somma delle voci elencate. */
    protected static function base(Forms\Get $get): float
    {
        $voci = array_filter((array) $get('configurazione'));

        if ($voci === []) {
            return (float) $get('base_listino');
        }

        return round(collect($voci)->sum(fn ($v) => (float) ($v['prezzo'] ?? 0)), 2);
    }

    /** I due canoni a confronto, come li vede chi compila. */
    protected static function confronto(Forms\Get $get): HtmlString
    {
        $base = static::base($get);

        if ($base <= 0) {
            return new HtmlString('<span style="opacity:.7;">Elenca le voci di listino qui sopra e i due canoni compaiono qui.</span>');
        }

        $euro = fn (float $n) => '€ '.number_format($n, 2, ',', '.');
        $out = '<div style="display:flex;gap:1.5rem;flex-wrap:wrap;">';

        foreach (Tariffa::TIPI as $tipo => $t) {
            $scelto = $get('tipo') === $tipo;
            $out .= '<div style="flex:1 1 12rem;padding:.6rem .9rem;border-radius:.5rem;'
                .'border:1px solid '.($scelto ? '#16a34a' : 'rgba(148,163,184,.4)').';'
                .($scelto ? 'background:rgba(22,163,74,.06);' : '').'">'
                .'<div style="font-size:.75rem;opacity:.7;">'.e($t['nome']).' · '.(int) $t['percentuale'].'% del listino</div>'
                .'<div style="font-size:1.25rem;font-weight:700;">'.$euro($base * $t['percentuale'] / 100).'</div>'
                .'<div style="font-size:.75rem;opacity:.7;">all\'anno, IVA esclusa</div>'
                .'</div>';
        }

        $out .= '</div><div style="margin-top:.5rem;font-size:.8rem;opacity:.75;">Base di listino '.$euro($base)
            .'. L\'Easy-Service si attiva dal secondo anno, alla scadenza della garanzia.</div>';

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
