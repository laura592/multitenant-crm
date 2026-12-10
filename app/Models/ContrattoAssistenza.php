<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LogsAuditTrail;
use App\Support\Assistenza\ContrattoAssistenza as Tariffa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Un contratto di assistenza firmato e rientrato.
 *
 * Non e' la stessa cosa di App\Support\Assistenza\ContrattoAssistenza, che
 * calcola i canoni e sa quanto vale un contratto su una riga di preventivo:
 * quello e' il listino, questo e' la carta firmata. Dove servono tutti e due
 * il calcolatore si importa come `Tariffa`.
 *
 * Le date di rinnovo e il capolinea NON si salvano: si calcolano dalla
 * decorrenza. Una data salvata e poi non aggiornata al primo rinnovo e' il
 * modo piu' veloce per fatturare un canone a un contratto scaduto.
 */
class ContrattoAssistenza extends Model
{
    use BelongsToTenant, HasUuids, LogsAuditTrail, SoftDeletes;

    protected $table = 'contratti_assistenza';

    /** Quanti anni dura al massimo un Full-Service (art. 2 del contratto). */
    public const ANNI_MASSIMI_FULL = 5;

    /** Da quanti giorni prima della scadenza un contratto e' "in scadenza". */
    public const GIORNI_PREAVVISO = 60;

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'machine_unit_id',
        'quote_id',
        'quote_product_id',
        'descrizione',
        'tipo',
        'canone',
        'base_listino',
        'configurazione',
        'decorrenza',
        'proposta_inviata_il',
        'firmato_il',
        'doppia_firma',
        'copia_firmata_path',
        'disdetto_il',
        'disdetta_mezzo',
        'fatturato_fino_al',
        'note',
        'firmato_online_at',
        'firma_nome',
        'firma_luogo',
        'firma_path',
        'firma_clausole_path',
        'firmato_pdf_path',
        'firmato_pdf_sha256',
        'firma_ip',
        'firma_user_agent',
    ];

    /** Il link della firma: chi ce l'ha e' il cliente, come per i preventivi. */
    protected $hidden = ['public_token'];

    protected $casts = [
        'canone' => 'decimal:2',
        'base_listino' => 'decimal:2',
        'configurazione' => 'array',
        'decorrenza' => 'date',
        'proposta_inviata_il' => 'date',
        'firmato_il' => 'date',
        'doppia_firma' => 'boolean',
        'disdetto_il' => 'date',
        'fatturato_fino_al' => 'date',
        'client_first_viewed_at' => 'datetime',
        'client_last_viewed_at' => 'datetime',
        'firmato_online_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $contratto) {
            // La base di listino non si scrive a mano quando c'e' la
            // configurazione: e' la somma delle sue voci, e due numeri che
            // dicono la stessa cosa divergono al primo optional aggiunto.
            // Senza configurazione resta quello che c'e' scritto: i
            // contratti nati da una riga di preventivo portano gia' la loro
            // base da li'.
            if (filled($contratto->configurazione)) {
                // Somma attraverso voci(), che appiattisce macchina e
                // opzioni annidate: due modi di percorrere la stessa
                // struttura prima o poi contano cose diverse.
                $contratto->base_listino = round(
                    collect($contratto->voci())->sum('prezzo'), 2
                );
            }

            // Scelto il tipo, il canone segue la percentuale del contratto.
            // Resta modificabile: gli artt. 8 e 9 lo legano al listino in
            // vigore alla stipula, ma un canone concordato diverso e' una
            // cosa che si scrive, non che si ricalcola.
            if ($contratto->canone === null && $contratto->tipo !== null) {
                $contratto->canone = $contratto->canoneDi((string) $contratto->tipo);
            }
        });
    }

    /**
     * Le voci di listino su cui si calcola, in fila e pronte per la stampa.
     *
     * La configurazione e' ANNIDATA come le righe di un preventivo: ogni
     * elemento e' una macchina, e sotto di se' ha le proprie opzioni
     * (Laura, 04/12/2026: "elementi e sotto elementi"). Chi deve sommare o
     * stampare non vuole l'albero, vuole l'elenco: lo appiattisce qui, cosi'
     * il PDF e il canone non sanno nemmeno che la struttura e' cambiata.
     *
     * Regge anche la forma piatta di prima: un elemento senza `opzioni` e'
     * semplicemente una voce sola. Serve ai contratti scritti prima del
     * 04/12/2026 e a chi aggiunge una voce sciolta a mano.
     *
     * @return array<int, array{nome: string, prezzo: float, perche: string, figlia: bool}>
     */
    public function voci(): array
    {
        $fuori = [];

        foreach ($this->configurazione ?? [] as $elemento) {
            if (filled($elemento['voce'] ?? null)) {
                $fuori[] = static::voce($elemento, 'macchina', false);
            }

            foreach ($elemento['opzioni'] ?? [] as $opzione) {
                if (filled($opzione['voce'] ?? null)) {
                    $fuori[] = static::voce($opzione, 'optional', true);
                }
            }
        }

        return $fuori;
    }

    /**
     * @param  array<string, mixed>  $riga
     * @return array{nome: string, prezzo: float, perche: string, figlia: bool}
     */
    protected static function voce(array $riga, string $perDifetto, bool $figlia): array
    {
        return [
            'nome' => (string) $riga['voce'],
            'prezzo' => (float) ($riga['prezzo'] ?? 0),
            'perche' => (string) ($riga['perche'] ?? $perDifetto),
            'figlia' => $figlia,
        ];
    }

    /** Quanto costerebbe questo contratto nel tipo dato, sulla base salvata. */
    public function canoneDi(string $tipo): ?float
    {
        $base = (float) $this->base_listino;

        return $base > 0 ? round($base * Tariffa::percentuale($tipo) / 100, 2) : null;
    }

    /**
     * I due contratti possibili su questa macchina, da mettere a confronto
     * prima di scegliere. E' la domanda per cui esiste la pagina: non
     * "quanto costa il Full", ma "quanto costano tutti e due".
     *
     * @return array<string, array{tipo: string, nome: string, percentuale: float, canone: ?float}>
     */
    public function opzioni(): array
    {
        return collect(Tariffa::TIPI)
            ->map(fn (array $t, string $tipo) => [
                'tipo' => $tipo,
                'nome' => $t['nome'],
                'percentuale' => (float) $t['percentuale'],
                'canone' => $this->canoneDi($tipo),
            ])
            ->all();
    }

    /**
     * Una proposta, non ancora un contratto: nessuno l'ha firmata.
     *
     * NON si guarda il tipo. A Beppe Sello sono partite tutte e due le
     * bozze e il tipo e' vuoto finche' non sceglie; all'Albergo Al Sole e'
     * partito solo il Full, quindi il tipo si sa gia' — ma e' una proposta
     * lo stesso, e un contratto non firmato non si fattura (04/12/2026).
     *
     * La copia firmata caricata vale quanto la data: se la scansione c'e',
     * il contratto e' rientrato e manca solo la data da annotare. E' il
     * caso che lo stato chiama "firma da registrare".
     */
    public function proposta(): bool
    {
        return $this->firmato_il === null && ! $this->haCopiaFirmata();
    }

    /** La carta firmata c'e': scansionata e caricata, o firmata online. */
    public function haCopiaFirmata(): bool
    {
        return filled($this->copia_firmata_path) || filled($this->firmato_pdf_path);
    }

    public function firmatoOnline(): bool
    {
        return $this->firmato_online_at !== null;
    }

    /**
     * Fra quali contratti sceglie il cliente.
     *
     * Se il tipo e' gia' scritto la scelta e' fatta — a Kopac e' partito il
     * solo Full, com'era sulla riga del preventivo — e proporgli anche
     * l'Easy al momento di firmare vorrebbe dire rimettere in discussione
     * un prezzo gia' concordato. Altrimenti tutti e due, come nella mail.
     *
     * @return array<int, string>
     */
    public function tipiDaFirmare(): array
    {
        return filled($this->tipo) ? [(string) $this->tipo] : array_keys(Tariffa::TIPI);
    }

    /**
     * Il link personale per la firma. Nasce al primo invio e poi resta lo
     * stesso: una mail mandata di nuovo non spegne quella di prima.
     */
    public function linkFirma(): string
    {
        if (! $this->public_token) {
            $this->forceFill(['public_token' => \Illuminate\Support\Str::random(48)])->saveQuietly();
        }

        return route('client.contratto.show', ['token' => $this->public_token]);
    }

    public function registraVisita(): void
    {
        $adesso = now();

        $this->forceFill([
            'client_first_viewed_at' => $this->client_first_viewed_at ?? $adesso,
            'client_last_viewed_at' => $adesso,
            'client_view_count' => (int) $this->client_view_count + 1,
        ])->saveQuietly();
    }

    /**
     * Solo per dire di che tipo e': BelongsToTenant la definisce gia' uguale,
     * ma senza generici, e chi legge il tenant da qui — il testo della mail
     * col nome dell'azienda, i destinatari in copia — si ritrova in mano un
     * Model generico. Il trait stesso dice che la si puo' ridefinire.
     *
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<MachineUnit, $this> */
    public function machineUnit(): BelongsTo
    {
        return $this->belongsTo(MachineUnit::class);
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /** @return BelongsTo<QuoteProduct, $this> */
    public function quoteProduct(): BelongsTo
    {
        return $this->belongsTo(QuoteProduct::class);
    }

    public function nome(): string
    {
        return Tariffa::nome((string) $this->tipo);
    }

    /**
     * Quante annualita' sono gia' cominciate, la prima compresa. Il giorno
     * della decorrenza e' il primo giorno del primo anno, quindi parte da 1.
     */
    public function annoInCorso(): int
    {
        return (int) $this->decorrenza->diffInYears(now()) + 1;
    }

    /**
     * La prossima scadenza annuale: la ricorrenza della decorrenza che viene
     * dopo oggi. E' anche la data entro cui va mandata la disdetta e, se
     * nessuno la manda, il giorno da cui si fattura l'anno nuovo.
     */
    public function prossimaScadenza(): CarbonInterface
    {
        $scadenza = $this->decorrenza->copy()->addYear();

        while ($scadenza->isPast()) {
            $scadenza->addYear();
        }

        return $scadenza;
    }

    /**
     * Il capolinea: il Full muore da solo al quinto anno (art. 2), l'Easy no
     * — si rinnova finche' la macchina regge la verifica tecnica, quindi non
     * ha una fine scritta.
     */
    public function finePrevista(): ?CarbonInterface
    {
        return $this->tipo === Tariffa::FULL
            ? $this->decorrenza->copy()->addYears(self::ANNI_MASSIMI_FULL)
            : null;
    }

    public function disdetto(): bool
    {
        return $this->disdetto_il !== null;
    }

    public function esaurito(): bool
    {
        $fine = $this->finePrevista();

        return $fine !== null && $fine->isPast();
    }

    /**
     * Lo stato che si legge in elenco. Un contratto senza firma non c'e':
     * questa tabella nasce apposta per contenere solo quelli rientrati, ma
     * la data di firma puo' mancare se chi registra non l'ha sottomano, e
     * vale la pena vederlo.
     */
    public function stato(): string
    {
        return match (true) {
            $this->disdetto() => 'disdetto',
            // Prima di tutto il resto: finche' il cliente non ha scelto fra
            // Full ed Easy non c'e' un contratto di cui dire se scade.
            $this->proposta() => $this->proposta_inviata_il ? 'proposto' : 'bozza',
            $this->esaurito() => 'terminato',
            $this->firmato_il === null => 'firma da registrare',
            $this->prossimaScadenza()->isBefore(now()->addDays(self::GIORNI_PREAVVISO)) => 'in scadenza',
            default => 'attivo',
        };
    }

    /**
     * Il canone di quest'anno e' gia' stato fatturato?
     *
     * Si confronta con l'inizio dell'annualita' in corso: fatturato fino a
     * una data dentro l'anno corrente vuol dire che l'anno e' coperto.
     */
    public function daFatturare(): bool
    {
        // Una proposta non si fattura: il cliente non ha ancora scelto, e un
        // avviso "canone da fatturare" su una bozza manderebbe a chiedere
        // soldi per un contratto che non esiste.
        if ($this->disdetto() || $this->esaurito() || $this->proposta()) {
            return false;
        }

        // Un contratto che deve ancora partire non si fattura. La
        // condizione c'era solo in daFatturareQuery(), cioe' solo dove si
        // passa dal SQL: la colonna dell'elenco e il riquadro della scheda
        // chiamano daFatturare() sul singolo contratto e dicevano "da
        // fatturare" su un Easy-Service che si attiva fra un anno
        // (Milar, decorrenza 03/12/2027 — Laura, 10/12/2026).
        if ($this->decorrenza->isFuture()) {
            return false;
        }

        $inizioAnnualita = $this->prossimaScadenza()->copy()->subYear();

        return $this->fatturato_fino_al === null
            || $this->fatturato_fino_al->lt($inizioAnnualita);
    }

    /** @return Builder<static> */
    public static function daFatturareQuery(): Builder
    {
        // Il filtro fine lo fa daFatturare() riga per riga (le annualita' si
        // contano sul calendario, non con una sottrazione SQL): qui si
        // scartano solo quelli che non possono proprio esserci.
        return static::query()
            ->whereNull('disdetto_il')
            // Le proposte le scarta daFatturare() riga per riga: qui un
            // filtro sul tipo lascerebbe fuori i contratti rientrati con la
            // copia firmata ma senza la data annotata, che il canone ce
            // l'hanno eccome.
            ->where('decorrenza', '<=', Carbon::now());
    }
}
