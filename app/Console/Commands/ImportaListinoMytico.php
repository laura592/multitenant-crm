<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\Category;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\ProductOptionSlot;
use App\Models\ProductOptionSlotItem;
use App\Models\ProductPrice;
use App\Models\Supplier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Porta a catalogo la linea Mytico dal listino "Italy RRP EUR Mytico
 * ITA_2026_V1.0" (valido dal 01.01.2026), com'e' gia' a catalogo la A600 o
 * la Nuova A Line: famiglie, varianti base, slot di configurazione, opzioni
 * con il loro prezzo e la riga del listino con il PDF allegato.
 *
 * All'inizio (30/11/2026) si era usata la versione GLOBAL in inglese, l'unica
 * che avevamo. Il 01/12 e' arrivata quella italiana e sono stati confrontati
 * tutti e 23 i prezzi, uno per uno: sono IDENTICI, quindi il catalogo non ha
 * dovuto cambiare niente ed e' cambiato solo il documento allegato. Vale la
 * pena saperlo per i prossimi listini -- fra GLOBAL EUR e Italy EUR, almeno
 * sulla Mytico, cambia la lingua e non il prezzo -- ma va ricontrollato ogni
 * volta: quello che si allega e si manda a un cliente e' l'italiano.
 *
 * I dati NON si leggono dal PDF a runtime: sono trascritti qui riga per
 * riga, come fa FrankeAccountingHousingsSeeder per gli alloggiamenti di
 * conteggio. Un listino Franke e' una tabella impaginata, non un tracciato:
 * un parser che oggi legge "840" domani legge "8 40" perche' e' cambiata
 * l'interlinea, e il numero sbagliato finisce su un preventivo vero. Il PDF
 * serve solo per essere archiviato e riletto da un umano.
 *
 * Il comando e' idempotente: riconosce dallo sku cio' che esiste gia' e non
 * duplica niente. Rilanciarlo dopo un "--dry-run" o dopo un'esecuzione
 * riuscita non crea una seconda Mytico Due.
 */
class ImportaListinoMytico extends Command
{
    protected $signature = 'catalogo:importa-mytico
        {pdf? : Il PDF del listino da archiviare (se manca si usa quello gia\' in storage)}
        {--dry-run : Elenca cosa verrebbe creato senza scrivere niente}';

    protected $description = 'Importa a catalogo la linea Franke Mytico dal listino Italy RRP EUR 2026 V1.0';

    private const LISTINO_NOME = 'Franke Mytico - Italy RRP EUR 2026 V1.0';

    private const LISTINO_FILE = 'price-lists/listini/mytico-italia-2026-v1.pdf';

    /**
     * Il listino dichiara "Valid from: 01.01.2026" e nient'altro. La chiusura
     * al 31/12 e' nostra: tutte le righe di listino del 2026 gia' a catalogo
     * (Bianchi, Dalla Corte, Classic A Line) sono chiuse cosi', ed e' quello
     * che permette di tenere il prezzo 2025 e quello 2026 sullo stesso
     * prodotto senza che si sovrappongano.
     */
    private const VALIDO_DA = '2026-01-01';

    private const VALIDO_A = '2026-12-31';

    private const CATEGORIA_MACCHINE = 'Macchine per il caffè Mytico';

    private const CATEGORIA_OPZIONI = 'Opzioni Mytico';

    /**
     * Gli accessori per l'acqua mobile stanno con i loro simili gia' a
     * catalogo (560.0539.245, 559.0611.422, ...): nel passo "Accessori
     * aggiuntivi" del wizard le opzioni sono raggruppate per categoria, e
     * cosi' i serbatoi restano un blocco a parte invece di finire mescolati
     * alle opzioni della macchina.
     */
    private const CATEGORIA_ACCESSORI = 'Accessori Franke';

    /**
     * Le tre famiglie sono i tre capitoli del listino. Una sola famiglia
     * "Mytico" non andava bene: il 3° macinacaffe' costa 720 sulla Due e 840
     * sulla Vario, quindi le due linee hanno per forza opzioni distinte, e
     * una famiglia unica le avrebbe mostrate tutte insieme nel wizard
     * lasciando scegliere il prezzo sbagliato. La granularita' e' la stessa
     * che hanno gia' A600/A800/"Bianchi Desia Fresh Milk": una famiglia per
     * linea, non una per marchio.
     *
     * @var array<int, string>
     */
    private const FAMIGLIE = [
        'Mytico Due',
        'Mytico Vario',
        'Mytico Vario PrecisionFoam',
    ];

    /**
     * Slot di configurazione: stessi nomi e stesso ordinamento della Nuova A
     * Line (cooling_unit 10, il grosso a 20, steam 30), cosi' le due linee si
     * comportano uguale nel wizard. Le etichette sono quelle gia' in uso per
     * quei nomi di slot.
     *
     * cooling_unit e' l'unico obbligatorio, e solo perche' lo dice il listino
     * su ogni Vario: "Franke cooling unit required". Con una sola unita'
     * ammessa (i modelli IMI) il wizard la include da se' senza chiedere;
     * con due la fa scegliere, ma non lascia andare avanti senza.
     *
     * @var array<string, array{label: string, min: int, max: int|null, required: bool, sort: int}>
     */
    // Le etichette che il venditore legge nel configuratore. In italiano, e
    // riprese da quelle gia' usate a catalogo sullo stesso slot_name
    // ("Macinacaffe'" sta su 17 prodotti, "Accessori aggiuntivi" su 47):
    // due nomi diversi per la stessa sezione fanno sembrare due macchine
    // diverse due cose diverse. 'powder' non aveva ancora un'etichetta
    // italiana da nessuna parte e prende il termine del listino Franke.
    private const SLOT = [
        'cooling_unit' => ['label' => 'Frigo latte', 'min' => 1, 'max' => 1, 'required' => true, 'sort' => 10],
        'grinder' => ['label' => 'Macinacaffè', 'min' => 0, 'max' => null, 'required' => false, 'sort' => 20],
        'powder' => ['label' => 'Dosatore polvere', 'min' => 0, 'max' => null, 'required' => false, 'sort' => 20],
        'addon' => ['label' => 'Accessori aggiuntivi', 'min' => 0, 'max' => null, 'required' => false, 'sort' => 20],
        'color' => ['label' => 'Colore/Estetica', 'min' => 0, 'max' => null, 'required' => false, 'sort' => 20],
        'license' => ['label' => 'Connettività e pagamento', 'min' => 0, 'max' => null, 'required' => false, 'sort' => 20],
        'steam' => ['label' => 'Lancia vapore', 'min' => 0, 'max' => null, 'required' => false, 'sort' => 30],
    ];

    /**
     * Unita' di raffreddamento, opzioni e accessori nuovi di questo listino.
     *
     * Il nome porta fra parentesi la linea a cui appartiene il prezzo, come
     * gia' fanno le opzioni "(New A Line)": due righe che si chiamano
     * entrambe "3° Macinacaffè" ma costano 720 e 840 sono indistinguibili in
     * un elenco, e chi quota sbaglia.
     *
     * @var array<int, array{sku: string, name: string, description: string, price: float|int, categoria: string}>
     */
    private const OPZIONI = [
        // --- Unita' di raffreddamento (listino pag. 6 e 7) -------------------
        // Il prezzo di listino e' quello della CONFIGURAZIONE, non del pezzo:
        // "2 x UT12 FM CM 1OM ... 11700" sono due unita' per 11.700 €, non una.
        // Tenerle come un'unica riga da 11.700 e' l'unico modo perche' la
        // selezione nel wizard (una scelta = una riga di preventivo) produca
        // la cifra del listino; spezzarle in 5.850 l'una sarebbe un prezzo
        // che Franke non ha mai scritto.
        [
            'sku' => 'MYTICO-CU-UT12-TWIN-2OM',
            'name' => '1 x UT12 FM CM Twin 2OM (Mytico)',
            'description' => '550.0678.834 - 1 unità di raffreddamento (1 x 12 l o 2 x 4,5 l) per entrambi i moduli caffè, montaggio sottobanco',
            'price' => 7755,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-CU-UT12-1OM',
            'name' => '2 x UT12 FM CM 1OM (Mytico)',
            'description' => '550.0711.187 - 1 unità di raffreddamento (12 l) per modulo caffè, montaggio sottobanco. Il prezzo di listino è per le due unità insieme.',
            'price' => 11700,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-CU-UT12-2OM',
            'name' => '2 x UT12 FM CM 2OM (Mytico IMI)',
            'description' => '550.0711.188 - 1 unità di raffreddamento (2 x 4,5 l) per modulo caffè, montaggio sottobanco. Solo per i modelli IMI. Il prezzo di listino è per le due unità insieme.',
            'price' => 16530,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],

        // --- Macinacaffe': stessa opzione, due prezzi ------------------------
        // Qui sta la trappola di questo listino. 3° e 4° macinacaffe' costano
        // 720 sulla Due e 840 su entrambe le Vario: una riga sola a catalogo
        // avrebbe messo 120 € di errore su ogni preventivo di una delle due
        // linee. Tutte le altre opzioni che compaiono su piu' pagine hanno
        // invece lo stesso identico prezzo, e quelle restano una riga sola.
        [
            'sku' => 'MYTICO-DUE-OPT-3G',
            'name' => '3° Macinacaffè (Mytico Due)',
            'description' => '2x 0,55 kg',
            'price' => 720,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-DUE-OPT-4G',
            'name' => '4° Macinacaffè (Mytico Due)',
            'description' => '2x 0,55 kg',
            'price' => 720,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-VARIO-OPT-3G',
            'name' => '3° Macinacaffè (Mytico Vario)',
            'description' => '2x 0,55 kg',
            'price' => 840,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-VARIO-OPT-4G',
            'name' => '4° Macinacaffè (Mytico Vario)',
            'description' => '2x 0,55 kg',
            'price' => 840,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],

        // --- Opzioni con lo stesso prezzo su tutte e tre le linee ------------
        [
            'sku' => 'MYTICO-OPT-HOPPERS',
            'name' => 'Grandi contenitori di caffè in grani (Mytico)',
            'description' => '2,2 kg al posto di 1,1 kg, oppure 2x 1,1 kg al posto di 2x 0,55 kg',
            'price' => 235,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            // Il listino scrive il "al posto di" in modo diverso sulle due
            // Vario (lancia vapore S1 sulla Vario, erogatore PrecisionFoam
            // sulla PF) ma il prezzo e' lo stesso: una riga sola che dice
            // tutte e due le cose, invece di due righe da 730 € identiche.
            'sku' => 'MYTICO-OPT-DP',
            'name' => 'Dosatore polvere (Mytico)',
            'description' => 'Per il modulo caffè destro, al posto della dotazione standard di destra: lancia vapore S1 sulla Mytico Vario, erogatore PrecisionFoam sulla Mytico Vario PrecisionFoam',
            'price' => 730,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-OPT-S3-DX',
            'name' => 'Autosteam Pro S3 destra (Mytico)',
            'description' => 'Al posto della lancia vapore S1 (destra)',
            'price' => 495,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            // Sulla Mytico Due il piano scaldatazze attivo e' gia' di serie
            // (lo dice l'elenco delle dotazioni) e infatti nella sua pagina
            // non compare fra le opzioni: va offerto solo sulle Vario.
            'sku' => 'MYTICO-OPT-CUPTRAY',
            'name' => 'Supporto tazza riscaldato in modo attivo (Mytico)',
            'description' => 'Attivabile manualmente',
            'price' => 205,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-OPT-GROUNDS',
            'name' => 'Scarico fondi (Mytico)',
            'description' => 'Richiede il passaggio nel banco; prezzo per modulo caffè',
            'price' => 190,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-OPT-REARLIGHT',
            'name' => 'Retroilluminazione (Mytico)',
            'description' => '',
            'price' => 425,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            'sku' => 'MYTICO-OPT-RAL',
            'name' => 'Pannelli laterali nel colore RAL preferito (Mytico)',
            'description' => 'Al posto di uno dei 6 colori Franke',
            'price' => 1360,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],
        [
            // Non e' un accessorio fra gli altri: senza questa opzione la
            // Mytico non parla con la cassa, e tutta la pagina "Mytico
            // accounting systems" (smartSCHANK compreso) non serve a niente.
            // Lo dice il listino in testa a quella pagina.
            'sku' => 'MYTICO-OPT-CSI',
            'name' => 'Tecnologia di protocollo CSI (Mytico)',
            'description' => 'Inclusi 2 cavi RS232 per la comunicazione con sistemi di erogazione, registratori di cassa o con smartSCHANK assistant. Necessaria per collegare la Mytico a un sistema di conteggio.',
            'price' => 295,
            'categoria' => self::CATEGORIA_OPZIONI,
        ],

        // --- Accessori acqua mobile (listino pag. 10) ------------------------
        // Stessi articoli degli accessori gia' a catalogo e stessi prezzi
        // 2026 (540 / 1420 / 825), ma con un codice Franke nuovo: i vecchi
        // 560.0539.245, 559.0611.422 e 559.0615.128 sono per le A Line. Sul
        // preventivo finisce il codice che poi si ordina, quindi questi sono
        // prodotti a se' e lo sku e' il codice, come per gli altri articoli
        // Franke identificati da un codice.
        [
            'sku' => '559.0748.406',
            'name' => 'Serbatoio acqua di scarico 16 l (Mytico)',
            'description' => 'Serbatoio acqua di scarico (16 l) con sensore di livello continuo',
            'price' => 540,
            'categoria' => self::CATEGORIA_ACCESSORI,
        ],
        [
            'sku' => '559.0748.402',
            'name' => 'Kit pompa con serbatoi d\'acqua 16 l (Mytico)',
            'description' => 'Serbatoio esterno acqua pulita e di scarico (16 l ciascuno) con sensore di livello continuo e pompa esterna',
            'price' => 1420,
            'categoria' => self::CATEGORIA_ACCESSORI,
        ],
        [
            'sku' => '559.0748.405',
            'name' => 'Kit pompa per bottiglie d\'acqua (Mytico)',
            'description' => 'Adattatore per bottiglie d\'acqua pulita e di scarico con sensore di livello continuo e pompa esterna',
            'price' => 825,
            'categoria' => self::CATEGORIA_ACCESSORI,
        ],
    ];

    /**
     * Le pagine "Mytico accounting systems" e "FrankeCloud" del listino sono
     * righe che a catalogo ci sono gia' — stesso articolo, stesso identico
     * prezzo 2026 verificato uno per uno — perche' sono le stesse del listino
     * Classic A Line. Qui si collegano agli slot delle Mytico, non si
     * ricreano: una seconda "FrankeCloud: licenza Monitor" da 213 € a
     * catalogo e' solo un modo per far scegliere a qualcuno quella sbagliata.
     *
     * @var array<int, string>
     */
    private const LICENZE_ESISTENTI = [
        'OPT-IOT-4G',
        'LIC-FC-MANAGE',
        'LIC-FC-MONITOR',
        'LIC-DIGITAL-SIGNAGE',
        'LIC-TOUCHLESS',
        'LIC-MENU-RECIPE',
        'LIC-CUSTOMIZED-GUI',
        'LIC-WORKFLOW',
    ];

    /** @var array<int, string> */
    private const ACCESSORI_ACQUA = ['559.0748.406', '559.0748.402', '559.0748.405'];

    /**
     * Le varianti base, con il nome esatto del listino: e' quello che il
     * cliente legge sul preventivo e quello che si ordina.
     *
     * I modelli IMI sono righe separate e non una variante della base: hanno
     * si' lo stesso codice articolo (518.0651.007/.008), ma un prezzo diverso
     * (+1.930 €) E un'unita' di raffreddamento diversa — solo la 2 x UT12 FM
     * CM 2OM, mentre la base ammette Twin o 1OM. Due prezzi e due liste di
     * accessori ammessi non stanno su una riga sola. Il listino le presenta
     * con lo stesso nome ("Mytico Vario 2G S3 H1 S1" per entrambe): la sigla
     * IMI in coda e' l'unico modo di distinguerle in un elenco, ed e' la
     * stessa abbreviazione che il listino definisce a pagina 4.
     *
     * @var array<int, array{sku: string, name: string, famiglia: string, description: string, price: float|int, slots: array<string, array<int, string>>}>
     */
    private const MACCHINE = [
        [
            'sku' => 'MYTICO-DUE-2G-S3-H1-S1',
            'name' => 'Mytico Due 2G S3 H1 S1',
            'famiglia' => 'Mytico Due',
            'description' => '2 moduli caffè combinati con modulo barista per erogazione separata di acqua calda e vapore',
            'price' => 20605,
            'slots' => [
                // Niente cooling_unit: la Due non ha sistema latte, e infatti
                // nella sua pagina non c'e' nessuna unita' di raffreddamento.
                'grinder' => ['MYTICO-DUE-OPT-3G', 'MYTICO-DUE-OPT-4G', 'MYTICO-OPT-HOPPERS'],
                'steam' => ['MYTICO-OPT-S3-DX'],
                'addon' => ['MYTICO-OPT-GROUNDS', 'MYTICO-OPT-REARLIGHT', 'MYTICO-OPT-CSI'],
                'color' => ['MYTICO-OPT-RAL'],
            ],
        ],
        [
            'sku' => 'MYTICO-VARIO-2G-S3-H1-S1',
            'name' => 'Mytico Vario 2G S3 H1 S1',
            'famiglia' => 'Mytico Vario',
            'description' => '518.0651.007 - 2 moduli caffè con FoamMaster e modulo barista per erogazione separata di acqua calda e vapore (unità di raffreddamento Franke necessaria)',
            'price' => 26965,
            'slots' => [
                'cooling_unit' => ['MYTICO-CU-UT12-TWIN-2OM', 'MYTICO-CU-UT12-1OM'],
                'grinder' => ['MYTICO-VARIO-OPT-3G', 'MYTICO-VARIO-OPT-4G', 'MYTICO-OPT-HOPPERS'],
                'powder' => ['MYTICO-OPT-DP'],
                'steam' => ['MYTICO-OPT-S3-DX'],
                'addon' => ['MYTICO-OPT-CUPTRAY', 'MYTICO-OPT-GROUNDS', 'MYTICO-OPT-REARLIGHT', 'MYTICO-OPT-CSI'],
                'color' => ['MYTICO-OPT-RAL'],
            ],
        ],
        [
            'sku' => 'MYTICO-VARIO-2G-S3-H1-S1-IMI',
            'name' => 'Mytico Vario 2G S3 H1 S1 IMI',
            'famiglia' => 'Mytico Vario',
            'description' => '518.0651.007 - 2 moduli caffè con FoamMaster e modulo barista per erogazione separata di acqua calda e vapore. IMI per l\'uso di 2 tipi di latte completamente separati per modulo caffè (unità di raffreddamento Franke necessaria)',
            'price' => 28895,
            'slots' => [
                'cooling_unit' => ['MYTICO-CU-UT12-2OM'],
                'grinder' => ['MYTICO-VARIO-OPT-3G', 'MYTICO-VARIO-OPT-4G', 'MYTICO-OPT-HOPPERS'],
                'powder' => ['MYTICO-OPT-DP'],
                'steam' => ['MYTICO-OPT-S3-DX'],
                'addon' => ['MYTICO-OPT-CUPTRAY', 'MYTICO-OPT-GROUNDS', 'MYTICO-OPT-REARLIGHT', 'MYTICO-OPT-CSI'],
                'color' => ['MYTICO-OPT-RAL'],
            ],
        ],
        [
            'sku' => 'MYTICO-VARIO-2G-PF-S3-PF',
            'name' => 'Mytico Vario 2G PF S3 PF',
            'famiglia' => 'Mytico Vario PrecisionFoam',
            'description' => '518.0651.008 - 2 moduli caffè con FoamMaster e modulo barista per erogazione separata di latte/schiuma di latte e vapore (unità di raffreddamento Franke necessaria)',
            'price' => 28200,
            'slots' => [
                'cooling_unit' => ['MYTICO-CU-UT12-TWIN-2OM', 'MYTICO-CU-UT12-1OM'],
                'grinder' => ['MYTICO-VARIO-OPT-3G', 'MYTICO-VARIO-OPT-4G', 'MYTICO-OPT-HOPPERS'],
                'powder' => ['MYTICO-OPT-DP'],
                // Niente slot steam: l'unica voce vapore della pagina PF e'
                // "Hot water spout (center)", e nel listino al posto del
                // prezzo c'e' un trattino. Vedi NOTA_SENZA_PREZZO.
                'addon' => ['MYTICO-OPT-CUPTRAY', 'MYTICO-OPT-GROUNDS', 'MYTICO-OPT-REARLIGHT', 'MYTICO-OPT-CSI'],
                'color' => ['MYTICO-OPT-RAL'],
            ],
        ],
        [
            'sku' => 'MYTICO-VARIO-2G-PF-S3-PF-IMI',
            'name' => 'Mytico Vario 2G PF S3 PF IMI',
            'famiglia' => 'Mytico Vario PrecisionFoam',
            'description' => '518.0651.008 - 2 moduli caffè con FoamMaster e modulo barista per erogazione separata di latte/schiuma di latte e vapore. IMI per l\'uso di 2 tipi di latte completamente separati per modulo caffè (unità di raffreddamento Franke necessaria)',
            'price' => 30130,
            'slots' => [
                'cooling_unit' => ['MYTICO-CU-UT12-2OM'],
                'grinder' => ['MYTICO-VARIO-OPT-3G', 'MYTICO-VARIO-OPT-4G', 'MYTICO-OPT-HOPPERS'],
                'powder' => ['MYTICO-OPT-DP'],
                'addon' => ['MYTICO-OPT-CUPTRAY', 'MYTICO-OPT-GROUNDS', 'MYTICO-OPT-REARLIGHT', 'MYTICO-OPT-CSI'],
                'color' => ['MYTICO-OPT-RAL'],
            ],
        ],
    ];

    /**
     * L'unica riga del listino che resta fuori, e il motivo.
     *
     * "Hot water spout (center) — Instead of S3 steam wand (center)" sulla
     * Mytico Vario PrecisionFoam ha un trattino al posto del prezzo. Un
     * prodotto senza prezzo a catalogo non e' neutro: ConfigureMachineAction
     * crea la riga di preventivo con `getCurrentPrice()?->price ?? 0`, quindi
     * la voce finirebbe sul preventivo a 0,00 €, cioe' "in omaggio", scritto
     * nero su bianco al cliente. E non sappiamo se quel trattino voglia dire
     * "senza sovrapprezzo" o "prezzo su richiesta". Meglio non averla che
     * averla sbagliata: quando Franke risponde, si aggiunge dal pannello in
     * trenta secondi.
     */
    private const NOTA_SENZA_PREZZO = 'Hot water spout (center) sulla Mytico Vario PrecisionFoam: nel listino non ha prezzo (trattino). Non importata — da chiedere a Franke.';

    /** @var array<string, int> */
    private array $conteggi = [];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('DRY RUN — non viene scritto niente.');
        }

        $this->line('');
        $this->info('Listino Franke Mytico — GLOBAL RRP EUR 2026 V1.0 (valido dal 01.01.2026)');
        $this->line('');

        $brandId = $this->brandFranke();

        if ($brandId === null) {
            $this->error('Il marchio "Franke" non esiste a catalogo: non posso collegarci i prodotti.');

            return self::FAILURE;
        }

        $mancanti = $this->licenzeMancanti();

        if ($mancanti !== []) {
            $this->error('Mancano a catalogo articoli che questo listino riusa invece di ricreare: '.implode(', ', $mancanti));
            $this->line('Sono le licenze FrankeCloud e il kit IoT del listino Classic A Line. Vanno importati prima.');

            return self::FAILURE;
        }

        $categorie = $this->sincronizzaCategorie($dryRun);
        $famiglie = $this->sincronizzaFamiglie($dryRun);
        $prodotti = $this->sincronizzaOpzioni($dryRun, $brandId, $categorie);
        $prodotti = $this->sincronizzaMacchine($dryRun, $brandId, $categorie, $famiglie, $prodotti);
        $this->sincronizzaSlot($dryRun, $prodotti);
        $this->sincronizzaListino($dryRun);

        $this->riepilogo($dryRun);

        return self::SUCCESS;
    }

    private function brandFranke(): ?string
    {
        /** @var object{id: string}|null $brand */
        $brand = Brand::query()->where('name', 'Franke')->first();

        return $brand?->id;
    }

    /**
     * @return array<int, string>
     */
    private function licenzeMancanti(): array
    {
        $presenti = Product::withoutGlobalScopes()
            ->whereIn('sku', self::LICENZE_ESISTENTI)
            ->pluck('sku')
            ->all();

        return array_values(array_diff(self::LICENZE_ESISTENTI, $presenti));
    }

    /**
     * @return array<string, string|null> nome categoria => id
     */
    private function sincronizzaCategorie(bool $dryRun): array
    {
        $this->comment('Categorie');
        $out = [];

        foreach ([self::CATEGORIA_MACCHINE, self::CATEGORIA_OPZIONI, self::CATEGORIA_ACCESSORI] as $nome) {
            $categoria = Category::withoutGlobalScopes()->where('name', $nome)->first();

            if ($categoria) {
                $this->line("  = {$nome} (già presente)");
                $out[$nome] = $categoria->id;

                continue;
            }

            $this->line("  + {$nome}");
            $this->conta('categorie');

            // tenant_id null: catalogo condiviso con tutti i partner, come le
            // categorie "NEW A Line".
            $out[$nome] = $dryRun ? null : Category::create(['tenant_id' => null, 'name' => $nome])->id;
        }

        $this->line('');

        return $out;
    }

    /**
     * @return array<string, string|null> nome famiglia => id
     */
    private function sincronizzaFamiglie(bool $dryRun): array
    {
        $this->comment('Famiglie');
        $out = [];

        foreach (self::FAMIGLIE as $nome) {
            $famiglia = ProductFamily::withoutGlobalScopes()->where('name', $nome)->first();

            if ($famiglia) {
                $this->line("  = {$nome} (già presente)");
                $out[$nome] = $famiglia->id;

                continue;
            }

            $this->line("  + {$nome}");
            $this->conta('famiglie');

            $out[$nome] = $dryRun ? null : ProductFamily::create(['tenant_id' => null, 'name' => $nome])->id;
        }

        $this->line('');

        return $out;
    }

    /**
     * @param  array<string, string|null>  $categorie
     * @return array<string, string> sku => id
     */
    private function sincronizzaOpzioni(bool $dryRun, string $brandId, array $categorie): array
    {
        $this->comment('Opzioni, unità di raffreddamento e accessori');
        $prodotti = [];

        foreach (self::OPZIONI as $riga) {
            $id = $this->sincronizzaProdotto($dryRun, [
                'sku' => $riga['sku'],
                'name' => $riga['name'],
                'description' => $riga['description'],
                'type' => Product::TYPE_OPTION,
                'brand_id' => $brandId,
                'category_id' => $categorie[$riga['categoria']] ?? null,
                'product_family_id' => null,
            ], (float) $riga['price']);

            if ($id !== null) {
                $prodotti[$riga['sku']] = $id;
            }
        }

        $this->line('');

        return $prodotti;
    }

    /**
     * @param  array<string, string|null>  $categorie
     * @param  array<string, string|null>  $famiglie
     * @param  array<string, string>  $prodotti
     * @return array<string, string> sku => id
     */
    private function sincronizzaMacchine(bool $dryRun, string $brandId, array $categorie, array $famiglie, array $prodotti): array
    {
        $this->comment('Varianti base');

        foreach (self::MACCHINE as $riga) {
            $id = $this->sincronizzaProdotto($dryRun, [
                'sku' => $riga['sku'],
                'name' => $riga['name'],
                'description' => $riga['description'],
                'type' => Product::TYPE_MACHINE,
                'brand_id' => $brandId,
                'category_id' => $categorie[self::CATEGORIA_MACCHINE] ?? null,
                'product_family_id' => $famiglie[$riga['famiglia']] ?? null,
            ], (float) $riga['price']);

            if ($id !== null) {
                $prodotti[$riga['sku']] = $id;
            }
        }

        $this->line('');

        return $prodotti;
    }

    /**
     * Crea il prodotto se lo sku non c'e' e gli attacca il prezzo 2026 se non
     * ce l'ha gia'. Un prodotto che esiste non viene toccato: se qualcuno in
     * ufficio ha corretto a mano un nome o una descrizione, rilanciare questo
     * comando non deve cancellargli il lavoro.
     *
     * @param  array{sku: string, name: string, description: string, type: string, brand_id: string, category_id: string|null, product_family_id: string|null}  $attributi
     * @return string|null id del prodotto (null in dry-run se non esiste ancora)
     */
    private function sincronizzaProdotto(bool $dryRun, array $attributi, float $prezzo): ?string
    {
        $prezzoFormattato = number_format($prezzo, 2, ',', '.');
        $product = Product::withoutGlobalScopes()->where('sku', $attributi['sku'])->first();

        if (! $product) {
            $this->line("  + {$attributi['sku']} — {$attributi['name']} — {$prezzoFormattato} €");
            $this->conta('prodotti');
            $this->conta('prezzi');

            if ($dryRun) {
                return null;
            }

            $product = Product::create([
                // tenant_id null: il catalogo Franke e' condiviso fra tutti i
                // partner (vedi SharedAcrossTenants), non e' roba di un
                // tenant solo.
                'tenant_id' => null,
                'source' => Product::SOURCE_FRANKE,
                ...$attributi,
            ]);

            $this->creaPrezzo($product->id, $prezzo);

            return $product->id;
        }

        $this->line("  = {$attributi['sku']} — {$attributi['name']} (già presente)");

        // Il prezzo si riconosce dalla data di inizio validita', non dal
        // valore: se il 2026 c'e' gia' con un altro importo e' perche'
        // qualcuno l'ha corretto a mano, e non tocca a un import sovrascriverlo.
        $haPrezzo2026 = $product->prices()->whereDate('valid_from', self::VALIDO_DA)->exists();

        if (! $haPrezzo2026) {
            $this->line("    + prezzo 2026: {$prezzoFormattato} €");
            $this->conta('prezzi');

            if (! $dryRun) {
                $this->creaPrezzo($product->id, $prezzo);
            }
        }

        return $product->id;
    }

    private function creaPrezzo(string $productId, float $prezzo): void
    {
        ProductPrice::create([
            'product_id' => $productId,
            'price' => $prezzo,
            'valid_from' => self::VALIDO_DA,
            'valid_to' => self::VALIDO_A,
        ]);
    }

    /**
     * @param  array<string, string>  $prodotti
     */
    private function sincronizzaSlot(bool $dryRun, array $prodotti): void
    {
        $this->comment('Slot di configurazione');

        foreach (self::MACCHINE as $macchina) {
            $this->line("  {$macchina['name']}");

            $machineId = $prodotti[$macchina['sku']] ?? null;

            // Lo slot delle licenze e' uguale su tutte e cinque: le pagine
            // "Mytico accounting systems" e "FrankeCloud" valgono per l'intera
            // linea, non per un modello.
            $slots = $macchina['slots'];
            $slots['addon'] = [...$slots['addon'], ...self::ACCESSORI_ACQUA];
            $slots['license'] = self::LICENZE_ESISTENTI;

            foreach (self::SLOT as $slotName => $meta) {
                if (! isset($slots[$slotName])) {
                    continue;
                }

                $slotId = $this->sincronizzaSlotSingolo($dryRun, $machineId, $slotName, $meta);
                $this->sincronizzaRigheSlot($dryRun, $slotId, $slots[$slotName], $prodotti);
            }
        }

        $this->line('');
    }

    /**
     * @param  array{label: string, min: int, max: int|null, required: bool, sort: int}  $meta
     */
    private function sincronizzaSlotSingolo(bool $dryRun, ?string $machineId, string $slotName, array $meta): ?string
    {
        $slot = $machineId === null
            ? null
            : ProductOptionSlot::query()->where('product_id', $machineId)->where('slot_name', $slotName)->first();

        if ($slot) {
            return $slot->id;
        }

        $obbligatorio = $meta['required'] ? ' [obbligatorio]' : '';
        $this->line("    + slot {$slotName}{$obbligatorio}");
        $this->conta('slot');

        if ($dryRun || $machineId === null) {
            return null;
        }

        return ProductOptionSlot::create([
            'product_id' => $machineId,
            'slot_name' => $slotName,
            'label' => $meta['label'],
            'min_qty' => $meta['min'],
            'max_qty' => $meta['max'],
            'required' => $meta['required'],
            'sort_order' => $meta['sort'],
        ])->id;
    }

    /**
     * @param  array<int, string>  $skus
     * @param  array<string, string>  $prodotti
     */
    private function sincronizzaRigheSlot(bool $dryRun, ?string $slotId, array $skus, array $prodotti): void
    {
        $esistenti = Product::withoutGlobalScopes()->whereIn('sku', $skus)->pluck('id', 'sku')->all();
        $ordine = 0;

        foreach ($skus as $sku) {
            $ordine += 10;
            $componentId = $prodotti[$sku] ?? $esistenti[$sku] ?? null;

            if ($slotId !== null && $componentId !== null) {
                $gia = ProductOptionSlotItem::query()
                    ->where('slot_id', $slotId)
                    ->where('component_product_id', $componentId)
                    ->exists();

                if ($gia) {
                    continue;
                }
            }

            $this->line("      + {$sku}");
            $this->conta('righe_slot');

            if ($dryRun || $slotId === null || $componentId === null) {
                continue;
            }

            ProductOptionSlotItem::create([
                'slot_id' => $slotId,
                'component_product_id' => $componentId,
                'sort_order' => $ordine,
            ]);
        }
    }

    private function sincronizzaListino(bool $dryRun): void
    {
        $this->comment('Listino');

        $pdf = $this->argument('pdf');
        $disk = Storage::disk('public');

        if (is_string($pdf) && $pdf !== '') {
            if (! is_file($pdf)) {
                $this->error("  Il PDF indicato non esiste: {$pdf}");
            } elseif ($disk->exists(self::LISTINO_FILE)) {
                $this->line('  = PDF già archiviato in '.self::LISTINO_FILE);
            } else {
                $this->line('  + PDF archiviato in '.self::LISTINO_FILE);
                $this->conta('pdf');

                if (! $dryRun) {
                    $contenuto = file_get_contents($pdf);

                    if ($contenuto !== false) {
                        $disk->put(self::LISTINO_FILE, $contenuto);
                    }
                }
            }
        } elseif (! $disk->exists(self::LISTINO_FILE)) {
            // Non e' un errore bloccante: la riga di listino serve comunque
            // (e' l'indice di cosa e' in vigore), il PDF si puo' caricare
            // dopo dal pannello Listini.
            $this->warn('  Nessun PDF passato e nessuno in archivio: la riga di listino punterà a un file mancante.');
            $this->warn('  Rilancia passando il percorso del PDF, oppure caricalo dal pannello Listini.');
        }

        $listino = PriceList::withoutGlobalScopes()->where('name', self::LISTINO_NOME)->first();

        if ($listino) {
            $this->line('  = '.self::LISTINO_NOME.' (già presente)');

            return;
        }

        $this->line('  + '.self::LISTINO_NOME);
        $this->conta('listini');

        if ($dryRun) {
            return;
        }

        PriceList::create([
            // tenant_id null come gli altri listini Franke: li vedono tutti i
            // partner, non solo il tenant master.
            'tenant_id' => null,
            'supplier_id' => Supplier::query()->where('name', 'Franke')->value('id'),
            'category' => 'listino',
            'name' => self::LISTINO_NOME,
            'valid_from' => self::VALIDO_DA,
            'valid_to' => self::VALIDO_A,
            'file_path' => self::LISTINO_FILE,
        ]);
    }

    private function conta(string $chiave): void
    {
        $this->conteggi[$chiave] = ($this->conteggi[$chiave] ?? 0) + 1;
    }

    private function riepilogo(bool $dryRun): void
    {
        $this->line('');
        $this->comment($dryRun ? 'Da creare' : 'Creato');

        $etichette = [
            'categorie' => 'Categorie',
            'famiglie' => 'Famiglie',
            'prodotti' => 'Prodotti',
            'prezzi' => 'Prezzi 2026',
            'slot' => 'Slot',
            'righe_slot' => 'Opzioni negli slot',
            'listini' => 'Righe di listino',
            'pdf' => 'PDF archiviati',
        ];

        foreach ($etichette as $chiave => $etichetta) {
            $this->line(sprintf('  %-20s %d', $etichetta, $this->conteggi[$chiave] ?? 0));
        }

        $this->line('');
        $this->warn('Resta fuori: '.self::NOTA_SENZA_PREZZO);
        $this->line('');
    }
}
