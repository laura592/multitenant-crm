<?php

namespace App\Filament\Resources\QuoteResource\RelationManagers;

use App\Filament\Actions\ConfigureMachineAction;
use App\Filament\Forms\MoneyInput;
use App\Filament\Resources\QuoteResource\Pages\ViewQuote;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ContrattoAssistenza as ContrattoAssistenzaFirmato;
use App\Models\MachineUnit;
use App\Models\Product;
use App\Models\QuoteProduct;
use App\Support\Assistenza\ContrattoAssistenza;
use App\Support\Assistenza\ContrattoAssistenzaPdf;
use App\Support\DisplayName;
use Filament\Forms;
use Filament\Forms\Components\Component;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

class QuoteProductsRelationManager extends RelationManager
{
    protected static string $relationship = 'quoteProducts';

    protected static ?string $title = 'Righe preventivo';

    /**
     * Solo su Modifica: su Visualizza le righe sono gia' elencate (in sola
     * lettura, con opzioni annidate) dall'infolist di QuoteResource - due
     * tabelle uguali una sotto l'altra (una editabile con "Nuovo"/azioni su
     * una pagina di sola visualizzazione) confondevano piu' che aiutare.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if ($pageClass === ViewQuote::class) {
            return false;
        }

        return parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            // Filtri solo per restringere l'elenco sotto (dehydrated(false):
            // non sono un campo della riga preventivo, si azzerano al
            // riaprire il form) — cercare per nome su 600+ prodotti era il
            // problema segnalato, stesso pattern di filtro a cascata gia'
            // che gli ordini materiali usavano per i materiali.
            Forms\Components\Grid::make(2)
                ->schema([
                    Forms\Components\Select::make('brand_filter')
                        ->label('Brand')
                        ->options(fn () => Brand::query()->orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(fn (Forms\Set $set) => $set('product_id', null))
                        ->dehydrated(false),
                    Forms\Components\Select::make('category_filter')
                        ->label('Categoria')
                        ->options(fn () => self::categoryFilterOptions())
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(fn (Forms\Set $set) => $set('product_id', null))
                        ->dehydrated(false),
                ]),
            Forms\Components\Select::make('product_id')
                ->label('Prodotto')
                ->options(fn (Forms\Get $get) => Product::query()
                    ->when($get('brand_filter'), fn ($q, $brandId) => $q->where('brand_id', $brandId))
                    ->when($get('category_filter'), fn ($q, $categoryId) => $q->whereIn('category_id', self::categoryAndDescendantIds($categoryId)))
                    ->pluck('name', 'id'))
                ->searchable()
                ->live()
                // A differenza del wizard macchina (ConfigureMachineAction),
                // qui il prezzo restava vuoto e andava digitato a mano:
                // rischio concreto di prezzo sbagliato/obsoleto sulle righe
                // aggiunte manualmente (extra fuori wizard). Resta comunque
                // modificabile dopo la precompilazione.
                ->afterStateUpdated(function (?string $state, Forms\Set $set) {
                    if ($state) {
                        // formattato all'italiana: il valore grezzo del database
                        // (300.00) verrebbe letto dalla maschera come 30.000
                        $set('price', MoneyInput::format(Product::find($state)?->getCurrentPrice()?->price));
                    }
                })
                ->required(),
            /*
             | quantity, price, discount e tax sono NOT NULL a database.
             |
             | Svuotare il campo mandava NULL, l'insert falliva e l'utente
             | vedeva solo "Qualcosa e' andato storto" senza sapere cosa.
             | Un campo sconto vuoto vuol dire "nessuno sconto", non "errore":
             | lo si normalizza a zero invece di rifiutare il salvataggio.
             */
            Forms\Components\TextInput::make('quantity')
                ->label('Quantità')
                ->numeric()
                ->minValue(0)
                ->default(1)
                ->required()
                ->dehydrateStateUsing(fn ($state) => blank($state) ? 1 : $state),
            MoneyInput::make('price')
                ->label('Prezzo (€)')
                ->prefix('€')
                ->required()
                ->dehydrateStateUsing(fn ($state) => blank($state) ? 0 : $state),
            Forms\Components\TextInput::make('discount')
                ->label('Sconto (%)')
                ->numeric()
                ->minValue(0)
                ->maxValue(100)
                ->default(0)
                ->placeholder('0')
                ->helperText('Vuoto = nessuno sconto.')
                ->dehydrateStateUsing(fn ($state) => blank($state) ? 0 : $state),
            Forms\Components\TextInput::make('tax')
                ->label('IVA (%)')
                ->numeric()
                ->minValue(0)
                ->maxValue(100)
                ->default(22)
                ->dehydrateStateUsing(fn ($state) => blank($state) ? 0 : $state),
        ]);
    }

    /**
     * Ricalcola i totali e avvisa la pagina del preventivo.
     *
     * Senza l'evento, il riquadro Totali e la Panoramica rapida restavano
     * fermi ai numeri di prima finche' non si premeva "Ricalcola totali" o
     * non si ricaricava la pagina: cambiavi un prezzo e l'imponibile non si
     * muoveva, il che fa sembrare che la modifica non sia stata presa.
     */
    private function ricalcolaEAvvisa(RelationManager $livewire): void
    {
        $livewire->getOwnerRecord()->updateTotal();
        $livewire->dispatch('totaliPreventivoAggiornati');
    }

    /**
     * Il modulo con cui si registra un contratto rientrato.
     *
     * Il canone arriva gia' calcolato ma resta modificabile: il contratto lo
     * lega al listino in vigore il giorno della stipula, e se la firma e'
     * arrivata dopo un cambio di listino il numero giusto e' quello scritto
     * sulla carta, non quello che il programma ricalcola oggi.
     *
     * @return array<int, Component>
     */
    private static function formContrattoFirmato(QuoteProduct $record): array
    {
        $calcolo = ContrattoAssistenza::dellaRiga($record);
        $cliente = $record->quote?->customer;

        return [
            Forms\Components\Placeholder::make('chi')
                ->label('Cliente')
                ->content(DisplayName::titleCase($cliente?->company_name) ?: ($cliente?->company_name ?: '—')),
            Forms\Components\Placeholder::make('che_contratto')
                ->label('Contratto')
                ->content(($calcolo['nome'] ?? '—').' — '.(int) ($calcolo['percentuale'] ?? 0).'% su € '
                    .number_format((float) ($calcolo['base'] ?? 0), 2, ',', '.')),
            Forms\Components\TextInput::make('canone')
                ->label('Canone annuo concordato')
                ->numeric()
                ->prefix('€')
                ->required()
                ->default(round((float) ($calcolo['canone'] ?? 0), 2)),
            Forms\Components\DatePicker::make('decorrenza')
                ->label('Decorrenza')
                ->helperText('La data di attivazione scritta sul contratto: da qui partono l\'anno e tutti i rinnovi.')
                ->required()
                ->default(now()),
            Forms\Components\DatePicker::make('firmato_il')
                ->label('Firmato il')
                ->default(now()),
            Forms\Components\Toggle::make('doppia_firma')
                ->label('C\'è anche la firma del riquadro artt. 1341-1342')
                ->helperText('La seconda firma in fondo all\'ultima pagina. Senza, il rinnovo automatico, gli interessi di mora e il foro non sono opponibili.')
                ->inline(false),
            Forms\Components\Select::make('machine_unit_id')
                ->label('Macchina coperta')
                ->helperText('La matricola, se già censita a nome di questo cliente.')
                ->options(fn () => MachineUnit::query()
                    ->whereNotNull('serial_number')
                    ->where(fn ($q) => $q->where('current_customer_id', $cliente?->getKey())
                        ->orWhere('billing_customer_id', $cliente?->getKey()))
                    ->get()
                    ->mapWithKeys(fn (MachineUnit $m) => [$m->id => trim($m->serial_number.' — '.($m->model_name ?: ''), ' —')])
                    ->all())
                ->searchable(),
            Forms\Components\FileUpload::make('copia_firmata_path')
                ->label('Copia firmata')
                ->disk('local')
                ->visibility('private')
                ->directory('contratti-assistenza/copie-firmate')
                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                ->downloadable(),
            Forms\Components\Textarea::make('note')->label('Note')->rows(2),
        ];
    }

    private static function modelloMancante(QuoteProduct $record): bool
    {
        return ContrattoAssistenzaPdf::modello((string) $record->contratto_assistenza, $record->quote?->tenant_id) === null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('product.name')
            ->paginated(false)
            ->modifyQueryUsing(fn ($query) => $query
                // Raggruppa per riga macchina base (id della base o parent_id)
                // e mostra sempre la base prima delle sue opzioni figlie.
                ->orderByRaw('COALESCE(parent_quote_product_id, id)')
                ->orderByRaw('parent_quote_product_id IS NOT NULL')
                ->orderBy('created_at'))
            ->columns([
                Tables\Columns\TextColumn::make('product.name')
                    ->label('Prodotto')
                    ->formatStateUsing(fn (QuoteProduct $record, string $state) => $record->isOption() ? "↳ {$state}" : $state),
                Tables\Columns\TextColumn::make('quantity')->label('Quantità'),
                Tables\Columns\TextColumn::make('price')->label('Prezzo')->money('EUR'),
                Tables\Columns\TextColumn::make('discount')->label('Sconto')->suffix('%'),
                Tables\Columns\TextColumn::make('tax')->label('IVA')->suffix('%'),
                Tables\Columns\TextColumn::make('total')->label('Totale')->money('EUR')
                    ->summarize(Sum::make()->label('Totale complessivo')->money('EUR')),
                // Canone annuo del contratto: accanto, mai dentro il totale.
                Tables\Columns\TextColumn::make('contratto_assistenza')
                    ->label('Contratto')
                    ->state(function (QuoteProduct $record): ?string {
                        $c = $record->isBase() ? ContrattoAssistenza::dellaRiga($record) : null;

                        return $c ? $c['nome'].' · € '.number_format($c['canone'], 2, ',', '.').'/anno' : null;
                    })
                    ->badge()
                    ->color('info')
                    ->placeholder(''),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->after(fn (RelationManager $livewire) => $this->ricalcolaEAvvisa($livewire)),
            ])
            ->actions([
                ConfigureMachineAction::makeEdit(),
                Tables\Actions\Action::make('contratto_pdf')
                    ->label('Contratto')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->visible(fn (QuoteProduct $record) => $record->isBase() && ContrattoAssistenza::dellaRiga($record) !== null)
                    // Il modello sta in Documenti: se l'ufficio non l'ha
                    // caricato il pulsante resta, spento, e dice perche'.
                    ->disabled(fn (QuoteProduct $record) => static::modelloMancante($record))
                    ->tooltip(fn (QuoteProduct $record) => static::modelloMancante($record)
                        ? 'Manca il modello del contratto '.ContrattoAssistenza::nome($record->contratto_assistenza).': caricalo in Magazzino → Documenti.'
                        : null)
                    ->url(fn (QuoteProduct $record) => route('quotes.contratto', [$record->quote_id, $record]))
                    ->openUrlInNewTab(),
                // Il contratto nasce QUANDO TORNA INDIETRO FIRMATO, non
                // all'accettazione del preventivo (Laura, 01/12/2026): finche'
                // la carta non rientra non c'e' niente da fatturare e niente
                // da rinnovare. Da qui si registra, coi dati del preventivo
                // gia' dentro — cliente, macchina, tipo e il canone calcolato
                // su quella fornitura, che il contratto lega al listino in
                // vigore il giorno della firma e non va piu' ricalcolato.
                Tables\Actions\Action::make('contratto_firmato')
                    ->label('Contratto firmato')
                    ->icon('heroicon-o-shield-check')
                    ->color('success')
                    ->visible(fn (QuoteProduct $record) => $record->isBase()
                        && ContrattoAssistenza::dellaRiga($record) !== null
                        && ! ContrattoAssistenzaFirmato::query()->where('quote_product_id', $record->getKey())->exists())
                    ->modalHeading('Registra il contratto rientrato firmato')
                    ->modalDescription('Da qui nasce il contratto vero: quello che si rinnova, che genera il canone ogni anno e che compare in Vendite → Contratti di assistenza.')
                    ->form(fn (QuoteProduct $record) => static::formContrattoFirmato($record))
                    ->action(function (QuoteProduct $record, array $data) {
                        $calcolo = ContrattoAssistenza::dellaRiga($record);
                        $macchina = $record->quote?->customer;

                        $contratto = ContrattoAssistenzaFirmato::create([
                            'tenant_id' => $record->quote?->tenant_id,
                            'customer_id' => $macchina?->getKey(),
                            'machine_unit_id' => $data['machine_unit_id'] ?? null,
                            'quote_id' => $record->quote_id,
                            'quote_product_id' => $record->getKey(),
                            'tipo' => (string) $record->contratto_assistenza,
                            'canone' => $data['canone'],
                            'base_listino' => $calcolo['base'] ?? null,
                            'decorrenza' => $data['decorrenza'],
                            'firmato_il' => $data['firmato_il'] ?? null,
                            'doppia_firma' => (bool) ($data['doppia_firma'] ?? false),
                            'copia_firmata_path' => $data['copia_firmata_path'] ?? null,
                            'note' => $data['note'] ?? null,
                        ]);

                        Notification::make()
                            ->title('Contratto registrato')
                            ->body($contratto->nome().' · € '.number_format((float) $contratto->canone, 2, ',', '.')
                                .'/anno · primo rinnovo il '.$contratto->prossimaScadenza()->format('d/m/Y')
                                .($contratto->doppia_firma ? '' : ' — attenzione: manca la seconda firma (artt. 1341-1342).'))
                            ->success()
                            ->persistent()
                            ->send();
                    }),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\EditAction::make()
                        ->after(fn (RelationManager $livewire) => $this->ricalcolaEAvvisa($livewire)),
                    Tables\Actions\DeleteAction::make()
                        ->after(fn (RelationManager $livewire) => $this->ricalcolaEAvvisa($livewire)),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->after(fn (RelationManager $livewire) => $this->ricalcolaEAvvisa($livewire)),
                ]),
            ]);
    }

    #[On('quoteProductsUpdated')]
    public function refreshAfterMachineConfigured(): void
    {
        // Handler vuoto: la presenza dell'attributo #[On] forza Livewire a
        // ri-renderizzare il componente quando ConfigureMachineAction crea le
        // righe scrivendo direttamente sul modello (fuori dal ciclo form di
        // questo RelationManager) - senza questo, le nuove righe restano
        // invisibili finche' non si interagisce di nuovo con la tabella.
    }

    /**
     * Elenco per la tendina "Categoria": le figlie compaiono raggruppate
     * sotto il nome del genitore (Filament mostra un array annidato come
     * optgroup), le categorie senza figli restano piatte. Un genitore con
     * figlie ottiene anche una voce propria "(tutte)" per poterlo scegliere
     * come filtro complessivo, non solo le sue figlie una per una.
     *
     * @return array<int|string, mixed>
     */
    private static function categoryFilterOptions(): array
    {
        $categories = Category::query()->orderBy('name')->get(['id', 'name', 'parent_id']);
        $childrenByParent = $categories->whereNotNull('parent_id')->groupBy('parent_id');

        $options = [];

        foreach ($categories->whereNull('parent_id') as $parent) {
            $children = $childrenByParent->get($parent->id, collect());

            if ($children->isEmpty()) {
                $options[$parent->id] = $parent->name;

                continue;
            }

            $options[$parent->name] = [$parent->id => "{$parent->name} (tutte)"]
                + $children->pluck('name', 'id')->all();
        }

        return $options;
    }

    /**
     * Un genitore selezionato come filtro deve includere anche i prodotti
     * delle sue categorie figlie, non solo quelli con quella categoria
     * esatta — altrimenti scegliere il genitore darebbe risultati vuoti o
     * incompleti (vedi categoryFilterOptions(), che propone il genitore
     * proprio per coprire "tutte" le figlie insieme).
     *
     * @return array<int, string>
     */
    private static function categoryAndDescendantIds(string $categoryId): array
    {
        $childIds = Category::query()->where('parent_id', $categoryId)->pluck('id')->all();

        return [$categoryId, ...$childIds];
    }
}
