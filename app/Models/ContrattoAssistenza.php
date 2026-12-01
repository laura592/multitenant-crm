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
        'tipo',
        'canone',
        'base_listino',
        'decorrenza',
        'firmato_il',
        'doppia_firma',
        'copia_firmata_path',
        'disdetto_il',
        'disdetta_mezzo',
        'fatturato_fino_al',
        'note',
    ];

    protected $casts = [
        'canone' => 'decimal:2',
        'base_listino' => 'decimal:2',
        'decorrenza' => 'date',
        'firmato_il' => 'date',
        'doppia_firma' => 'boolean',
        'disdetto_il' => 'date',
        'fatturato_fino_al' => 'date',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function machineUnit(): BelongsTo
    {
        return $this->belongsTo(MachineUnit::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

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
        if ($this->disdetto() || $this->esaurito()) {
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
            ->where('decorrenza', '<=', Carbon::now());
    }
}
