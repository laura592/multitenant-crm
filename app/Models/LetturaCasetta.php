<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LogsAuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una lettura della casetta dell'acqua: il giro che il tecnico fa sul posto
 * (30/10/2026).
 *
 * Tre contatori -- acqua erogata, incasso, venduto -- piu' le quattro
 * operazioni del rendiconto e le foto dei display. Il rendiconto che il
 * Comune riceve non chiede i totali dei contatori ma il CONSUMO DEL PERIODO,
 * cioe' la differenza con la lettura precedente: e' quella la riga che si
 * fattura.
 *
 * Qui sta la regola che i fogli di calcolo sbagliavano: senza una lettura
 * precedente la differenza NON esiste, e restituire il contatore intero
 * significa fatturare 1.052.210 litri di acqua a un Comune. Tutti i metodi
 * di periodo tornano quindi null quando il confronto non si puo' fare, e
 * chi stampa scrive una casella vuota.
 *
 * @property-read MachineUnit|null $machineUnit
 * @property-read Customer|null $customer
 * @property-read ServiceReport|null $serviceReport
 * @property-read User|null $rilevataDa
 */
class LetturaCasetta extends Model
{
    use BelongsToTenant, HasUuids, LogsAuditTrail;

    protected $table = 'letture_casette';

    public const UNITA_M3 = 'm3';

    public const UNITA_LITRI = 'litri';

    /** @var array<string, string> */
    public const UNITA = [
        self::UNITA_M3 => 'metri cubi',
        self::UNITA_LITRI => 'litri',
    ];

    /**
     * Le quattro operazioni come le elencano i rendiconti dei Comuni (A, B,
     * C, D sui fogli), nell'ordine in cui ci sono abituati.
     *
     * @var array<string, string>
     */
    public const OPERAZIONI = [
        'controllo_pulizia' => 'Controllo e pulizia',
        'sanificazione' => 'Sanificazione',
        'ricarica_co2' => 'Ricarica CO2',
        'sostituzione_filtro' => 'Sostituzione filtro carboni attivi',
    ];

    protected $fillable = [
        'tenant_id',
        'machine_unit_id',
        'customer_id',
        'service_report_id',
        'data',
        'rilevata_da',
        'contatore_acqua',
        'incasso_totale',
        'valore_vendite',
        'controllo_pulizia',
        'sanificazione',
        'ricarica_co2',
        'sostituzione_filtro',
        'foto_contatore',
        'foto_incasso',
        'foto_vendite',
        'foto_altre',
        'note',
    ];

    protected $casts = [
        'data' => 'date',
        'contatore_acqua' => 'decimal:2',
        'incasso_totale' => 'decimal:2',
        'valore_vendite' => 'decimal:2',
        'controllo_pulizia' => 'boolean',
        'sanificazione' => 'boolean',
        'ricarica_co2' => 'boolean',
        'sostituzione_filtro' => 'boolean',
        'foto_altre' => 'array',
    ];

    /**
     * La lettura precedente, risolta una volta sola per riga. Non e' una
     * relazione Eloquent (dipende da data + created_at, non da una chiave):
     * memorizzarla qui evita di rifare la query per ogni colonna della
     * tabella, che sono quattro.
     */
    private ?self $precedenteRisolta = null;

    private bool $precedenteCercata = false;

    protected static function booted(): void
    {
        // Il Comune che ospita la casetta oggi: si copia alla creazione, cosi'
        // una lettura vecchia resta intestata a chi c'era allora.
        static::creating(function (self $lettura) {
            $lettura->rilevata_da ??= auth()->id();

            if (! $lettura->customer_id) {
                $lettura->customer_id = MachineUnit::withoutGlobalScopes()
                    ->whereKey($lettura->machine_unit_id)
                    ->value('current_customer_id');
            }
        });
    }

    public function machineUnit(): BelongsTo
    {
        return $this->belongsTo(MachineUnit::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function serviceReport(): BelongsTo
    {
        return $this->belongsTo(ServiceReport::class);
    }

    public function rilevataDa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rilevata_da');
    }

    /** Gli invii del rendiconto di questa lettura, dal piu' recente. */
    public function emails(): HasMany
    {
        return $this->hasMany(LetturaCasettaEmail::class)->latest();
    }

    /** Le letture di una casetta dalla piu' recente, l'ordine del rendiconto a rovescio. */
    public function scopeDellaCasetta(Builder $query, string $machineUnitId): Builder
    {
        return $query->where('machine_unit_id', $machineUnitId)->orderByDesc('data')->orderByDesc('created_at');
    }

    /**
     * La lettura precedente della stessa casetta. Il confronto e' su data e,
     * a pari data, su created_at: due letture lo stesso giorno sono un errore
     * di inserimento, ma se ci sono l'ordine resta quello in cui sono state
     * scritte.
     */
    public function precedente(): ?self
    {
        if ($this->precedenteCercata) {
            return $this->precedenteRisolta;
        }

        $this->precedenteCercata = true;

        if (! $this->machine_unit_id) {
            return null;
        }

        /** @var self|null $precedente */
        $precedente = $this->precedentiQuery()?->first();
        $this->precedenteRisolta = $precedente;

        return $this->precedenteRisolta;
    }

    /**
     * Le letture che vengono PRIMA di questa sulla stessa casetta, dalla piu'
     * vicina. Null se la casetta non c'e'.
     */
    private function precedentiQuery(): ?Builder
    {
        if (! $this->machine_unit_id) {
            return null;
        }

        return static::query()
            ->where('machine_unit_id', $this->machine_unit_id)
            ->whereKeyNot($this->getKey())
            ->where(function (Builder $q) {
                $q->whereDate('data', '<', $this->data)
                    ->orWhere(function (Builder $q) {
                        $q->whereDate('data', $this->data)
                            ->where('created_at', '<', $this->created_at ?? now());
                    });
            })
            ->orderByDesc('data')
            ->orderByDesc('created_at');
    }

    /**
     * L'acqua erogata dalla lettura precedente: la riga che va nel rendiconto.
     * Null se manca il confronto -- vedi la nota in testa alla classe.
     */
    public function erogato(): ?float
    {
        return $this->differenzaCon('contatore_acqua');
    }

    public function incassoPeriodo(): ?float
    {
        return $this->contatoreMensile('incasso_totale');
    }

    public function vendutoPeriodo(): ?float
    {
        return $this->contatoreMensile('valore_vendite');
    }

    /**
     * Incasso e valore vendite NON sono progressivi: la macchina li azzera
     * alla fine di ogni mese (Laura, 30/11/2026). Il contatore dell'acqua
     * invece corre sempre, e per quello vale differenzaCon().
     *
     * Quindi la prima lettura di un mese non e' una differenza: e' gia' il
     * totale di quel che la casetta ha incassato dal primo del mese a
     * quel giorno. Trattarla come le altre faceva sparire quei soldi dal
     * rendiconto. Su Casale sul Sile a novembre: 198,90 letti il 09/11,
     * poi +120,95 il 16 e +179,90 il 27. Sommando solo le differenze
     * uscivano 300,85, mentre il mese ne aveva fatti 499,75 — cioe'
     * esattamente i 198,90 del 9 che il riepilogo buttava via.
     *
     * La somma delle righe cosi' calcolate torna sempre all'ultima lettura
     * del mese, che e' il numero che il Comune si aspetta.
     */
    private function contatoreMensile(string $colonna): ?float
    {
        if ($this->{$colonna} === null) {
            return null;
        }

        /** @var self|null $precedente */
        $precedente = $this->precedentiQuery()?->whereNotNull($colonna)->first();

        // Nessuna lettura prima, o l'ultima sta in un altro mese: in mezzo
        // c'e' stato l'azzeramento, quindi il numero sul display vale per
        // intero e non si sottrae niente.
        if ($precedente === null || ! $precedente->data->isSameMonth($this->data)) {
            return round((float) $this->{$colonna}, 2);
        }

        return round((float) $this->{$colonna} - (float) $precedente->{$colonna}, 2);
    }

    /**
     * Quanto l'incasso del periodo si discosta dal venduto del periodo.
     *
     * Sono due contatori diversi della stessa macchina e in teoria dicono la
     * stessa cosa: se non coincidono (il 30/10 su Casale erano 602,35 e
     * 588,22) c'e' qualcosa da spiegare prima di mandare il rendiconto --
     * gettoni, resi, un azzeramento. Null se uno dei due periodi non si puo'
     * calcolare.
     */
    public function scarto(): ?float
    {
        $incasso = $this->incassoPeriodo();
        $venduto = $this->vendutoPeriodo();

        if ($incasso === null || $venduto === null) {
            return null;
        }

        return round($incasso - $venduto, 2);
    }

    /**
     * A quale lettura del contatore va cambiato il filtro: l'ultimo cambio
     * registrato piu' l'autonomia della casetta
     * (machine_units.filtro_ogni). Null se non si sa quando e' stato
     * cambiato l'ultima volta o se l'autonomia non e' configurata: meglio
     * nessun avviso che un avviso inventato.
     */
    public function prossimoCambioFiltro(): ?float
    {
        $autonomia = $this->machineUnit?->filtro_ogni;

        // (float) e non la verita' della variabile: il cast decimal:2 di
        // MachineUnit restituisce la STRINGA "0.00", che in PHP e' vera.
        // Con `! $autonomia` chi scriveva 0 nel campo "Cambio filtro ogni"
        // (valore ammesso dal form, ed e' il modo naturale di dire "nessuna
        // soglia") si ritrovava la casetta in rosso "da cambiare" su ogni
        // riga e una notifica persistente a ogni salvataggio.
        if ((float) $autonomia <= 0) {
            return null;
        }

        $ultimoCambio = static::query()
            ->where('machine_unit_id', $this->machine_unit_id)
            ->where('sostituzione_filtro', true)
            ->whereNotNull('contatore_acqua')
            ->whereDate('data', '<=', $this->data)
            ->orderByDesc('data')
            ->orderByDesc('created_at')
            ->value('contatore_acqua');

        if ($ultimoCambio === null) {
            return null;
        }

        return round((float) $ultimoCambio + (float) $autonomia, 2);
    }

    /** Quanta acqua manca al cambio filtro. Negativo: e' già da cambiare. */
    public function mancaAlFiltro(): ?float
    {
        $soglia = $this->prossimoCambioFiltro();

        if ($soglia === null || $this->contatore_acqua === null) {
            return null;
        }

        return round($soglia - (float) $this->contatore_acqua, 2);
    }

    public function unita(): string
    {
        $casetta = $this->machineUnit;

        return $casetta && $casetta->unita_contatore ? $casetta->unita_contatore : self::UNITA_M3;
    }

    public function unitaBreve(): string
    {
        return $this->unita() === self::UNITA_LITRI ? 'l' : 'm³';
    }

    /** Le operazioni spuntate, per il rendiconto e per la riga della tabella. */
    public function operazioniFatte(): array
    {
        return collect(self::OPERAZIONI)
            ->filter(fn (string $etichetta, string $colonna) => (bool) $this->{$colonna})
            ->values()
            ->all();
    }

    /** Quante foto porta questa lettura: zero e' il caso da notare. */
    public function quanteFoto(): int
    {
        return collect([$this->foto_contatore, $this->foto_incasso, $this->foto_vendite])
            ->filter()
            ->count() + count($this->foto_altre ?? []);
    }

    private function differenzaCon(string $colonna): ?float
    {
        if ($this->{$colonna} === null) {
            return null;
        }

        // L'ultima lettura CHE HA QUESTO NUMERO, non l'ultima e basta. Il
        // contatore e' facoltativo -- un passaggio di sola CO2, o il
        // quadrante illeggibile -- e con la lettura di mezzo in bianco il
        // periodo di quella dopo spariva: l'anteprima nel form prometteva
        // "+30,00 m³ dal 01/10" (lei salta le letture senza il dato) e il
        // rendiconto che arrivava al Comune mostrava la casella vuota. Quei
        // 30 m³ non tornavano piu', perche' la lettura successiva si
        // confronta con questa.
        $precedente = $this->precedentiQuery()?->whereNotNull($colonna)->first();

        if ($precedente === null) {
            return null;
        }

        return round((float) $this->{$colonna} - (float) $precedente->{$colonna}, 2);
    }
}
