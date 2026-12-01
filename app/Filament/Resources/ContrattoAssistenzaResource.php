<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ContrattoAssistenzaResource\Pages;
use App\Models\ContrattoAssistenza;
use App\Models\Customer;
use App\Models\MachineUnit;
use App\Support\Assistenza\ContrattoAssistenza as Tariffa;
use App\Support\DisplayName;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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

            Forms\Components\Section::make('Il contratto')
                ->columns(3)
                ->schema([
                    Forms\Components\Select::make('tipo')
                        ->label('Tipo')
                        ->options(collect(Tariffa::TIPI)->map(fn (array $t) => $t['nome'].' ('.(int) $t['percentuale'].'%)')->all())
                        ->required(),
                    Forms\Components\TextInput::make('canone')
                        ->label('Canone annuo')
                        ->helperText('Quello concordato alla firma: il contratto lo lega al listino in vigore quel giorno.')
                        ->numeric()
                        ->prefix('€')
                        ->required(),
                    Forms\Components\TextInput::make('base_listino')
                        ->label('Base di listino')
                        ->helperText('La fornitura su cui è calcolato. Solo per ricostruire il conto.')
                        ->numeric()
                        ->prefix('€'),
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
                Tables\Columns\TextColumn::make('tipo')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => Tariffa::nome($state))
                    ->color(fn (string $state) => $state === Tariffa::FULL ? 'success' : 'gray'),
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
            ->emptyStateHeading('Nessun contratto di assistenza registrato')
            ->emptyStateDescription('Un contratto si registra quando torna indietro firmato: lo si fa dal preventivo, con l\'azione "Contratto firmato" sulla riga della macchina.');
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
