<?php

namespace App\Filament\Actions;

use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\ProductOptionSlot;
use App\Models\Quote;
use App\Models\QuoteProduct;
use App\Support\Assistenza\ContrattoAssistenza;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\Wizard\Step;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action as TableAction;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Wizard di configurazione macchina (files/PRD.md §3.1, files/DATABASE-SCHEMA.md):
 * famiglia -> variante base -> uno step per ciascuno slot noto (unità di
 * raffreddamento, macinacaffè, dosatori, vapore, ...) -> riepilogo. Ogni
 * step e' nascosto automaticamente se la macchina scelta non ha uno slot
 * di quel nome - "Altre opzioni" fa da rete di sicurezza per qualunque slot
 * non tra quelli noti, cosi' nessuno slot sparisce mai anche se in futuro
 * comparira' un nome nuovo. La lista di step resta STATICA tra un render e
 * l'altro (solo contenuto/visibilita' sono reattivi): un closure sull'intero
 * array di step spezza l'idratazione Livewire dei componenti.
 *
 * Uno slot obbligatorio con un solo componente ammesso e' auto-incluso senza
 * scelta dell'utente (equivalente al vecchio "compatibilita' required");
 * uno slot obbligatorio con piu' componenti ammessi richiede comunque una
 * scelta dell'utente (min 1), a differenza del vecchio sistema che non
 * supportava "obbligatorio ma a scelta".
 *
 * Prezzo sempre visibile accanto a ogni opzione (nome variante inclusa),
 * per poter decidere consapevolmente durante la selezione.
 */
class ConfigureMachineAction
{
    /**
     * slot_name -> etichetta step.
     *
     * Pubblica perche' e' l'elenco con cui si chiamano le sezioni in tutto il
     * programma, non un dettaglio del configuratore: lo leggono anche
     * l'import dei listini e la migrazione che ha messo in italiano le
     * etichette salvate sui prodotti (01/12/2026). Prima i titoli dei passi
     * stavano qui e le etichette sui prodotti le scriveva ogni import per
     * conto suo, ed e' cosi' che meta' catalogo e' finito con "Grinder"
     * nella scheda del prodotto e "Macinacaffe'" nel configuratore.
     */
    public const KNOWN_SLOTS = [
        'cooling_unit' => 'Unità di raffreddamento',
        'grinder' => 'Macinacaffè',
        'powder' => 'Dosatori polvere',
        'steam' => 'Lancia vapore',
        // Passo suo e non mescolati agli accessori: un lettore di monete non
        // e' un kit di pulizia, e a catalogo ce ne sono 55 fra gettoniere,
        // cambiamonete e alloggiamenti per i vari lettori. Mescolati
        // renderebbero illeggibile il passo degli accessori
        // (Laura, 07/10/2026).
        'payment' => 'Sistemi di pagamento',
        'addon' => 'Accessori aggiuntivi',
        'color' => 'Colore/Estetica',
        'power' => 'Alimentazione',
        'license' => 'Licenze e servizi',
    ];

    /**
     * Lo slot il cui passo e' stato tolto perche' duplicava "Sistema di
     * conteggio": resta in KNOWN_SLOTS solo per non ricadere in "Altre
     * opzioni".
     */
    protected const SLOT_CONTEGGIO_DOPPIONE = 'payment';

    public static function make(): Action
    {
        return Action::make('configureMachine')
            ->label('Configura macchina')
            ->icon('heroicon-o-cog-6-tooth')
            ->modalWidth('3xl')
            ->modalHeading('Configura macchina')
            // Passi cliccabili: chi configura la decima macchina sa gia'
            // dove vuole andare, e passare per tutti i passi ogni volta e'
            // tempo perso (Laura, 07/10/2026).
            ->skippableSteps()
            ->steps(static::buildSteps())
            ->action(function (array $data, Quote $record, $livewire) {
                static::createQuoteProducts($record, $data);

                // Le righe sono create scrivendo sul modello, fuori dal ciclo
                // form/tabella del RelationManager "Righe preventivo": senza
                // questo evento il tab resta con lo stato di quando e' stato
                // aperto finche' non si interagisce di nuovo con la tabella
                // (bug reale segnalato: "se ricarico la pagina" le righe compaiono).
                $livewire->dispatch('quoteProductsUpdated');
            });
    }

    /**
     * Stessa configurazione di step di make(), ma per modificare una
     * macchina GIA' presente nel preventivo invece di aggiungerne una nuova:
     * bug reale segnalato ("se ho inserito una macchina e poi voglio
     * modificarne la configurazione devo poterlo fare") - prima l'unico modo
     * era cancellare/modificare le righe a mano nel RelationManager, perdendo
     * tutta l'assistenza del wizard (step per slot, vincoli, riepilogo prezzi).
     * Azione di riga nel RelationManager "Righe preventivo", quindi opera su
     * un QuoteProduct (la riga macchina), non sul Quote.
     */
    public static function makeEdit(): TableAction
    {
        return TableAction::make('editMachineConfiguration')
            ->label('Modifica configurazione')
            ->icon('heroicon-o-pencil-square')
            ->modalWidth('3xl')
            ->modalHeading('Modifica configurazione macchina')
            ->skippableSteps()
            ->steps(static::buildSteps())
            ->visible(fn (QuoteProduct $record) => $record->isBase() && $record->product?->isMachine())
            ->fillForm(fn (QuoteProduct $record) => static::fillFormForEdit($record))
            ->action(function (array $data, QuoteProduct $record) {
                static::updateQuoteProducts($record, $data);
            });
    }

    /**
     * Lo stesso wizard, ma per riempire la configurazione di un CONTRATTO
     * di assistenza invece delle righe di un preventivo.
     *
     * Laura: "la macchina non sta funzionando a composizioni come i
     * preventivi" (04/12/2026). Sul contratto le voci si scrivevano una per
     * una, mentre qui accanto c'e' gia' un configuratore che conosce gli
     * slot, i vincoli e i prezzi: ribatterlo avrebbe voluto dire due
     * cataloghi che prima o poi dicono cose diverse.
     *
     * Non scrive righe di preventivo: traduce la selezione nelle voci di
     * listino del contratto (nome, perche' rientra, prezzo). Resta una
     * COPIA, come le righe del preventivo: il canone e' legato al listino
     * in vigore alla stipula (artt. 8 e 9), non a quello di domani.
     *
     * Lo sconto di configurazione non si guarda: il canone si calcola sul
     * listino ufficiale Franke, non sul prezzo scontato.
     */
    public static function perContratto(): Forms\Components\Actions\Action
    {
        return Forms\Components\Actions\Action::make('configuraMacchinaContratto')
            ->label('Configura macchina')
            ->icon('heroicon-o-cog-6-tooth')
            ->modalWidth('3xl')
            ->modalHeading('Configura la macchina del contratto')
            ->modalSubmitActionLabel('Usa questa configurazione')
            ->skippableSteps()
            ->steps(static::buildSteps())
            ->action(function (array $data, Forms\Set $set) {
                $macchina = Product::find($data['machine_product_id'] ?? null);

                if (! $macchina) {
                    Notification::make()->title('Nessuna macchina selezionata')->danger()->send();

                    return;
                }

                $selezionate = static::resolveAndValidateSelection($macchina, $data);

                if ($selezionate === null) {
                    return;
                }

                // product_id c'e' su OGNI voce, anche qui: e' il campo "Dal
                // catalogo" della riga del repeater, e una voce senza quella
                // chiave arrivava a Livewire incompleta ("property
                // data.configurazione.0.product_id cannot be found"), lasciando
                // la riga morta nel browser. Scriverlo serve comunque a se
                // stesso: dice da quale articolo a catalogo viene la voce,
                // mentre nome e prezzo restano la COPIA del listino di oggi.
                // Elementi e sotto-elementi, come le righe del preventivo:
                // la macchina, e dentro di lei le sue opzioni (Laura,
                // 04/12/2026).
                $opzioni = [];

                foreach (Product::whereIn('id', $selezionate)->orderBy('name')->get() as $opzione) {
                    // La manodopera resta fuori: nessuno dei due contratti
                    // la nomina fra le voci del calcolo, e l'installazione
                    // di PRV-2026-0133 gonfiava il canone di 150 euro
                    // l'anno prima che la si escludesse (01/12/2026).
                    if (! $opzione->faCanone()) {
                        continue;
                    }

                    $opzioni[] = [
                        'product_id' => $opzione->id,
                        'voce' => $opzione->name,
                        'perche' => ContrattoAssistenza::eSistemaLatte($opzione) ? 'sistema latte' : 'optional',
                        'prezzo' => round((float) ($opzione->getCurrentPrice()->price ?? 0), 2),
                    ];
                }

                $voci = [[
                    'product_id' => $macchina->id,
                    'voce' => $macchina->name,
                    'perche' => 'macchina',
                    'prezzo' => round((float) ($macchina->getCurrentPrice()->price ?? 0), 2),
                    'opzioni' => $opzioni,
                ]];

                // Per il conto e per gli avvisi la gerarchia non serve.
                $tutte = collect($voci)->flatMap(fn (array $m) => [
                    ['voce' => $m['voce'], 'prezzo' => $m['prezzo']],
                    ...$m['opzioni'],
                ]);

                $set('configurazione', $voci);
                $set('descrizione', $macchina->name);

                $senzaPrezzo = $tutte->where('prezzo', '<=', 0)->pluck('voce');

                if ($senzaPrezzo->isNotEmpty()) {
                    // Una voce a zero non si nota nel totale, ma abbassa il
                    // canone per sempre: meglio dirlo subito.
                    Notification::make()
                        ->title('Configurazione presa, ma attenzione')
                        ->body('Queste voci non hanno un prezzo a listino e contano zero nel canone: '
                            .$senzaPrezzo->implode(', '))
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Configurazione presa: '.$tutte->count().' voci, € '
                        .number_format($tutte->sum('prezzo'), 2, ',', '.').' di listino')
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<int, Step>
     */
    protected static function buildSteps(): array
    {
        $steps = [
            Step::make('Macchina')
                ->schema([
                    Forms\Components\Select::make('product_family_id')
                        ->label('Famiglia')
                        ->options(fn () => ProductFamily::query()->orderBy('name')->pluck('name', 'id'))
                        ->live()
                        ->afterStateUpdated(function (Forms\Set $set) {
                            $set('machine_product_id', null);
                            ConteggioConfigurator::dimentica($set);
                        })
                        ->required(),
                    Forms\Components\Select::make('machine_product_id')
                        ->label('Variante apparecchio base')
                        ->options(fn (Forms\Get $get) => Product::query()
                            ->where('product_family_id', $get('product_family_id'))
                            ->where('type', Product::TYPE_MACHINE)
                            ->get()
                            ->mapWithKeys(fn (Product $p) => [$p->id => static::formatOptionLabel($p)]))
                        ->live()
                        // Cambiando macchina si dimentica il conteggio: il
                        // passo si nasconde da solo sulle marche che non sono
                        // Franke, ma riepilogo e creazione righe leggono lo
                        // stato, non il passo, e senza questo l'alloggiamento
                        // scelto su una Franke finiva in preventivo su una
                        // Bianchi.
                        ->afterStateUpdated(function (Forms\Get $get, Forms\Set $set) {
                            if (! ConteggioConfigurator::siPuoMontare($get)) {
                                ConteggioConfigurator::dimentica($set);
                            }

                            if (! ContrattoAssistenza::perMacchina(static::currentMachine($get))) {
                                $set('contratto_assistenza', '');
                            }
                        })
                        // Scegliendo la famiglia "Sistemi di conteggio" non
                        // c'e' un apparecchio base da scegliere qui: la
                        // variante si sceglie nello step dedicato, guidata.
                        // Senza questa eccezione un sistema di conteggio da
                        // solo (cliente che ha gia' la macchina) non era
                        // raggiungibile: il wizard chiedeva comunque una
                        // macchina per andare avanti.
                        ->hidden(fn (Forms\Get $get) => ConteggioConfigurator::eLaFamigliaConteggio($get))
                        ->required(fn (Forms\Get $get) => ! ConteggioConfigurator::eLaFamigliaConteggio($get))
                        ->disabled(fn (Forms\Get $get) => blank($get('product_family_id'))),
                    Forms\Components\Placeholder::make('conteggio_hint')
                        ->hiddenLabel()
                        ->visible(fn (Forms\Get $get) => ConteggioConfigurator::eLaFamigliaConteggio($get))
                        ->content('La variante si sceglie nel passo "Sistema di conteggio": alloggiamento, lettore e gestione contanti.'),
                ]),
            Step::make('Incluse automaticamente')
                ->visible(fn (Forms\Get $get) => static::autoIncludedSlots($get)->isNotEmpty())
                ->schema([
                    Forms\Components\Placeholder::make('required_info')
                        ->label('Obbligatorie per questa variante')
                        ->content(fn (Forms\Get $get) => static::autoIncludedSlots($get)
                            ->map(fn (ProductOptionSlot $slot) => static::formatOptionLabel($slot->items->first()->component))
                            ->implode(', ')),
                ]),
        ];

        foreach (self::KNOWN_SLOTS as $slotName => $stepLabel) {
            // Lo slot "payment" resta elencato in KNOWN_SLOTS — serve a
            // tenerlo fuori anche da "Altre opzioni" — ma non ha piu' un suo
            // passo: i suoi 53 componenti sono gli stessi prodotti della
            // famiglia "Sistemi di conteggio" (53 su 59, zero esclusive),
            // elencati piatti e salvati come opzioni della macchina. Il
            // passo "Sistema di conteggio" offre gli stessi articoli
            // guidando alloggiamento -> lettore -> variante, applica il
            // vincolo AC200/A300 e produce UN codice ordinabile da Franke.
            // Due passi per la stessa cosa, e quello giusto e' l'altro
            // (ufficio, 12/10/2026).
            if ($slotName === self::SLOT_CONTEGGIO_DOPPIONE) {
                continue;
            }

            $steps[] = Step::make($stepLabel)
                ->visible(fn (Forms\Get $get) => static::choosableSlots($get, $slotName)->isNotEmpty())
                ->schema(fn (Forms\Get $get) => static::slotStepSchema($get, $slotName));
        }

        // Rete di sicurezza: qualunque slot non elencato sopra (nome
        // sconosciuto/futuro) finisce comunque qui, mai perso silenziosamente.
        $steps[] = Step::make('Altre opzioni')
            ->visible(fn (Forms\Get $get) => static::choosableSlots($get, null)->isNotEmpty())
            ->schema(fn (Forms\Get $get) => static::slotStepSchema($get, null));

        // Il sistema di conteggio si vende insieme alla macchina, e qui si sa
        // gia' QUALE macchina: e' cosi' che "AC200 non possibile per A300"
        // diventa un'opzione disabilitata invece di una nota da ricordare.
        //
        // C'e' anche in "Modifica configurazione" (12/10/2026): prima no,
        // perche' le sue righe sono di primo livello e updateQuoteProducts()
        // cancella solo le opzioni della macchina — il passo compariva senza
        // niente da modificare. Ora ConteggioConfigurator sa rileggere lo
        // stato dalle righe esistenti e sostituirle.
        $steps[] = ConteggioConfigurator::step();

        // Il contratto di assistenza si sceglie per macchina e vive sulla sua
        // riga: a differenza del conteggio c'e' anche in "Modifica
        // configurazione". Solo sulle Franke, come i due contratti.
        $steps[] = Step::make('Contratto di assistenza')
            ->description('Facoltativo: il canone è annuale e non entra nel totale')
            ->visible(fn (Forms\Get $get) => ContrattoAssistenza::perMacchina(static::currentMachine($get)))
            ->schema([
                Forms\Components\Radio::make('contratto_assistenza')
                    ->label('Contratto')
                    ->options(fn (Forms\Get $get) => static::opzioniContratto($get))
                    ->descriptions(fn (Forms\Get $get) => static::descrizioniContratto($get))
                    ->default('')
                    ->live(),
            ]);

        // Bug reale segnalato: il riepilogo era un testo fisso, senza
        // elencare cosa si sta per aggiungere ne' un totale - si confermava
        // "alla cieca". Ora mostra ogni riga (macchina, incluse
        // automaticamente, opzioni scelte) col prezzo e un totale finale.
        $steps[] = Step::make('Riepilogo')
            ->schema([
                Forms\Components\TextInput::make('configuration_discount')
                    ->label('Sconto configurazione (%)')
                    ->helperText('Applicato a macchina e opzioni di questa configurazione, oltre allo sconto per riga.')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->default(0)
                    ->live()
                    ->suffix('%'),
                Forms\Components\Placeholder::make('summary')
                    ->hiddenLabel()
                    ->content(fn (Forms\Get $get) => static::renderSummary($get)),
            ]);

        return $steps;
    }

    /**
     * Il contratto da salvare sulla riga macchina: solo uno dei due tipi, e
     * solo su una Franke — lo stato del form puo' portarsi dietro una scelta
     * fatta prima di cambiare macchina.
     */
    protected static function contrattoScelto(Product $machine, array $data): ?string
    {
        $tipo = $data['contratto_assistenza'] ?? null;

        return isset(ContrattoAssistenza::TIPI[$tipo]) && ContrattoAssistenza::perMacchina($machine) ? $tipo : null;
    }

    /**
     * Le opzioni scelte finora nel wizard, col loro prezzo di listino: la
     * stessa selezione del riepilogo (resolveSelection), quindi il canone
     * proposto e' calcolato su quello che poi viene salvato.
     *
     * @return Collection<int, array{prodotto: Product, prezzo: float}>
     */
    protected static function opzioniScelte(Forms\Get $get, Product $machine): Collection
    {
        $resolved = static::resolveSelection($machine, fn (string $key) => $get($key));

        $ids = $resolved['autoIncludedIds']
            ->merge(collect($resolved['selectedBySlot'])->flatten())
            ->filter()->unique()->values();

        return Product::whereIn('id', $ids)->get()
            ->map(fn (Product $p) => ['prodotto' => $p, 'prezzo' => (float) ($p->getCurrentPrice()?->price ?? 0)])
            ->values();
    }

    /** @return array{base: float, canone: float}|null */
    protected static function contrattoCalcolato(Forms\Get $get, string $tipo): ?array
    {
        $machine = static::currentMachine($get);

        if (! $machine) {
            return null;
        }

        return ContrattoAssistenza::calcola(
            $tipo,
            $machine,
            (float) ($machine->getCurrentPrice()?->price ?? 0),
            static::opzioniScelte($get, $machine),
        );
    }

    /** @return array<string, string> */
    protected static function opzioniContratto(Forms\Get $get): array
    {
        $opzioni = ['' => 'Nessun contratto'];

        foreach (ContrattoAssistenza::TIPI as $tipo => $def) {
            $calcolo = static::contrattoCalcolato($get, $tipo);
            $canone = $calcolo ? '€ '.number_format($calcolo['canone'], 2, ',', '.').' l\'anno' : '';

            $opzioni[$tipo] = trim($def['nome'].' — '.$canone, ' —')
                .(ContrattoAssistenza::attivabileDalSecondoAnno($tipo) ? ' · attivabile dal secondo anno' : '');
        }

        return $opzioni;
    }

    /** @return array<string, string> */
    protected static function descrizioniContratto(Forms\Get $get): array
    {
        $machine = static::currentMachine($get);
        $base = fn (string $tipo) => '€ '.number_format(static::contrattoCalcolato($get, $tipo)['base'] ?? 0, 2, ',', '.');

        $full = "10% del listino Franke di macchina, sistema latte e optional ({$base(ContrattoAssistenza::FULL)}). "
            .'Due manutenzioni l\'anno, due interventi di cortesia, ricambi, manodopera e trasferta compresi. Rinnovabile fino a 5 anni.';

        if (ContrattoAssistenza::serveTrattamentoAcqua(ContrattoAssistenza::FULL, $machine)) {
            $full .= ' Richiede un sistema di trattamento acqua dedicato (Brita o Balugani): se non c\'è, va aggiunto al preventivo.';
        }

        return [
            '' => 'Il cliente può attivarlo anche più avanti.',
            ContrattoAssistenza::FULL => $full,
            ContrattoAssistenza::EASY => "5% del listino Franke di macchina e sistema latte, senza gli altri optional ({$base(ContrattoAssistenza::EASY)}). "
                .'Due manutenzioni l\'anno con kit PM Kit-1. Si attiva dal secondo anno di vita della macchina, finita la garanzia.',
        ];
    }

    protected static function currentMachine(Forms\Get $get): ?Product
    {
        $machineId = $get('machine_product_id');

        return $machineId ? Product::find($machineId) : null;
    }

    /**
     * Righe (macchina + incluse automaticamente + opzioni scelte finora) con
     * prezzo e totale, per lo step "Riepilogo" - stessa selezione che
     * verrebbe creata confermando (resolveSelection), cosi' il riepilogo non
     * puo' mai mostrare qualcosa di diverso da quello che poi viene salvato.
     */
    protected static function renderSummary(Forms\Get $get): HtmlString
    {
        $machine = static::currentMachine($get);

        if (! $machine) {
            $soloConteggio = ConteggioConfigurator::righeRiepilogo($get);

            if ($soloConteggio->isEmpty()) {
                return new HtmlString('<p class="text-sm text-gray-500">Nessuna macchina selezionata.</p>');
            }

            return static::renderSummaryRows($soloConteggio, $get);
        }

        $resolved = static::resolveSelection($machine, fn (string $key) => $get($key));

        $selectedIds = $resolved['autoIncludedIds']
            ->merge(collect($resolved['selectedBySlot'])->flatten())
            ->filter()->unique()->values();

        $options = Product::whereIn('id', $selectedIds)->get()->keyBy('id');

        $rows = collect([['label' => $machine->name, 'price' => (float) ($machine->getCurrentPrice()?->price ?? 0)]])
            ->concat($selectedIds->map(fn ($id) => [
                'label' => $options->get($id)?->name ?? '—',
                'price' => (float) ($options->get($id)?->getCurrentPrice()?->price ?? 0),
            ]));

        $rows = $rows->concat(ConteggioConfigurator::righeRiepilogo($get));

        return static::renderSummaryRows($rows, $get);
    }

    /**
     * @param  Collection<int, array{label: string, price: float}>  $rows
     */
    protected static function renderSummaryRows(Collection $rows, Forms\Get $get): HtmlString
    {
        $subtotal = $rows->sum('price');
        $discount = min(100, max(0, (float) ($get('configuration_discount') ?? 0)));

        $tipo = $get('contratto_assistenza');
        $contratto = isset(ContrattoAssistenza::TIPI[$tipo])
            && ContrattoAssistenza::perMacchina(static::currentMachine($get))
            && ($calcolo = static::contrattoCalcolato($get, $tipo))
                ? [
                    'nome' => ContrattoAssistenza::nome($tipo),
                    'canone' => $calcolo['canone'],
                    'nota' => ContrattoAssistenza::attivabileDalSecondoAnno($tipo)
                        ? 'attivabile dal secondo anno, non compreso nel totale'
                        : 'non compreso nel totale',
                ]
                : null;

        return new HtmlString(view('filament.partials.configure-machine-summary', [
            'rows' => $rows,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $subtotal - ($subtotal * $discount / 100),
            'contratto' => $contratto,
        ])->render());
    }

    protected static function allSlots(Forms\Get $get): Collection
    {
        $machine = static::currentMachine($get);

        if (! $machine) {
            return collect();
        }

        return $machine->slots()->with('items.component')->get();
    }

    /**
     * Slot obbligatori con un solo componente ammesso: nessuna scelta per
     * l'utente, aggiunti automaticamente (equivalente al vecchio
     * "constraint_type = required").
     */
    protected static function autoIncludedSlots(Forms\Get $get): Collection
    {
        return static::allSlots($get)->filter(
            fn (ProductOptionSlot $slot) => $slot->required && $slot->items->count() === 1
        );
    }

    /**
     * Slot che richiedono una scelta dell'utente (non auto-inclusi) per un
     * dato slot_name. $slotName = null -> rete di sicurezza: tutti gli slot
     * con nome NON tra quelli noti (KNOWN_SLOTS).
     */
    protected static function choosableSlots(Forms\Get $get, ?string $slotName): Collection
    {
        $known = array_keys(self::KNOWN_SLOTS);

        return static::allSlots($get)
            ->reject(fn (ProductOptionSlot $slot) => $slot->required && $slot->items->count() === 1)
            // Uno slot rimasto senza item (es. "other" svuotato da
            // products:recategorize-options) non deve comparire come step
            // vuoto.
            ->reject(fn (ProductOptionSlot $slot) => $slot->items->isEmpty())
            ->filter(function (ProductOptionSlot $slot) use ($slotName, $known) {
                return $slotName === null ? ! in_array($slot->slot_name, $known) : $slot->slot_name === $slotName;
            });
    }

    /**
     * @return array<int, Forms\Components\Component>
     */
    protected static function slotStepSchema(Forms\Get $get, ?string $slotName): array
    {
        $slots = static::choosableSlots($get, $slotName);

        if ($slots->isEmpty()) {
            return [];
        }

        // Un gruppo "sicurezza" (null) puo' in realta' raggruppare piu'
        // slot diversi: un field per ciascuno slot realmente presente.
        $schema = [];

        foreach ($slots as $slot) {
            $label = $slotName === null ? $slot->label : '';

            // I sistemi di pagamento sono quarantasette su una A600: un elenco
            // unico non si legge. Si sceglie prima l'alloggiamento e poi il
            // lettore, come li presenta il listino. Gli alloggiamenti offerti
            // escono da cio' che la macchina ammette davvero, quindi sulla
            // A300 l'AC200 non compare proprio (Laura, 07/10/2026).
            if ($slot->slot_name === 'payment') {
                $schema = array_merge($schema, static::passoPagamento($slot, $label));

                continue;
            }

            if ($slot->isSingleChoice()) {
                $options = $slot->items->mapWithKeys(
                    fn ($item) => [$item->component_product_id => static::formatOptionLabel($item->component)]
                );
                $schema[] = Forms\Components\Radio::make("slot_{$slot->id}")->label($label)->options($options)->required($slot->required);

                continue;
            }

            // Bug reale segnalato: un unico CheckboxList con wire:model
            // condiviso su piu' checkbox, dentro un wizard annidato in una
            // modale action, si comporta in modo rotto lato client (un click
            // su UNA opzione le selezionava TUTTE). Un campo booleano
            // indipendente per opzione evita del tutto il problema - e in
            // piu' permette di raggruppare le opzioni per categoria come nei
            // listini (richiesto a parte). required/min/max non sono piu'
            // validati inline dal campo ma nell'action stessa, vedi
            // findSlotQuantityViolation().
            $itemsByCategory = $slot->items->load('component.category')->groupBy(
                fn ($item) => $item->component->category?->name ?? 'Altro'
            );

            foreach ($itemsByCategory as $categoryName => $items) {
                $checkboxes = $items->map(fn ($item) => Forms\Components\Checkbox::make("slot_{$slot->id}__{$item->component_product_id}")
                    ->label(static::formatOptionLabel($item->component)))->all();

                // Con una sola categoria non serve un riquadro extra: il
                // titolo dello slot (o l'etichetta gia' mostrata dallo step)
                // basta.
                if ($itemsByCategory->count() === 1) {
                    if ($label) {
                        $schema[] = Forms\Components\Placeholder::make("slot_{$slot->id}_label")->label($label)->content('');
                    }

                    $schema[] = Forms\Components\Grid::make(2)->schema($checkboxes);

                    continue;
                }

                $schema[] = Forms\Components\Fieldset::make($categoryName)->schema($checkboxes)->columns(2);
            }
        }

        return $schema;
    }

    /**
     * Verifica required/min/max PER SLOT sulle opzioni multi-scelta
     * (checkbox individuali, non piu' un CheckboxList validabile inline).
     * Ritorna un messaggio d'errore se un vincolo e' violato, altrimenti null.
     *
     * @param  array<string, array<int, string>>  $selectedBySlot  slot_id => id componenti selezionati
     */
    protected static function findSlotQuantityViolation(Product $machine, array $selectedBySlot): ?string
    {
        $slots = $machine->slots()->with('items')->get()
            ->reject(fn (ProductOptionSlot $slot) => $slot->required && $slot->items->count() === 1)
            ->reject(fn (ProductOptionSlot $slot) => $slot->isSingleChoice());

        foreach ($slots as $slot) {
            $count = count($selectedBySlot[(string) $slot->id] ?? []);

            if ($slot->required && $count < max(1, $slot->min_qty)) {
                return "«{$slot->label}»: seleziona almeno ".max(1, $slot->min_qty).' opzione/i.';
            }

            if ($slot->max_qty !== null && $count > $slot->max_qty) {
                return "«{$slot->label}»: puoi selezionare al massimo {$slot->max_qty} opzione/i.";
            }
        }

        return null;
    }

    /**
     * "Nome prodotto — 1.234,56 €", cosi' il prezzo e' visibile mentre si
     * sceglie, non solo nel riepilogo finale.
     */
    /**
     * Il passo dei sistemi di pagamento: alloggiamento, poi lettore.
     *
     * @return array<int, Forms\Components\Component>
     */
    protected static function passoPagamento(ProductOptionSlot $slot, string $label): array
    {
        $perAlloggiamento = $slot->items->groupBy(fn ($i) => static::alloggiamento($i->component?->name));

        $alloggiamenti = $perAlloggiamento->keys()->filter()->mapWithKeys(fn (string $k) => [
            $k => static::ETICHETTE_ALLOGGIAMENTO[$k].' — '.$perAlloggiamento[$k]->count().' lettori',
        ]);

        $campoLettore = "slot_{$slot->id}";

        return [
            Forms\Components\Radio::make('payment_housing')
                ->label($label ?: 'Alloggiamento')
                ->options($alloggiamenti->all())
                ->live()
                // Cambiando alloggiamento il lettore scelto prima non c'entra
                // piu' nulla: se restasse selezionato verrebbe salvato pur
                // essendo sparito dalla vista.
                ->afterStateUpdated(fn (Forms\Set $set) => $set($campoLettore, null)),

            Forms\Components\Radio::make($campoLettore)
                ->label('Lettore')
                ->options(fn (Forms\Get $get) => $slot->items
                    ->filter(fn ($i) => static::alloggiamento($i->component?->name) === $get('payment_housing'))
                    ->mapWithKeys(fn ($i) => [
                        $i->component_product_id => static::etichettaLettore($i->component),
                    ])->all())
                ->visible(fn (Forms\Get $get) => filled($get('payment_housing')))
                ->required(false),
        ];
    }

    /** @var array<string, string> */
    protected const ETICHETTE_ALLOGGIAMENTO = [
        'AC200' => 'AC200 — standard, accetta gettoniera e cambiamonete',
        'AC125' => 'AC125 — compatto, solo lettori',
        'SU03' => 'SU03 CL — dentro l\'unità di raffreddamento',
    ];

    /** Da quale alloggiamento viene un componente, leggendolo dal nome. */
    protected static function alloggiamento(?string $nome): ?string
    {
        foreach (['AC200', 'AC125', 'SU03'] as $tipo) {
            if ($nome && str_contains($nome, $tipo)) {
                return $tipo;
            }
        }

        return null;
    }

    /**
     * Scelto l'alloggiamento, ripeterlo su ogni riga e' rumore: resta il
     * lettore, che e' la cosa che si sceglie.
     */
    protected static function etichettaLettore(Product $product): string
    {
        $etichetta = static::formatOptionLabel($product);

        return preg_replace('/^Alloggiamento conteggio (AC200|AC125|SU03 CL) (per lettore )?/u', '', $etichetta) ?: $etichetta;
    }

    protected static function formatOptionLabel(Product $product): string
    {
        $price = $product->getCurrentPrice()?->price;

        if ($price === null) {
            return $product->name;
        }

        return $product->name.' — '.number_format((float) $price, 2, ',', '.').' €';
    }

    /**
     * Ricostruisce cosa e' effettivamente selezionato in un dato momento
     * (auto-incluso + scelte utente), leggendo campo per campo dai singoli
     * slot invece di iterare l'intero array dati. Usato sia dal riepilogo
     * live (mentre si compila il wizard) sia dalla validazione/creazione
     * righe finale, cosi' i due punti non possono disallinearsi.
     *
     * @param  callable(string): mixed  $getter  legge lo stato di un campo per nome (Forms\Get o array $data)
     * @return array{autoIncludedIds: Collection, selectedBySlot: array<string, array<int, string>>}
     */
    protected static function resolveSelection(Product $machine, callable $getter): array
    {
        $slots = $machine->slots()->with('items.component')->get();

        $autoIncludedIds = $slots
            ->filter(fn (ProductOptionSlot $slot) => $slot->required && $slot->items->count() === 1)
            ->flatMap(fn (ProductOptionSlot $slot) => $slot->items->pluck('component_product_id'));

        $selectedBySlot = [];

        foreach ($slots as $slot) {
            if ($slot->required && $slot->items->count() === 1) {
                continue;
            }

            if ($slot->isSingleChoice()) {
                if ($value = $getter("slot_{$slot->id}")) {
                    $selectedBySlot[(string) $slot->id] = [$value];
                }

                continue;
            }

            foreach ($slot->items as $item) {
                if ($getter("slot_{$slot->id}__{$item->component_product_id}")) {
                    $selectedBySlot[(string) $slot->id][] = $item->component_product_id;
                }
            }
        }

        return ['autoIncludedIds' => $autoIncludedIds, 'selectedBySlot' => $selectedBySlot];
    }

    protected static function createQuoteProducts(Quote $quote, array $data): void
    {
        $machine = Product::find($data['machine_product_id'] ?? null);
        $configurationDiscount = min(100, max(0, (float) ($data['configuration_discount'] ?? 0)));

        // Solo sistema di conteggio, senza macchina: e' il caso del cliente
        // che la macchina ce l'ha gia' e aggiunge il pagamento.
        if (! $machine) {
            if (blank($data['conteggio_product_id'] ?? null)) {
                Notification::make()->title('Nessuna macchina selezionata')->danger()->send();

                return;
            }

            ConteggioConfigurator::creaRighe($quote, $data, $configurationDiscount);
            $quote->updateTotal();

            Notification::make()->title('Sistema di conteggio aggiunto al preventivo')->success()->send();

            return;
        }

        $selectedIds = static::resolveAndValidateSelection($machine, $data);

        if ($selectedIds === null) {
            return;
        }

        $baseLine = $quote->quoteProducts()->create([
            'product_id' => $machine->id,
            'quantity' => 1,
            'price' => $machine->getCurrentPrice()?->price ?? 0,
            'discount' => $configurationDiscount,
            'tax' => 22,
            'contratto_assistenza' => static::contrattoScelto($machine, $data),
        ]);

        Product::whereIn('id', $selectedIds)->get()->each(function (Product $product) use ($quote, $baseLine, $configurationDiscount) {
            $quote->quoteProducts()->create([
                'product_id' => $product->id,
                'parent_quote_product_id' => $baseLine->id,
                'quantity' => 1,
                'price' => $product->getCurrentPrice()?->price ?? 0,
                'discount' => $configurationDiscount,
                'tax' => 22,
            ]);
        });

        ConteggioConfigurator::creaRighe($quote, $data, $configurationDiscount, (string) $baseLine->getKey());

        $quote->updateTotal();

        Notification::make()->title('Macchina configurata e aggiunta al preventivo')->success()->send();
    }

    /**
     * Aggiorna la configurazione di una macchina gia' presente nel
     * preventivo: sostituisce interamente le opzioni figlie della riga con
     * la nuova selezione (piu' semplice e coerente di un merge/diff, dato
     * che il riepilogo del wizard mostra sempre la selezione risolta da
     * zero). Usata da makeEdit(), speculare a createQuoteProducts() ma opera
     * su un QuoteProduct (riga macchina) gia' esistente invece di crearne
     * una nuova sul Quote.
     */
    protected static function updateQuoteProducts(QuoteProduct $record, array $data): void
    {
        $machine = Product::find($data['machine_product_id'] ?? null);

        if (! $machine) {
            Notification::make()->title('Nessuna macchina selezionata')->danger()->send();

            return;
        }

        $selectedIds = static::resolveAndValidateSelection($machine, $data);

        if ($selectedIds === null) {
            return;
        }

        $quote = $record->quote;
        $configurationDiscount = min(100, max(0, (float) ($data['configuration_discount'] ?? 0)));

        $record->update([
            'product_id' => $machine->id,
            'price' => $machine->getCurrentPrice()?->price ?? 0,
            'discount' => $configurationDiscount,
            'contratto_assistenza' => static::contrattoScelto($machine, $data),
        ]);

        // Le opzioni si rifanno da zero, tranne il sistema di conteggio: se lo
        // gestisce ConteggioConfigurator::aggiornaRighe() poco sotto, che sa
        // cancellare anche le SUE opzioni (interruttore a chiave, gettoni).
        // Cancellandolo qui, quelle righe restavano orfane (30/10/2026).
        ConteggioConfigurator::cancellaOpzioniTranneIlConteggio($record);

        Product::whereIn('id', $selectedIds)->get()->each(function (Product $product) use ($quote, $record, $configurationDiscount) {
            $quote->quoteProducts()->create([
                'product_id' => $product->id,
                'parent_quote_product_id' => $record->id,
                'quantity' => 1,
                'price' => $product->getCurrentPrice()?->price ?? 0,
                'discount' => $configurationDiscount,
                'tax' => 22,
            ]);
        });

        ConteggioConfigurator::aggiornaRighe($quote, $data, $configurationDiscount, $record->id);

        $quote->updateTotal();

        Notification::make()->title('Configurazione aggiornata')->success()->send();
    }

    /**
     * Risolve la selezione del wizard e verifica i vincoli (min/max per
     * slot, requires/excludes). Ritorna gli id selezionati, o null se un
     * vincolo e' violato (la Notification d'errore e' gia' stata inviata) -
     * condivisa da createQuoteProducts() e updateQuoteProducts() cosi' le
     * due azioni non possono validare in modo diverso.
     */
    protected static function resolveAndValidateSelection(Product $machine, array $data): ?Collection
    {
        $resolved = static::resolveSelection($machine, fn (string $key) => $data[$key] ?? null);

        if ($violation = static::findSlotQuantityViolation($machine, $resolved['selectedBySlot'])) {
            Notification::make()->title($violation)->danger()->send();

            return null;
        }

        $selectedIds = $resolved['autoIncludedIds']
            ->merge(collect($resolved['selectedBySlot'])->flatten())
            ->filter()->unique()->values();

        if ($violation = static::findConstraintViolation($selectedIds)) {
            Notification::make()->title($violation)->danger()->send();

            return null;
        }

        return $selectedIds;
    }

    /**
     * Ricostruisce lo stato iniziale del wizard dalla configurazione gia'
     * salvata (riga macchina + sue opzioni figlie), cosi' "Modifica
     * configurazione" riapre il wizard con le scelte attuali gia' spuntate
     * invece di far ripartire l'utente da zero.
     */
    protected static function fillFormForEdit(QuoteProduct $record): array
    {
        $machine = $record->product;

        $data = [
            'product_family_id' => $machine->product_family_id,
            'machine_product_id' => $machine->id,
            'configuration_discount' => $record->discount,
            'contratto_assistenza' => $record->contratto_assistenza ?? '',
            // Il sistema di conteggio sta su righe sue: se ce n'e' uno solo
            // nel preventivo, il passo si riapre con dentro quello che c'e'.
            ...ConteggioConfigurator::statoDa($record->quote),
        ];

        $selectedIds = $record->options()->pluck('product_id');

        foreach ($machine->slots()->with('items')->get() as $slot) {
            if ($slot->required && $slot->items->count() === 1) {
                continue;
            }

            if ($slot->isSingleChoice()) {
                $selected = $slot->items->pluck('component_product_id')->intersect($selectedIds)->first();

                if ($selected) {
                    $data["slot_{$slot->id}"] = $selected;
                }

                continue;
            }

            foreach ($slot->items as $item) {
                $data["slot_{$slot->id}__{$item->component_product_id}"] = $selectedIds->contains($item->component_product_id);
            }
        }

        return $data;
    }

    /**
     * Verifica i vincoli requires/excludes (files/DATABASE-SCHEMA.md).
     * Ritorna un messaggio d'errore se un vincolo è violato, altrimenti null.
     */
    protected static function findConstraintViolation(Collection $selectedIds): ?string
    {
        $products = Product::whereIn('id', $selectedIds)->get()->keyBy('id');

        foreach ($products as $product) {
            foreach ($product->requiredProducts as $requirement) {
                if (! $selectedIds->contains($requirement->id)) {
                    return "«{$product->name}» richiede anche «{$requirement->name}», non selezionato.";
                }
            }

            foreach ($product->excludedProducts as $exclusion) {
                if ($selectedIds->contains($exclusion->id)) {
                    return "«{$product->name}» non è compatibile con «{$exclusion->name}».";
                }
            }
        }

        return null;
    }
}
