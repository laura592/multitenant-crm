<?php

namespace App\Filament\Resources;

use App\Filament\Forms\Components\AllegatiEmail;
use App\Mail\NoleggioMail;
use App\Models\Customer;
use App\Models\InformationRequest;
use App\Models\Material;
use App\Models\Noleggio;
use App\Models\NoleggioFornitura;
use App\Models\ProdottoCaffe;
use App\Models\Quote;
use App\Support\DisplayName;
use App\Support\OutsideLivewireRender;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;

class NoleggioResource extends Resource
{
    protected static ?string $model = Noleggio::class;

    protected static ?string $tenantRelationshipName = 'noleggi';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    // Senza, Filament pluralizza all'inglese e l'indirizzo diventa
    // /noleggios.
    protected static ?string $slug = 'noleggi';

    protected static ?string $navigationGroup = 'Vendite';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'Noleggio';

    protected static ?string $pluralModelLabel = 'Noleggi operativi';

    public static function form(Form $form): Form
    {
        // Due colonne: a sinistra si lavora, a destra il canone che si muove
        // mentre si scrive. Prima l'anteprima stava in fondo e per vedere
        // l'effetto di un ricarico bisognava scorrere tutta la pagina
        // (Laura, 07/10/2026).
        return $form->columns(3)->schema([
            Forms\Components\Group::make()->columnSpan(['default' => 3, 'lg' => 2])->schema([
                // Tre schede invece di una colonna da quasi quattromila
                // pixel. Il form ha 63 campi, e il grosso di quelli che si
                // scorrevano per arrivare in fondo sono i conti interni --
                // listino, sconto fornitore, costo d'acquisto, maggiorazione,
                // ammortamento -- che col cliente non c'entrano. Per fare una
                // proposta adesso basta la prima scheda (Laura, 27/11/2026:
                // "crea disagio nel creare la proposta").
                //
                // Il riquadro del canone resta fuori dalle schede, nella
                // colonna di destra: si muove mentre si scrive, e deve
                // vedersi da qualunque scheda.
                Forms\Components\Tabs::make('noleggio')
                    ->columnSpanFull()
                    ->persistTabInQueryString()
                    ->tabs([
                        Forms\Components\Tabs\Tab::make('La proposta')
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Forms\Components\Section::make('Chi e cosa')
                                    ->columns(2)
                                    ->schema([
                                        // L'etichetta passa da DisplayName come nelle altre schede:
                                        // due clienti privati su 2.315 non hanno ragione sociale, e
                                        // con company_name nuda Filament riceve un'etichetta nulla
                                        // e la pagina va in errore 500.
                                        Forms\Components\Select::make('customer_id')
                                            ->label('Cliente')
                                            ->relationship('customer', 'company_name', modifyQueryUsing: fn ($query) => $query->orderBy('company_name'))
                                            ->getOptionLabelFromRecordUsing(fn ($record) => DisplayName::customerOption($record))
                                            ->searchable(['search_name', 'company_name', 'first_name', 'last_name'])
                                            ->preload()->required()
                                            // live: preventivo e richiesta qui sotto si filtrano
                                            // su di lui, e devono cambiare quando cambia.
                                            ->live(),
                                        Forms\Components\TextInput::make('descrizione')
                                            ->label('Oggetto del noleggio')
                                            ->helperText('Come comparira\' sul contratto, es. "Franke A600 FM Plus con unita\' di raffreddamento".')
                                            ->required()->maxLength(255),
                                        // "Macchina (se gia' individuata)" non c'e' piu':
                                        // su sette noleggi non e' stata compilata mai, e la
                                        // matricola si lega al contratto dopo, quando la
                                        // macchina parte davvero.
                                        // Filtrato sul cliente. Senza, la tendina mostrava
                                        // tutti i preventivi del sistema -- settantacinque --
                                        // e non si capiva quale fosse il suo (Laura,
                                        // 27/11/2026: "non so, sono offerte diverse").
                                        Forms\Components\Select::make('quote_id')
                                            ->label('Preventivo di riferimento')
                                            ->options(fn (Get $get) => $get('customer_id')
                                                ? Quote::withoutGlobalScopes()
                                                    ->where('customer_id', $get('customer_id'))
                                                    ->whereNull('deleted_at')
                                                    ->orderByDesc('date')
                                                    ->get()
                                                    ->mapWithKeys(fn (Quote $q) => [
                                                        $q->id => $q->number.' — '.$q->date?->format('d/m/Y')
                                                            .' — € '.number_format((float) $q->total, 2, ',', '.'),
                                                    ])->all()
                                                : [])
                                            ->live()
                                            ->searchable()
                                            ->placeholder('Nessuno: il noleggio nasce dalla richiesta'),
                                        // Non tutti i noleggi nascono da un preventivo: quello
                                        // dell'Hotel Stalon e' stato fatto direttamente dalla
                                        // richiesta informazioni, e senza questo campo il
                                        // contratto non si vedeva da li' (20/10/2026).
                                        // Si vede solo quando il preventivo NON c'e'. Con un
                                        // preventivo la richiesta si eredita da li' da sola
                                        // (vedi Noleggio::saving), quindi chiederla era
                                        // chiedere due volte la stessa cosa.
                                        //
                                        // Anche questa filtrata sul cliente, e se di richieste
                                        // aperte ne ha una sola la si sceglie gia'.
                                        Forms\Components\Select::make('information_request_id')
                                            ->label('Nasce dalla richiesta')
                                            ->options(fn (Get $get) => $get('customer_id')
                                                ? InformationRequest::withoutGlobalScopes()
                                                    ->where('customer_id', $get('customer_id'))
                                                    ->orderByDesc('created_at')
                                                    ->get()
                                                    ->mapWithKeys(fn (InformationRequest $r) => [
                                                        $r->id => trim($r->number.' — '.($r->status ?? '')),
                                                    ])->all()
                                                : [])
                                            ->default(fn (Get $get) => $get('customer_id')
                                                ? InformationRequest::withoutGlobalScopes()
                                                    ->where('customer_id', $get('customer_id'))
                                                    ->whereIn('status', InformationRequest::DA_GESTIRE)
                                                    ->pluck('id')
                                                    ->whenCount(1, fn ($c) => $c->first())
                                                : null)
                                            ->hidden(fn (Get $get): bool => filled($get('quote_id')))
                                            ->searchable(),
                                    ]),

                                // Tre gruppi, non tredici caselle in fila (03/11/2026). Erano
                                // tutte sullo stesso piano in una griglia a tre colonne, ognuna
                                // con la sua frase sotto: tredici numeri senza gerarchia, in cui
                                // non si vedeva che il canone nasce da tre cose diverse -- quanto
                                // costa la macchina, in quanto tempo rientra, quanto consuma al
                                // mese. Le unita' sono uscite dalle etichette (prefisso e
                                // suffisso del campo), cosi' le etichette stanno su una riga sola
                                // e le righe non si sfasano.
                                // Stava in fondo, quinto campo della sezione "Contratto", dopo le
                                // date. Ma e' la scelta da cui dipende tutto il resto della
                                // pagina: con un prezzo qui il canone non si fattura piu', e
                                // cambiano le etichette, il pannello a destra e due articoli del
                                // contratto. Una cosa cosi' si decide prima, non per ultima
                                // (Laura, 10/11/2026).
                                Forms\Components\Section::make('Come si paga')
                                    ->columns(2)
                                    ->schema([
                                        // La scelta era implicita: si riempiva il prezzo a
                                        // erogazione e il contratto cambiava natura, si
                                        // lasciava vuoto e restava a canone. La descrizione
                                        // diceva "due modi, e si sceglie qui" e di modi se ne
                                        // vedeva uno (Laura, 27/11/2026). Adesso si sceglie
                                        // davvero.
                                        //
                                        // Non si salva: il modo E' prezzo_battuta -- pieno
                                        // vuol dire a erogazione, vuoto vuol dire canone --
                                        // e da quel campo dipendono gia' il pannello del
                                        // canone, due titoli di sezione e due articoli del
                                        // contratto. Un secondo campo in tabella sarebbe la
                                        // stessa cosa scritta due volte, pronta a
                                        // contraddirsi.
                                        Forms\Components\Radio::make('modo_pagamento')
                                            ->label('')
                                            ->options([
                                                'canone' => 'Canone fisso ogni mese',
                                                'battuta' => 'Un tanto a erogazione, letto dal contatore',
                                            ])
                                            ->descriptions([
                                                'canone' => 'Il cliente paga sempre la stessa cifra, qualunque sia il consumo.',
                                                'battuta' => 'Si fattura quello che la macchina ha erogato. Il canone resta solo un conto interno: serve a sapere sotto quale cifra non si scende.',
                                            ])
                                            ->default(fn (?Noleggio $record): string => $record?->prezzo_battuta ? 'battuta' : 'canone')
                                            ->afterStateHydrated(fn (Forms\Components\Radio $campo, ?Noleggio $record) => $campo->state($record?->prezzo_battuta ? 'battuta' : 'canone'))
                                            ->dehydrated(false)
                                            ->live()
                                            ->afterStateUpdated(function (Forms\Set $set, $state): void {
                                                // Tornando al canone fisso il prezzo si
                                                // azzera: lasciarlo scritto terrebbe il
                                                // contratto a erogazione senza dirlo.
                                                if ($state === 'canone') {
                                                    $set('prezzo_battuta', null);
                                                    $set('minimo_mensile', null);
                                                }
                                            })
                                            ->columnSpanFull(),
                                        Forms\Components\TextInput::make('prezzo_battuta')
                                            ->label('Prezzo a erogazione')
                                            ->prefix('€')
                                            ->helperText('Quanto costa al cliente ogni singola erogazione.')
                                            ->numeric()->step('0.0001')->live(onBlur: true)
                                            ->required(fn (Get $get): bool => $get('modo_pagamento') === 'battuta')
                                            ->visible(fn (Get $get): bool => $get('modo_pagamento') === 'battuta'),
                                        Forms\Components\TextInput::make('minimo_mensile')
                                            ->label('Minimo per periodo')
                                            ->prefix('€')
                                            ->helperText('Senza minimo, una stagione andata male non copre nemmeno la macchina.')
                                            ->numeric()
                                            ->visible(fn (Get $get): bool => $get('modo_pagamento') === 'battuta'),
                                    ]),

                                Forms\Components\Section::make('Contratto')
                                    ->columns(3)
                                    ->schema([
                                        Forms\Components\DatePicker::make('data_inizio')->label('Decorrenza'),
                                        // Le tre date della stagione. Con una fine il contratto
                                        // scrive "dal X al Y" invece di "N mesi dal X": su un
                                        // hotel che chiude il 14 marzo i mesi tondi scadono
                                        // sempre nel posto sbagliato (Stalon, 12/10/2026).
                                        Forms\Components\DatePicker::make('data_fine')
                                            ->label('Scadenza')
                                            ->helperText('Vuota = la durata la fanno i mesi.')
                                            ->afterOrEqual('data_inizio'),
                                        Forms\Components\DatePicker::make('consegna_dal')
                                            ->label('Montaggio dal')
                                            ->helperText('La finestra concordata per installare, prima dell\'apertura.'),
                                        Forms\Components\DatePicker::make('consegna_al')
                                            ->label('Montaggio entro il')
                                            ->afterOrEqual('consegna_dal'),
                                        // Finiscono nel contratto parola per parola: un noleggio
                                        // senza condizioni di pagamento non si firma, e su
                                        // sessanta canoni la differenza fra "30 giorni data
                                        // fattura" e "60 giorni fine mese" sono due mesi sempre
                                        // scoperti (Laura, 06/10/2026).
                                        Forms\Components\Select::make('periodicita_fatturazione')
                                            ->label('Fatturazione')->options(Noleggio::periodicitaLabels())
                                            ->default('mensile')->required(),
                                        Forms\Components\Select::make('modalita_pagamento')
                                            ->label('Modalità di pagamento')->options(Noleggio::modalitaPagamentoLabels())
                                            ->default('bonifico')->required(),
                                        Forms\Components\Select::make('termini_pagamento')
                                            ->label('Termini di pagamento')->options(Noleggio::terminiPagamentoLabels())
                                            ->default('30_df')->required(),
                                        Forms\Components\Select::make('stato')
                                            ->label('Stato')->options(Noleggio::statiLabels())
                                            ->default(Noleggio::STATO_BOZZA)->required(),
                                    ]),
                            ]),
                        Forms\Components\Tabs\Tab::make('Come nasce il canone')
                            ->icon('heroicon-o-calculator')
                            ->schema([
                                Forms\Components\Section::make(fn (Get $get) => filled($get('prezzo_battuta'))
                                    ? 'Quanto costa servirlo'
                                    : 'Da cosa nasce il canone')
                                    ->description(fn (Get $get) => filled($get('prezzo_battuta'))
                                        ? 'Non si fattura: e\' il costo pieno, e serve a sapere sotto quale cifra non si scende. Si calcola da questi numeri, e resta ricostruibile anche fra due anni.'
                                        : 'Il canone non si scrive: si calcola da questi numeri, e resta ricostruibile anche fra due anni.')
                                    ->schema([
                                        Forms\Components\Fieldset::make('La macchina')
                                            ->columns(3)
                                            ->schema([
                                                Forms\Components\TextInput::make('listino')
                                                    ->label('Listino')
                                                    ->prefix('€')
                                                    ->helperText('Base del Full-Service.')
                                                    ->numeric()->required()->live(onBlur: true),
                                                // Il Full-Service stava in mezzo ai quattro
                                                // importi complessivi, che non si usano piu' da
                                                // quando ci sono le righe. Lui pero' serve
                                                // sempre -- in questi noleggi e' sempre
                                                // compreso (Laura, 27/11/2026) -- quindi sta
                                                // qui, accanto al listino su cui si calcola.
                                                Forms\Components\TextInput::make('full_service_percentuale')
                                                    ->label('Full-Service')
                                                    ->suffix('% annuo del listino')
                                                    ->numeric()->default(10)->live(onBlur: true),
                                                Forms\Components\TextInput::make('sconto_acquisto')
                                                    ->label('Sconto fornitore')
                                                    ->suffix('%')
                                                    ->helperText('Compilandolo, il costo si calcola da sé.')
                                                    ->numeric()->live(onBlur: true)
                                                    ->afterStateUpdated(function (Forms\Set $set, Get $get, $state) {
                                                        if ($state === null || $state === '' || ! (float) $get('listino')) {
                                                            return;
                                                        }
                                                        $set('costo', round((float) $get('listino') * (1 - (float) $state / 100), 2));
                                                    }),
                                                Forms\Components\TextInput::make('costo')
                                                    ->label("Costo d'acquisto")
                                                    ->prefix('€')
                                                    ->helperText('Quanto costa a voi: il canone recupera questo, non il listino.')
                                                    ->numeric()->required()->live(onBlur: true),
                                                Forms\Components\TextInput::make('margine')
                                                    ->label('Maggiorazione')
                                                    ->suffix('%')
                                                    ->helperText('Margine e costo del denaro immobilizzato.')
                                                    ->numeric()->default(15)->live(onBlur: true),
                                                Forms\Components\TextInput::make('valore_residuo')
                                                    ->label('Valore residuo')
                                                    ->prefix('€')
                                                    ->helperText('Se a fine contratto torna a voi e vale ancora qualcosa, il canone scende.')
                                                    ->numeric()->default(0)->live(onBlur: true)
                                                    ->columnSpan(2),
                                            ]),

                                        Forms\Components\Fieldset::make('In quanto tempo rientra')
                                            ->columns(3)
                                            ->schema([
                                                Forms\Components\TextInput::make('mesi')
                                                    ->label('Durata del contratto')
                                                    ->suffix('mesi')
                                                    ->numeric()->minValue(1)->default(60)->required()->live(onBlur: true),
                                                // Il contratto puo' durare cinque anni e la macchina
                                                // rientrare in tre: da li' in poi quella quota resta nel
                                                // canone ed e' margine. E si puo' ammortizzare il listino
                                                // invece del costo (Laura, 07/10/2026).
                                                Forms\Components\Select::make('ammortamento_base')
                                                    ->label('Ammortamento su')
                                                    ->options(['costo' => "Costo d'acquisto", 'listino' => 'Prezzo di listino'])
                                                    // Di norma il listino: e' il valore che si concede in
                                                    // uso. Lo sconto strappato al fornitore e' margine di
                                                    // Alex, non uno sconto da girare al cliente.
                                                    ->default('listino')->required()->live()
                                                    ->helperText(fn (Get $get) => $get('ammortamento_base') === 'costo'
                                                        ? 'Si rientra della spesa e basta: nessun margine sulla macchina.'
                                                        : null),
                                                Forms\Components\TextInput::make('ammortamento_mesi')
                                                    ->label('Da recuperare in')
                                                    ->suffix('mesi')
                                                    ->placeholder('quanto il contratto')
                                                    ->helperText('Es. 36 per rientrare in tre anni su un contratto di cinque.')
                                                    ->numeric()->minValue(1)->live(onBlur: true),
                                            ]),

                                        // Fieldset non ha description(): la frase sul consumo
                                        // stimato sta sul campo del caffè, che è quello a cui si
                                        // riferisce.
                                        // Questi quattro importi sono il vecchio modo di prezzare
                                        // caffe' e detergenti, prima che esistessero le righe. Se
                                        // le righe ci sono, non li legge piu' nessuno -- restavano
                                        // pero' aperti in mezzo alla pagina, quattro caselle a
                                        // 0,00 che sembrano da compilare e non servono a niente.
                                        // Si chiudono da sole, e il titolo dice perche'.
                                        Forms\Components\Section::make('Cosa consuma ogni mese')
                                            // NASCOSTA, non piu' solo chiusa: con le righe in
                                            // piedi questi quattro numeri non li legge nessuno,
                                            // e un riquadro che dice "non usati" e' comunque
                                            // un riquadro da scorrere (Laura, 27/11/2026).
                                            //
                                            // Nascosta e non cancellata perche' il canone ci
                                            // ricade ancora sopra quando un gruppo non ha
                                            // righe: su un noleggio senza prospetto a voci
                                            // sono l'unico modo di prezzare caffe' e
                                            // detergenti, e li' tornano a vedersi.
                                            ->hidden(fn (Get $get): bool => static::ciSonoRighe($get))
                                            ->columns(4)
                                            ->schema([
                                                Forms\Components\TextInput::make('caffe_mese')
                                                    ->label('Caffè')
                                                    ->prefix('€')
                                                    ->helperText('Stima: se consuma più del previsto la differenza è vostra.')
                                                    ->numeric()->default(0)->live(onBlur: true)
                                                    ->dehydrated()->dehydratedWhenHidden(),
                                                Forms\Components\TextInput::make('ricarico_caffe')
                                                    ->label('Ricarico')
                                                    ->suffix('%')
                                                    ->helperText("Zero se l'importo accanto è già un prezzo di vendita.")
                                                    ->numeric()->default(0)->live(onBlur: true)
                                                    ->dehydrated()->dehydratedWhenHidden(),
                                                Forms\Components\TextInput::make('detergenti_mese')
                                                    ->label('Detergenti')
                                                    ->prefix('€')
                                                    ->helperText('Non sono nel Full-Service, che copre i ricambi.')
                                                    ->numeric()->default(0)->live(onBlur: true)
                                                    ->dehydrated()->dehydratedWhenHidden(),
                                                Forms\Components\TextInput::make('ricarico_detergenti')
                                                    ->label('Ricarico')
                                                    ->suffix('%')
                                                    ->numeric()->default(0)->live(onBlur: true)
                                                    ->dehydrated()->dehydratedWhenHidden(),
                                                // "Caffè compreso (kg/mese)" e "Detergenti compresi"
                                                // stavano qui: due caselle di testo libero per dire cosa
                                                // spettava al cliente. Le ha sostituite la sezione "Cosa
                                                // comprende il canone", che le stesse quantita' le tiene
                                                // voce per voce e le stampa nel contratto. Lasciarle
                                                // sarebbe peggio che inutile: si compilano credendo che
                                                // finiscano nel documento, e invece non le legge piu'
                                                // nessuno (Laura, 07/10/2026). Le colonne restano, con
                                                // quanto c'era scritto.
                                            ]),
                                    ]),

                            ]),
                        Forms\Components\Tabs\Tab::make('Cosa comprende')
                            ->icon('heroicon-o-squares-2x2')
                            ->schema([
                                Forms\Components\Section::make(fn (Get $get) => filled($get('prezzo_battuta'))
                                    ? 'Cosa comprende il corrispettivo'
                                    : 'Cosa comprende il canone')
                                    ->description(fn (Get $get) => 'Le quantità si scrivono ANNUE: il costo mensile lo calcola il programma.'
                                        .(filled($get('prezzo_battuta'))
                                            ? ' Nel contratto a erogazione non vengono stampate: il cliente legge quali prodotti riceve, non quanti.'
                                            : ' Sono quelle che il contratto promette al cliente.'))
                                    ->schema([
                                        // Da dove vengono le quantita'. Senza, fra due anni
                                        // nessuno sa piu' perche' erano 890 kg di caffe' e non
                                        // 600, e se il cliente raddoppia il servizio non c'e'
                                        // niente a cui appellarsi per rivedere il canone.
                                        // Vuoto = compresa nel canone, come e' sempre stato.
                                        Forms\Components\TextInput::make('installazione_costo')
                                            ->label('Contributo installazione (€)')
                                            ->helperText('Vuoto = compresa. Con un importo il contratto la sposta fra le cose escluse.')
                                            ->numeric()
                                            ->columnSpanFull(),
                                        Forms\Components\TextInput::make('spostamento_costo')
                                            ->label('Spostamento fra i locali (€ per spostamento)')
                                            ->helperText('Vuoto = l\'art. 7 vieta di spostarla.')
                                            ->numeric()
                                            ->columnSpanFull(),
                                        Forms\Components\TextInput::make('base_consumo')
                                            ->label('Consumi calcolati su')
                                            ->placeholder('Es. 250 colazioni al giorno')
                                            ->helperText(fn (Get $get) => filled($get('prezzo_battuta'))
                                                ? 'Non finisce nel contratto a erogazione: resta qui, come presupposto dei conti.'
                                                : 'Finisce nel contratto, nell\'articolo del canone: è il presupposto su cui si regge.')
                                            ->maxLength(255)
                                            ->columnSpanFull(),
                                    ]),

                                // Tre elenchi invece di uno con la tendina del gruppo su ogni
                                // riga: il caffe' si legge insieme al caffe' e i detergenti
                                // insieme ai detergenti, e ogni sezione sa gia' cosa contiene
                                // (Laura, 07/10/2026). Sono la stessa relazione filtrata: ognuno
                                // vede e cancella solo le proprie righe.
                                Forms\Components\Section::make('Caffè')
                                    ->description('Caffè in grani e decaffeinato, dal listino.')
                                    ->collapsible()
                                    ->schema([static::ripetitoreForniture(NoleggioFornitura::GRUPPO_CAFFE)]),

                                Forms\Components\Section::make('Polveri e solubili')
                                    ->description('Cioccolato, orzo, latte in polvere: dal listino, fra i liofilizzati.')
                                    ->collapsible()
                                    ->schema([static::ripetitoreForniture(NoleggioFornitura::GRUPPO_POLVERI)]),

                                Forms\Components\Section::make('Detergenti e igiene')
                                    ->description('Dal magazzino materiali, oppure scritti a mano se non sono a catalogo.')
                                    ->collapsible()
                                    ->schema([static::ripetitoreForniture(NoleggioFornitura::GRUPPO_DETERGENTI)]),

                                // Se restano vuoti il contratto li esclude per nome, cosi' nessuno
                                // dà per scontato che i bicchieri siano compresi.
                                // La sezione "Consumabili" (bicchieri, palette,
                                // zucchero) non c'e' piu': non si danno mai, e a
                                // sistema non c'e' una sola riga di quel gruppo
                                // (Laura, 27/11/2026). Il contratto continua a
                                // dichiararli esclusi, perche' quella clausola
                                // scatta proprio quando il gruppo e' vuoto -- e
                                // adesso e' vuoto sempre.

                            ]),
                    ]),
            ]),

            Forms\Components\Group::make()->columnSpan(['default' => 3, 'lg' => 1])->schema([
                Forms\Components\Section::make(fn (Get $get) => filled($get('prezzo_battuta'))
                    ? 'Quanto costa servirlo'
                    : 'Il canone')
                    ->schema([
                        Forms\Components\Placeholder::make('anteprima')
                            ->label('')
                            ->content(fn (Get $get): HtmlString => new HtmlString(static::anteprima($get))),
                    ]),
            ]),
        ]);
    }

    /**
     * L'anteprima mostra le tre voci separate e, soprattutto, il mese di
     * pareggio e lo scoperto a meta' contratto: il canone da solo non dice
     * quanto si rischia se il cliente disdice prima.
     */
    /**
     * L'elenco delle forniture di un gruppo: stessa relazione, filtrata.
     *
     * Ogni ripetitore vede e cancella solo le righe del proprio gruppo
     * (Filament filtra anche l'elenco dei record esistenti su cui decide le
     * cancellazioni), e il gruppo lo impone la sezione invece di chiederlo
     * riga per riga con una tendina.
     */
    public static function ripetitoreForniture(string $gruppo): Forms\Components\Repeater
    {
        return Forms\Components\Repeater::make('forniture_'.$gruppo)
            // Il filtro si passa a relationship(): e' il secondo argomento,
            // non un metodo a parte.
            ->relationship('forniture', fn ($query) => $query->where('gruppo', $gruppo))
            ->label('')
            ->columns(6)
            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data) => array_merge($data, ['gruppo' => $gruppo]))
            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data) => array_merge($data, ['gruppo' => $gruppo]))
            ->schema([
                static::sceltaProdotto($gruppo),
                // "Nome nel contratto" sembrava chiedere il nome DEL
                // contratto. E' il nome del prodotto, quello che il cliente
                // legge nell'elenco di cosa gli diamo (Laura, 27/11/2026).
                // Il nome non si scrive: lo da' l'articolo scelto sopra
                // (Laura, 27/11/2026 -- "uso il nome del materiale che c'e'
                // nel gestionale"). Resta come componente nascosto, non
                // cancellato, perche' e' lui a portare il valore nel
                // database: e' quello che il contratto stampa.
                //
                // Stesso trattamento che l'unita' ha gia' dal 10/11/2026.
                // Nascosto quando l'articolo c'e' -- lo da' lui -- ma VISIBILE
                // quando non c'e': 22 righe su 40 sono state scritte a mano
                // prima che il catalogo le coprisse, e nasconderlo sempre le
                // rendeva anonime, con una tendina vuota e nient'altro
                // (Laura, 27/11/2026: "non vedo gli articoli collegati").
                Forms\Components\TextInput::make('voce')
                    ->label('Nome del prodotto')
                    ->helperText('Scritto a mano: questo articolo non è a catalogo.')
                    ->maxLength(255)
                    ->hidden()
                    ->dehydrated()
                    ->dehydratedWhenHidden()
                    ->columnSpan(3),
                // Si scrive quello che il contratto promette -- "890 kg di
                // caffe' in tutto il nolo" -- e il mensile lo calcola il
                // programma dividendo per i mesi di contratto.
                //
                // Diceva "Q.tà/anno" e il conto divideva per dodici: su un
                // nolo di due mesi i 2 kg di cioccolato di Laura diventavano
                // 2,97 al mese invece di 17,80. "Le quantita' che ho messo
                // sono quelle consegnate per il periodo di nolo, non le quote
                // anno" (Laura, 01/12/2026).
                Forms\Components\TextInput::make('quantita')
                    ->label('Q.tà per il nolo')->numeric()->required()->live(onBlur: true)
                    // La colonna tiene tre decimali e il campo li mostrava
                    // tutti: 96 kg all'anno comparivano come "96.000", che in
                    // italiano si legge novantaseimila.
                    ->formatStateUsing(fn ($state) => $state === null || $state === ''
                        ? $state
                        : rtrim(rtrim(number_format((float) $state, 3, '.', ''), '0'), '.'))
                    ->columnSpan(2)
                    // Su quanti mesi si spalma: due livelli sopra, fuori dal
                    // ripetitore, c'e' la durata del contratto. Senza (un
                    // noleggio nuovo con la durata ancora da scrivere) si
                    // mostra il mese su dodici, che e' il criterio di prima.
                    ->helperText(function (Get $get): ?string {
                        if (blank($get('quantita'))) {
                            return null;
                        }

                        $mesi = (int) $get('../../mesi');
                        $mesi = $mesi > 0 ? $mesi : 12;
                        $alMese = (float) $get('quantita') / $mesi;

                        return '= '.rtrim(rtrim(number_format($alMese, 2, ',', '.'), '0'), ',')
                            .' al mese su '.$mesi.($mesi === 1 ? ' mese' : ' mesi');
                    }),
                // La pezzatura la dice il listino: "500 g" sta sul prodotto.
                // Riscriverla qui e' un doppione, e al primo cambio di formato
                // resta indietro senza che nessuno se ne accorga (Laura,
                // 10/11/2026). Resta scrivibile dove il catalogo non ce l'ha:
                // i materiali di magazzino non hanno una pezzatura, e "pz" o
                // "flaconi" li decide chi compila.
                Forms\Components\TextInput::make('unita')
                    ->label('Unità')->default('pz')->maxLength(16)->columnSpan(1)
                    // Nascosta, non bloccata: la tendina sopra la dice gia'
                    // ("Caffe' Lyrae Dorsoduro — 1 kg — € 15,00"), e una
                    // casella che ripete quello che si e' appena letto e'
                    // solo un'altra cosa da guardare (Laura, 10/11/2026).
                    // dehydratedWhenHidden: nascosta si salva lo stesso, se
                    // no la pezzatura sparirebbe dal database.
                    // Mai visibile: la pezzatura la dice l'articolo. Sulle
                    // poche righe che un articolo non ce l'hanno il nome si
                    // legge comunque nel titolo della riga, qui sotto
                    // (itemLabel).
                    ->hidden()
                    ->dehydrated()
                    ->dehydratedWhenHidden()
                    ->afterStateHydrated(function (Forms\Components\TextInput $campo, Get $get): void {
                        if ($p = static::prodottoDiListino($get)) {
                            $campo->state($p->formato);
                        }
                    }),
                // Di VENDITA: e' il prezzo che fa il canone. Il costo sta
                // nella casella accanto, se lo si sa.
                //
                // Anche questo si legge dal catalogo e non si ridigita. Dove
                // il catalogo il prezzo non ce l'ha -- due terzi del magazzino
                // -- la casella torna scrivibile, altrimenti il canone
                // perderebbe quella voce senza dirlo.
                // Il prezzo NON si scrive qui, mai (Laura, 27/11/2026): e' il
                // prezzo dell'articolo, e scriverlo sulla riga vuol dire
                // tenerne due copie che divergono al primo aggiornamento del
                // listino. Il campo resta, nascosto, perche' e' lui a portare
                // il valore nel database.
                Forms\Components\TextInput::make('prezzo_unitario')
                    ->numeric()
                    ->hidden()
                    ->dehydrated()
                    ->dehydratedWhenHidden()
                    ->afterStateHydrated(function (Forms\Components\TextInput $campo, Get $get): void {
                        if (($prezzo = static::prezzoDiCatalogo($get)) !== null) {
                            $campo->state($prezzo);
                        }
                    }),
                // Il prezzo si VEDE, non si tocca. E quando l'articolo non ce
                // l'ha si dice dov'e' il buco: 2.435 materiali su 3.605 non
                // hanno un listino, e una riga a zero non si nota finche' non
                // manca nel canone.
                Forms\Components\Placeholder::make('prezzo_visto')
                    ->label('Prezzo')
                    ->columnSpan(2)
                    ->content(function (Get $get): HtmlString {
                        if (($prezzo = static::prezzoDiCatalogo($get)) !== null) {
                            return new HtmlString('<span style="font-weight:600">€ '
                                .number_format($prezzo, 2, ',', '.').'</span>'
                                .'<span style="color:#6b7280"> — dal catalogo</span>');
                        }

                        if (blank($get('material_id')) && blank($get('prodotto_caffe_id'))) {
                            return new HtmlString('<span style="color:#6b7280">scegli l\'articolo</span>');
                        }

                        return new HtmlString('<span style="color:#b45309">questo articolo non ha un prezzo a listino: '
                            .'va messo nella sua anagrafica</span>');
                    }),
            ])
            // Il titolo porta il nome: e' l'unico posto in cui si legge, da
            // quando il campo e' nascosto. "96 1 kg/anno" si leggeva male,
            // adesso e' "96 × 1 kg in tutto il nolo".
            ->itemLabel(function (array $state): ?string {
                if (blank($state['voce'] ?? null)) {
                    return null;
                }

                $q = rtrim(rtrim(number_format((float) ($state['quantita'] ?? 0), 3, ',', '.'), '0'), ',');
                $u = trim((string) ($state['unita'] ?? ''));

                return $state['voce'].' — '.$q.($u !== '' ? ' × '.$u : '').' in tutto il nolo';
            })
            ->addActionLabel('Aggiungi una voce')
            ->defaultItems(0)
            ->columnSpanFull();
    }

    /**
     * Da dove si pesca la voce: caffe' e polveri stanno nel listino (e sono
     * due gruppi diversi dello stesso listino), i detergenti nel magazzino.
     * Una tendina sola per sezione, quella giusta.
     */
    protected static function sceltaProdotto(string $gruppo): Forms\Components\Select
    {
        // Detergenti e consumabili si pescano dal magazzino: nel listino
        // caffe' non ci sono ne' le pastiglie ne' i bicchieri.
        if (in_array($gruppo, [NoleggioFornitura::GRUPPO_DETERGENTI, NoleggioFornitura::GRUPPO_CONSUMABILI], true)) {
            return Forms\Components\Select::make('material_id')
                ->label('Dal magazzino materiali')
                // Ricerca sul server: i materiali sono 3.600 e un menu non li
                // tiene. Il codice sta in testa perche' e' quello che si digita.
                ->searchable()
                ->getSearchResultsUsing(fn (string $search) => Material::query()
                    ->where(fn ($q) => $q->where('code', 'like', "%{$search}%")
                        ->orWhere('type', 'like', "%{$search}%")
                        ->orWhere('variant', 'like', "%{$search}%"))
                    ->orderBy('code')->limit(50)->get()
                    ->mapWithKeys(fn (Material $m) => [$m->id => static::etichettaMateriale($m)])
                    ->all())
                ->getOptionLabelUsing(fn ($value) => ($m = Material::find($value))
                    ? static::etichettaMateriale($m)
                    : null)
                ->live()
                ->afterStateUpdated(function (Forms\Set $set, $state) {
                    if (! $state || ! ($m = Material::find($state))) {
                        return;
                    }
                    $set('voce', $m->display_label ?: $m->code);
                    // A magazzino i detergenti stanno a CONFEZIONE -- "pastiglie
                    // 100 pezzi", "15 taps" -- e il prezzo e' quello della
                    // confezione. La quantita' allora e' quante confezioni
                    // all'anno, e l'unita' non c'e' niente da sceglierla
                    // (Laura, 10/11/2026).
                    $set('unita', 'confezione');
                    // Due terzi del magazzino non ha un prezzo di listino:
                    // azzerare quello scritto a mano farebbe sparire il costo
                    // dal canone senza dirlo.
                    if ((float) $m->list_price > 0) {
                        $set('prezzo_unitario', (float) $m->list_price);
                    }
                })
                ->columnSpan(3);
        }

        // Nel listino caffe' i liofilizzati (cioccolato, orzo, deca solubile)
        // stanno in un gruppo a parte: ogni sezione vede solo i suoi.
        $gruppoListino = $gruppo === NoleggioFornitura::GRUPPO_POLVERI ? 'liofilizzati' : 'caffe';

        return Forms\Components\Select::make('prodotto_caffe_id')
            ->label('Dal listino')
            ->options(fn () => ProdottoCaffe::query()->where('attivo', true)->where('gruppo', $gruppoListino)
                ->orderBy('ordinamento')->get()
                ->mapWithKeys(fn (ProdottoCaffe $p) => [
                    $p->id => $p->nome.' — '.$p->formato.' — € '.number_format((float) $p->prezzo, 2, ',', '.'),
                ])->all())
            ->searchable()
            ->live()
            // Le righe inserite prima che il riferimento esistesse non ce
            // l'hanno: lo si ritrova dal nome, cosi' la tendina mostra subito
            // la voce giusta invece di sembrare mai compilata.
            ->afterStateHydrated(function (Forms\Components\Select $component, Get $get, $state) {
                if (filled($state) || blank($voce = $get('voce'))) {
                    return;
                }

                $component->state(ProdottoCaffe::where('nome', $voce)->value('id'));
            })
            ->afterStateUpdated(function (Forms\Set $set, $state) {
                if (! $state || ! ($p = ProdottoCaffe::find($state))) {
                    return;
                }
                $set('voce', $p->nome);
                $set('unita', $p->formato);
                $set('prezzo_unitario', (float) $p->prezzo);
            })
            ->columnSpan(3);
    }

    /**
     * Il prodotto di listino collegato a una riga, se c'e'.
     *
     * Serve a prendere pezzatura e prezzo da li' invece di farli ribattere:
     * sono gia' scritti sul prodotto, e due copie dello stesso numero
     * divergono al primo aggiornamento del listino.
     */
    protected static function prodottoDiListino(Get $get): ?ProdottoCaffe
    {
        $id = $get('prodotto_caffe_id');

        return filled($id) ? ProdottoCaffe::find($id) : null;
    }

    /** Il prezzo di vendita che il catalogo gia' conosce, o null se non lo sa. */
    protected static function prezzoDiCatalogo(Get $get): ?float
    {
        if ($p = static::prodottoDiListino($get)) {
            return (float) $p->prezzo;
        }

        $id = $get('material_id');

        if (filled($id) && ($m = Material::find($id)) && (float) $m->list_price > 0) {
            return (float) $m->list_price;
        }

        return null;
    }

    /** Se il noleggio ha almeno una riga di fornitura fra quelle che si stanno scrivendo. */
    protected static function ciSonoRighe(Get $get): bool
    {
        foreach (array_keys(NoleggioFornitura::gruppiLabels()) as $gruppo) {
            if (filled($get('forniture_'.$gruppo))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Un importo in euro. Con $decimali > 2 gli zeri in coda si tolgono:
     * il prezzo a battuta sta su quattro decimali perche' puo' valere
     * 0,4750, ma "€ 0,7000" si legge come un errore di battitura.
     */
    public static function importo(mixed $valore, int $decimali = 2): string
    {
        $scritto = number_format((float) $valore, $decimali, ',', '.');

        if ($decimali > 2) {
            $scritto = preg_replace('/(,\d\d)0+$/', '$1', $scritto);
        }

        return '€ '.$scritto;
    }

    protected static function anteprima(Get $get): string
    {
        $n = new Noleggio([
            'listino' => (float) $get('listino'),
            'costo' => (float) $get('costo'),
            'mesi' => max(1, (int) $get('mesi')),
            'margine' => (float) $get('margine'),
            'detergenti_mese' => (float) $get('detergenti_mese'),
            'ricarico_detergenti' => (float) $get('ricarico_detergenti'),
            'caffe_mese' => (float) $get('caffe_mese'),
            'ricarico_caffe' => (float) $get('ricarico_caffe'),
            'valore_residuo' => (float) $get('valore_residuo'),
            'full_service_percentuale' => (float) ($get('full_service_percentuale') ?: 10),
            'ammortamento_base' => $get('ammortamento_base') ?: 'costo',
            'ammortamento_mesi' => $get('ammortamento_mesi') ?: null,
        ]);
        $eur = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.');

        // I totali per gruppo si leggono dalle righe del ripetitore, cosi' si
        // muovono mentre si digita invece che al salvataggio.
        $perGruppo = collect(array_keys(NoleggioFornitura::gruppiLabels()))
            ->mapWithKeys(function (string $gruppo) use ($get) {
                $righe = collect($get('forniture_'.$gruppo) ?? []);

                // Diviso i mesi di contratto: le quantita' sono quelle di
                // tutto il nolo e qui si mostra il mese. Senza un divisore i
                // detergenti uscivano 1.191,69 al posto di 99,31 — il totale
                // del periodo spacciato per mensile. Lo stesso divisore di
                // NoleggioFornitura::mesiDiContratto(): se i due si scollano,
                // l'anteprima dice un canone e il contratto un altro.
                $mesi = (int) $get('mesi');
                $mesi = $mesi > 0 ? $mesi : 12;

                // Null, non zero, quando il gruppo non ha righe: cosi' il
                // calcolo ricade sugli importi complessivi di detergenti e
                // caffe', che e' come erano prezzati i noleggi prima del
                // prospetto a voci.
                return [$gruppo => $righe->isEmpty() ? null : $righe
                    // Arrotondata riga per riga come fa NoleggioFornitura al
                    // salvataggio: sommando i valori pieni l'anteprima
                    // divergerebbe dal contratto di qualche centesimo.
                    ->sum(fn ($f) => round((float) ($f['quantita'] ?? 0) / $mesi
                        * (float) ($f['prezzo_unitario'] ?? 0), 2))];
            });

        // Il totale si calcola con le righe che si stanno scrivendo: prima
        // usava un noleggio senza forniture e il canone dell'anteprima
        // divergeva da quello del contratto (Laura, 07/10/2026).
        $r = $n->ricalcola($perGruppo->filter(fn ($v) => $v !== null)->all());
        $meta = (int) max(1, round($r->mesi / 2));

        $righe = [
            ['Quota macchina', $eur($r->quotaMacchina)],
            ['Full-Service', $eur($r->quotaServizio)],
        ];
        foreach (NoleggioFornitura::gruppiLabels() as $chiave => $etichetta) {
            if (($perGruppo[$chiave] ?? null) > 0) {
                $righe[] = [$etichetta, $eur($perGruppo[$chiave])];
            }
        }
        if ($perGruppo->filter(fn ($v) => $v !== null)->isEmpty()) {
            $righe[] = ['Detergenti', $eur($r->quotaDetergenti)];
            $righe[] = ['Caffè', $eur($r->quotaCaffe)];
        }
        $corpo = '';
        foreach ($righe as [$k, $v]) {
            $corpo .= '<div style="display:flex;justify-content:space-between;padding:2px 0;"><span>'.$k.'</span><span>'.$v.'</span></div>';
        }

        $battuta = (float) $get('prezzo_battuta');

        $out = '<div style="max-width:30rem;">'.$corpo
            .'<div style="display:flex;justify-content:space-between;border-top:2px solid currentColor;margin-top:6px;padding-top:6px;font-weight:700;font-size:1.1em;">'
            .'<span>'.($battuta > 0 ? 'Costo pieno mensile' : 'Canone mensile').'</span>'
            .'<span>'.$eur($r->canone).'</span></div>'
            .'<div style="margin-top:10px;font-size:.9em;opacity:.85;">';

        // A erogazione l'incasso lo fanno le battute, e quante saranno non lo
        // sa nessuno: moltiplicare il costo per i mesi darebbe un totale che
        // non incassa nessuno, e il pareggio in mesi sarebbe altrettanto
        // finto. L'unica cosa esatta e' quante erogazioni servono per
        // coprire i costi (Laura, 10/11/2026).
        if ($battuta > 0) {
            $quante = fn (float $costo): string => number_format((int) ceil($costo / $battuta), 0, ',', '.');
            $fisso = $r->quotaMacchina + $r->quotaServizio;

            $out .= 'Macchina e full-service pagati da <strong>'.$quante($fisso).' erogazioni al mese</strong><br>'
                .'Tutto pagato da <strong>'.$quante((float) $r->canone).' al mese</strong>';

            if (filled($get('minimo_mensile')) && (float) $get('minimo_mensile') > 0) {
                $out .= '<br>Il minimo ne copre <strong>'.$quante((float) $get('minimo_mensile')).'</strong>';
            }
        } else {
            $out .= 'Incasso totale su '.$r->mesi.' mesi: <strong>'.$eur($r->incassoTotale).'</strong><br>'
                .'In pari dal <strong>'.($r->mesePareggio ? $r->mesePareggio.'° mese' : '—').'</strong>'
                .($r->mesePareggio && $r->mesePareggio > $r->mesi ? ' <strong>(oltre la durata: il contratto non recupera il costo)</strong>' : '').'<br>'
                .'Se disdicono al '.$meta.'° mese restano scoperti <strong>'.$eur($r->scopertoSeDisdettaAl($meta)).'</strong>';
        }

        return $out.'</div></div>';
    }

    public static function table(Table $table): Table
    {
        return $table
            // Come i preventivi: si ordina per numero e non per created_at.
            // Il numero cresce in ordine di creazione ed e' univoco per riga,
            // quindi l'ordinamento e' stabile; created_at su righe create
            // nello stesso minuto non lo e'.
            ->defaultSort('number', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Numero')
                    ->weight('medium')->searchable()->sortable(),
                // Niente ->wrap(): in una colonna stretta una ragione sociale
                // lunga ("NATO Stability Policing Centre of Excellence") si
                // spezzava su cinque righe e da sola decideva l'altezza di
                // tutta la riga, con l'elenco che diventava una colonna di
                // blocchi invece che una tabella (Laura, 16/11/2026). Tagliata
                // con il nome intero nel tooltip.
                Tables\Columns\TextColumn::make('customer.company_name')->label('Cliente')
                    ->searchable()->sortable()
                    ->formatStateUsing(fn (?string $state) => DisplayName::titleCase($state))
                    ->limit(30)
                    ->tooltip(function (Noleggio $record): ?string {
                        // Variabile tipizzata e non $record->customer?->company_name:
                        // la relazione e' dichiarata su Model, e l'analisi statica
                        // non sa che quel Model e' un Customer.
                        $cliente = $record->customer;

                        return $cliente instanceof Customer ? DisplayName::titleCase($cliente->company_name) : null;
                    }),
                // Come nei preventivi e nelle richieste: la zona e' il primo
                // filtro mentale quando si scorre un elenco di clienti.
                Tables\Columns\TextColumn::make('customer.province')->visibleFrom('md')
                    ->label('Prov.')
                    ->badge()
                    ->color('gray')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('data_inizio')->visibleFrom('md')
                    ->label('Decorrenza')->date('d/m/Y')->sortable()->placeholder('—'),
                Tables\Columns\TextColumn::make('stato')->label('Stato')->badge()
                    ->formatStateUsing(fn (string $state) => Noleggio::statiLabels()[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        Noleggio::STATO_ATTIVO => 'success',
                        Noleggio::STATO_INVIATO => 'info',
                        Noleggio::STATO_RIFIUTATO => 'danger',
                        Noleggio::STATO_CHIUSO => 'gray',
                        default => 'warning',
                    }),
                // A battuta il canone non si fattura: in colonna ci va
                // quello che il cliente paga davvero, se no l'elenco mostra
                // 580,08 accanto a un contratto da 0,50 a erogazione
                // (Laura, 10/11/2026).
                // Durata sulla stessa riga dell'importo e non come
                // descrizione sotto: due parole non valgono una seconda riga
                // su ognuna delle righe della tabella.
                Tables\Columns\TextColumn::make('canone')->label('Corrispettivo')->sortable()
                    ->state(fn (Noleggio $record): string => (filled($record->prezzo_battuta)
                        ? static::importo($record->prezzo_battuta, 4).' a erogazione'
                        : static::importo($record->canone).' al mese')
                        .' · '.$record->mesi.' mesi'),
                // La domanda che ci si fa scorrendo l'elenco e' "gliel'ho
                // mandato?": la risposta stava dentro la scheda, una per una.
                // L'indirizzo sta nel tooltip e non sotto la data: era la
                // cosa piu' larga della tabella (37 caratteri senza spazi, che
                // non vanno a capo) e spingeva il cliente in una colonna da
                // cinque righe. La domanda a cui serve rispondere scorrendo
                // l'elenco resta "gliel'ho mandato?", e a quella basta la data.
                Tables\Columns\TextColumn::make('inviato')->visibleFrom('md')
                    ->label('Inviato')
                    ->state(fn (Noleggio $record) => $record->emails->first()?->created_at?->format('d/m/Y'))
                    ->tooltip(fn (Noleggio $record): ?string => $record->emails->first()?->recipient_email)
                    ->color(fn (Noleggio $record) => $record->emails->first() ? 'success' : 'gray')
                    ->placeholder('mai'),
                // Numeri nostri, come "Visto" sui preventivi: utili ma non da
                // tenere sempre a schermo.
                Tables\Columns\TextColumn::make('descrizione')->label('Oggetto')->limit(34)
                    ->searchable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('mese_pareggio')->label('In pari dal')
                    ->formatStateUsing(fn (?int $state) => $state ? $state.'°' : '—')
                    ->color(fn (?int $state, Noleggio $record) => $state && $state > $record->mesi ? 'danger' : null)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('stato')->label('Stato')->options(Noleggio::statiLabels()),
                Tables\Filters\SelectFilter::make('customer_id')
                    ->label('Cliente')
                    ->relationship('customer', 'company_name', modifyQueryUsing: fn ($query) => $query->orderBy('company_name'))
                    ->getOptionLabelFromRecordUsing(fn ($record) => DisplayName::customerOption($record))
                    ->searchable()
                    ->preload(),
                Tables\Filters\Filter::make('data_inizio')
                    ->label('Periodo')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Dal'),
                        Forms\Components\DatePicker::make('until')->label('Al'),
                    ])
                    ->query(fn ($query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('data_inizio', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('data_inizio', '<=', $d))),
            ])
            ->actions([
                // Stessa disposizione di Preventivi e Offerte: in riga
                // restano il documento e l'azione che "conclude" qualcosa,
                // il resto va sotto i tre puntini. Quattro pulsanti in fila
                // su ogni riga erano un muro, e per leggere la riga bisognava
                // scavalcarli.
                static::azioneContratto(Tables\Actions\Action::make('contratto')),
                static::azioneInvio(Tables\Actions\Action::make('invia')),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\ViewAction::make()
                        ->color('gray'),
                    Tables\Actions\EditAction::make()
                        ->color('gray'),
                ]),
            ]);
    }

    /**
     * Codice in testa perche' e' quello che si cerca ("23-020"), e il prezzo
     * solo se c'e': scrivere "€ 0,00" su un articolo senza listino sembra un
     * articolo gratis invece che un prezzo da mettere.
     */
    public static function etichettaMateriale(Material $m): string
    {
        $prezzo = (float) $m->list_price > 0
            ? ' — € '.number_format((float) $m->list_price, 2, ',', '.')
            : ' — prezzo da indicare';

        return $m->code.' — '.($m->display_label ?: $m->code).$prezzo;
    }

    /**
     * Il contratto in PDF. La stessa azione serve la tabella e la scheda, cosi'
     * il documento e' uno solo: due generatori divergono al primo cambio di
     * condizioni, e si scopre dal cliente che ne ha ricevuto una versione
     * vecchia.
     */
    public static function azioneContratto($azione)
    {
        return $azione
            ->label('Contratto PDF')
            // Si apre in una scheda nuova invece di scaricarsi: controllando
            // una virgola alla volta, dopo dieci prove i Download sono pieni
            // di contratti uguali e non si sa piu' qual e' l'ultimo
            // (Laura, 07/10/2026). Da li' si stampa o si salva se serve.
            ->icon('heroicon-o-document-magnifying-glass')
            ->color('gray')
            ->url(fn (Noleggio $record) => route('noleggi.contratto', $record), shouldOpenInNewTab: true);
    }

    /**
     * Un generatore solo per lo scarico e per l'allegato della mail: se si
     * sdoppiano, il cliente riceve per posta una versione diversa da quella
     * che si vede premendo "Contratto PDF".
     */
    public static function buildPdf(Noleggio $record)
    {
        return OutsideLivewireRender::run(fn () => Pdf::loadView('pdf.noleggio', [
            'noleggio' => $record->load(['customer', 'machineUnit', 'forniture']),
            'tenant' => $record->tenant,
        ]));
    }

    public static function nomeFile(Noleggio $record): string
    {
        // Dal numero, come "preventivo-PRV-2026-0079.pdf": il nome del
        // cliente faceva file lunghissimi e indistinguibili fra due proposte
        // allo stesso cliente.
        return 'noleggio-'.($record->number ?: str($record->customer?->company_name ?: 'cliente')->slug()).'.pdf';
    }

    /**
     * L'invio al cliente, con le stesse regole delle offerte: si scrive al
     * cliente e non a chi paga, la chiusura e i recapiti sono prestampati
     * nella mail e non si toccano da qui, e di ogni invio resta traccia.
     */
    public static function azioneInvio($azione)
    {
        return $azione
            ->label('Invia al cliente')
            ->icon('heroicon-o-paper-airplane')
            ->modalHeading('Invia il contratto di noleggio')
            ->modalSubmitActionLabel('Invia')
            ->form(static::inviaFormSchema())
            ->action(fn (Noleggio $record, array $data) => static::invia($record, $data));
    }

    /** @return array<Forms\Components\Component> */
    public static function inviaFormSchema(): array
    {
        return [
            Forms\Components\TextInput::make('recipient_email')
                ->label('Email destinatario')
                ->email()->required()
                ->default(fn (Noleggio $record) => $record->customer?->primaryEmail()),
            Forms\Components\TextInput::make('cc_email')
                ->label('CC (opzionale)')
                ->email(),
            Forms\Components\TextInput::make('subject')
                ->label('Oggetto')
                ->required()
                ->default(fn (Noleggio $record) => static::oggettoEmail($record)),
            // ACCESO di default, al contrario dei preventivi e dei
            // contratti di assistenza.
            //
            // Li' l'allegato si spegne perche' il documento vive sulla
            // pagina del cliente, e dal link si sa anche quando l'ha
            // aperto. Il noleggio quella pagina non ce l'ha: il PDF e'
            // l'unico modo in cui il contratto viaggia, quindi spegnerlo e'
            // l'eccezione — la mail che accompagna un contratto gia'
            // consegnato a mano, o che lo richiama dopo una telefonata.
            Forms\Components\Toggle::make('allega_pdf')
                ->label('Allega il PDF del contratto')
                ->helperText('Spento, la mail parte senza il contratto: il noleggio non ha una pagina del cliente, quindi il documento deve essergli già arrivato per altra via.')
                ->default(true)
                ->live()
                ->afterStateUpdated(function (Forms\Set $set, Forms\Get $get, ?Noleggio $record, bool $state): void {
                    // Il testo cambia solo se e' ancora quello di partenza:
                    // chi l'ha riscritto a mano non se lo vede buttare via
                    // premendo un interruttore.
                    if ($record !== null && $get('custom_message') === static::testoEmail($record, ! $state)) {
                        $set('custom_message', static::testoEmail($record, $state));
                    }
                }),
            AllegatiEmail::make(fn (?Noleggio $record, Forms\Get $get) => $record && ($get('allega_pdf') ?? true)
                ? [static::nomeFile($record)]
                : []),
            Forms\Components\RichEditor::make('custom_message')
                ->label('Testo email (modificabile)')
                ->toolbarButtons(['bold', 'italic', 'bulletList', 'orderedList', 'link', 'undo', 'redo'])
                ->default(fn (Noleggio $record) => static::testoEmail($record))
                ->helperText('La chiusura e i recapiti sono prestampati e non si modificano da qui.'),
        ];
    }

    public static function oggettoEmail(Noleggio $record): string
    {
        return 'Contratto di noleggio operativo'
            .($record->number ? ' '.$record->number : '')
            .' — '.(DisplayName::titleCase($record->customer?->company_name) ?: 'proposta');
    }

    /**
     * Il testo di partenza. Con l'allegato nomina il PDF, senza non puo':
     * promettere un contratto che non parte e' il modo piu' veloce per
     * farsi richiamare (vedi il modulo d'invio, allega_pdf).
     */
    public static function testoEmail(Noleggio $record, bool $conPdf = true): string
    {
        $nome = DisplayName::titleCase($record->customer?->company_name)
            ?: (DisplayName::titleCase($record->customer?->full_name) ?: 'Cliente');

        // Su un contratto a erogazione il canone non esiste, e scriverlo
        // qui era meta' dell'equivoco di Stalon: contratto a 0,50 a battuta,
        // mail che parlava di canone (12/10/2026).
        $compreso = filled($record->prezzo_battuta)
            ? 'nel corrispettivo a erogazione'
            : 'nel canone';

        return implode('', [
            '<p>Gentile '.e($nome).',</p>',
            $conPdf
                ? '<p>in allegato il contratto di noleggio operativo con il dettaglio di quanto è compreso '.$compreso.'.</p>'
                : '<p>le riepiloghiamo qui sotto il contratto di noleggio operativo, con quanto è compreso '.$compreso.'.</p>',
            '<p>Se le condizioni sono di suo gradimento, può restituircelo firmato per accettazione.</p>',
        ]);
    }

    public static function invia(Noleggio $record, array $data): void
    {
        $cc = array_values(array_unique(array_filter([
            $data['cc_email'] ?? null,
            // Lista sua, non quella dei preventivi: vedi Impostazioni >
            // Notifiche, voce "Noleggi".
            ...($record->tenant?->notificationRecipients('noleggio') ?? []),
        ])));

        try {
            Mail::to($data['recipient_email'])
                ->cc($cc)
                ->send(new NoleggioMail(
                    $record,
                    // Il PDF si costruisce solo se parte: su un noleggio con
                    // dodici macchine non e' un disegno gratis.
                    ($data['allega_pdf'] ?? true) ? static::buildPdf($record)->output() : null,
                    static::nomeFile($record),
                    $data['custom_message'] ?? null,
                    $data['subject'] ?? static::oggettoEmail($record),
                ));

            static::registraInvio($record, $data);

            // Come sui preventivi: partito il documento, lo stato lo dice.
            // Restava "Bozza" anche dopo averlo mandato al cliente, e
            // l'elenco non distingueva piu' cosa era uscito e cosa no
            // (Laura, 09/10/2026). Solo da bozza: un contratto gia' attivo
            // che si rimanda non torna indietro.
            if ($record->stato === Noleggio::STATO_BOZZA) {
                $record->update(['stato' => Noleggio::STATO_INVIATO]);
            }

            Notification::make()->title('Contratto inviato')->success()->send();
        } catch (\Throwable $e) {
            report($e);
            // Si annota anche il fallimento: un contratto che non e' partito
            // e' il peggiore da scoprire per caso, settimane dopo.
            static::registraInvio($record, $data, errore: $e->getMessage());

            Notification::make()->title('Invio fallito')->body($e->getMessage())->danger()->send();
        }
    }

    public static function registraInvio(Noleggio $record, array $data, ?string $errore = null): void
    {
        $record->emails()->create([
            'user_id' => Auth::id(),
            'recipient_email' => $data['recipient_email'],
            'cc_email' => $data['cc_email'] ?? null,
            'subject' => $data['subject'] ?? static::oggettoEmail($record),
            'message' => $data['custom_message'] ?? null,
            'status' => $errore === null ? 'sent' : 'failed',
            'error_message' => $errore,
        ]);
    }

    /** Gli invii servono alla colonna "Inviato": caricati insieme, non uno per riga. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('emails');
    }

    public static function getPages(): array
    {
        return [
            'index' => NoleggioResource\Pages\ListNoleggi::route('/'),
            // "create" PRIMA di "view": /{record} intercetta qualunque cosa,
            // /create compreso, e la pagina di creazione rispondeva 404
            // cercando un noleggio chiamato "create" (07/10/2026).
            'create' => NoleggioResource\Pages\CreateNoleggio::route('/create'),
            'view' => NoleggioResource\Pages\ViewNoleggio::route('/{record}'),
            'edit' => NoleggioResource\Pages\EditNoleggio::route('/{record}/edit'),
        ];
    }
}
