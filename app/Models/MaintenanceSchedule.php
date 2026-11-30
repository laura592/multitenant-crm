<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LogsAuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaintenanceSchedule extends Model
{
    use BelongsToTenant, HasUuids, LogsAuditTrail;

    public const TYPE_MANUTENZIONE = 'manutenzione';

    public const TYPE_LAVAGGIO = 'lavaggio';

    public const STATUS_ATTIVO = 'attivo';

    public const STATUS_CHIUSO = 'chiuso';

    public const BEVERAGE_BIRRA = 'birra';

    public const BEVERAGE_ACQUA = 'acqua';

    public const BEVERAGE_VINO = 'vino';

    public const BEVERAGE_BIBITE = 'bibite';

    public const BEVERAGE_SELZ = 'selz';

    public const BEVERAGE_SPRITZ = 'spritz';

    /**
     * Cadenza standard per tipo di impianto, usata come default sul form e
     * dalla bulk action di correzione in MaintenanceScheduleResource. Vino,
     * bibite e selz sono di norma "a chiamata" (nessuna cadenza fissa),
     * quindi non compaiono qui.
     */
    public const STANDARD_FREQUENCY_DAYS = [
        self::BEVERAGE_BIRRA => 30,
    ];

    /**
     * Gli impianti per cui un piano senza cadenza e' un piano incompleto, non
     * un piano "a chiamata" (30/11/2026).
     *
     * Non e' la stessa cosa di STANDARD_FREQUENCY_DAYS: l'acqua sta qui ma
     * non la' perche' una cadenza DEVE averla — e' una sanificazione, la
     * salta nessuno — ma non esiste un valore standard da proporre (sui venti
     * piani acqua a sistema si trovano 60, 120 e 360 giorni, deciso locale
     * per locale). Quindi va chiesta a una persona, non indovinata.
     *
     * Vino, bibite, selz e spritz restano fuori: li' il lavaggio e' davvero a
     * chiamata (vedi docs/regole-di-business.md §4), e segnalarli vorrebbe
     * dire mettere in elenco decine di piani corretti, con dentro nascosti
     * quelli che un problema ce l'hanno davvero.
     */
    public const BEVANDE_CON_CADENZA = [
        self::BEVERAGE_ACQUA,
        self::BEVERAGE_BIRRA,
    ];

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'type',
        'status',
        'machine_unit_id',
        'beverage_type',
        'lines_count',
        'frequency',
        'frequency_days',
        'filter_validity_days',
        'last_service_report_id',
        'last_lavaggio_id',
        'last_filter_change_id',
        'next_due_date',
        'in_pausa',
        'in_pausa_fino_al',
        'pausa_motivo',
        'notes',
    ];

    protected $casts = [
        'next_due_date' => 'date',
        'in_pausa' => 'boolean',
        'in_pausa_fino_al' => 'date',
    ];

    protected const FREQUENCY_MONTHS = [
        'mensile' => 1,
        'trimestrale' => 3,
        'semestrale' => 6,
        'annuale' => 12,
    ];

    /**
     * Quanti mesi dura la frequenza di una manutenzione, null se il piano non
     * ne dichiara una. Null non vuol dire "un mese": vuol dire che la
     * prossima scadenza non si puo' calcolare (vedi markServiced()).
     */
    public static function mesiDellaFrequenza(?string $frequenza): ?int
    {
        return $frequenza === null ? null : (self::FREQUENCY_MONTHS[$frequenza] ?? null);
    }

    protected static function booted(): void
    {
        /**
         * Quando la cadenza arriva su un piano che non ce l'aveva, la
         * prossima scadenza si calcola subito (30/11/2026).
         *
         * Finora next_due_date la scriveva solo il salvataggio di un
         * lavaggio o di un rapportino (vedi Lavaggio::booted() e
         * ServiceReport::syncMaintenanceSchedule()): mettere la cadenza su un
         * piano che ne era rimasto senza non ricalcolava niente, e il piano
         * restava fuori dal digest del lunedi' fino al lavaggio successivo —
         * cioe' per tutto il tempo in cui era in ritardo, che e' esattamente
         * quando serviva vederlo. Succedeva anche ai piani creati da codice
         * con la cadenza ereditata (impianti:dividi) e alla bulk action
         * "Applica cadenza standard", che per questo si ricalcolava a mano.
         *
         * Solo quando la data e' VUOTA: "ultimo lavaggio + cadenza" e' la
         * regola, ma l'ufficio puo' aver fissato la prossima sanificazione in
         * un altro giorno (il cliente chiude, il tecnico passa prima), e
         * sovrascrivere quella data manderebbe il giro il giorno sbagliato —
         * su manutenzioni e lavaggi che si fatturano non e' un dettaglio.
         */
        static::saved(function (self $piano) {
            if ($piano->next_due_date !== null || ! $piano->wasChanged(['frequency', 'frequency_days'])) {
                return;
            }

            // L'update dentro i due metodi rientra qui, ma al secondo giro
            // frequency/frequency_days non risultano cambiate: si ferma.
            if ($piano->type === self::TYPE_LAVAGGIO) {
                $piano->recalculateLavaggioNextDue();

                return;
            }

            $piano->recalculateFromServiceReports();
        });
    }

    /**
     * In pausa per la stagione: il piano resta attivo e tiene la sua storia,
     * ma non scade e non entra nei promemoria (24/09/2026).
     *
     * Senza data la pausa dura finche' qualcuno non riapre; con una data il
     * piano riprende da solo quel giorno, senza che nessuno se ne ricordi a
     * marzo.
     */
    public function inPausa(): bool
    {
        if (! $this->in_pausa) {
            return false;
        }

        return $this->in_pausa_fino_al === null || $this->in_pausa_fino_al->isFuture();
    }

    /**
     * La cadenza di questo piano manca, invece di non servire (30/11/2026).
     *
     * Su un impianto vino o selz "nessuna cadenza" e' una decisione: si lava
     * quando chiama il cliente. Su acqua e birra e' un buco, e il piano non
     * potra' mai scadere ne' comparire in un promemoria. Il gemello in SQL
     * di questa domanda sta in Controlli\PianiSenzaCadenza, che conta e
     * filtra i piani in corso: qui si guarda un record solo, pausa o non
     * pausa, perche' l'etichetta deve dire la verita' anche su un piano
     * chiuso per la stagione.
     */
    public function cadenzaMancante(): bool
    {
        if ($this->type === self::TYPE_MANUTENZIONE) {
            return $this->frequency === null;
        }

        return $this->frequency_days === null
            && in_array($this->beverage_type, self::BEVANDE_CON_CADENZA, true);
    }

    /** I piani che oggi valgono: attivi e non in pausa. */
    public function scopeInCorso(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ATTIVO)
            ->where(fn (Builder $q) => $q->where('in_pausa', false)
                ->orWhereNotNull('in_pausa_fino_al')->whereDate('in_pausa_fino_al', '<=', now()));
    }

    /**
     * Mette in pausa: la chiusura di fine stagione non deve lasciare il
     * piano a scadere tutto l'inverno.
     */
    public function mettiInPausa(?\DateTimeInterface $finoAl = null, ?string $motivo = null): void
    {
        $this->update([
            'in_pausa' => true,
            'in_pausa_fino_al' => $finoAl,
            'pausa_motivo' => $motivo,
        ]);
    }

    public function riprendi(): void
    {
        $this->update(['in_pausa' => false, 'in_pausa_fino_al' => null, 'pausa_motivo' => null]);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function machineUnit(): BelongsTo
    {
        return $this->belongsTo(MachineUnit::class);
    }

    public function lastServiceReport(): BelongsTo
    {
        return $this->belongsTo(ServiceReport::class, 'last_service_report_id');
    }

    /**
     * Rapportini per la stessa macchina/cliente di questo piano - stesso
     * criterio di recalculateFromServiceReports(), qui solo per la vista di
     * sola lettura "Interventi" dei piani di manutenzione (vedi
     * InterventiRelationManager). Senza machine_unit_id non si puo' sapere
     * quali rapportini del cliente riguardino questa macchina: meglio
     * restare vuoti che mostrare l'intero storico del cliente come se fosse
     * di questo piano.
     */
    public function serviceReports(): HasMany
    {
        return $this->hasMany(ServiceReport::class, 'customer_id', 'customer_id')
            ->when(
                $this->machine_unit_id,
                fn ($query) => $query->where('machine_unit_id', $this->machine_unit_id),
                fn ($query) => $query->whereRaw('1 = 0'),
            );
    }

    public function lastLavaggio(): BelongsTo
    {
        return $this->belongsTo(Lavaggio::class, 'last_lavaggio_id');
    }

    public function lastFilterChange(): BelongsTo
    {
        return $this->belongsTo(Lavaggio::class, 'last_filter_change_id');
    }

    public function lavaggi(): HasMany
    {
        return $this->hasMany(Lavaggio::class);
    }

    /**
     * Da chiamare quando si chiude un ServiceReport di manutenzione collegato
     * a questo piano (docs/architecture.md §13.1).
     */
    public function markServiced(ServiceReport $report): void
    {
        $update = ['last_service_report_id' => $report->id];
        $months = self::mesiDellaFrequenza($this->frequency);

        // Senza frequenza dichiarata la scadenza non si scrive (30/11/2026).
        // Prima si ripiegava su "un mese", cioe' su una cadenza che nessuno
        // aveva deciso: e una data su un piano di manutenzione fa partire il
        // giro di un tecnico e una riga da fatturare. Il piano resta senza
        // data e lo segnala il controllo "piani senza cadenza"; l'ultimo
        // intervento invece si registra sempre, perche' e' un fatto.
        if ($months !== null) {
            $update['next_due_date'] = $report->intervention_date->copy()->addMonths($months);
        }

        $this->update($update);
    }

    /**
     * ServiceReport non ha un maintenance_schedule_id esplicito (a differenza di
     * Lavaggio): il collegamento e' inferito da customer_id+machine_unit_id, per
     * non richiedere al tecnico una selezione manuale extra su ogni rapportino di
     * manutenzione. Va richiamata ad ogni salvataggio/cancellazione di un
     * ServiceReport per quella macchina (vedi ServiceReport::syncMaintenanceSchedule()),
     * usando il MAX per data intervento tra tutti i rapportini collegati — stessa
     * logica di recalculateLavaggioNextDue(), per restare corretta anche
     * modificando/cancellando rapportini storici.
     */
    public function recalculateFromServiceReports(): void
    {
        if ($this->type !== self::TYPE_MANUTENZIONE || ! $this->machine_unit_id) {
            return;
        }

        $last = ServiceReport::query()
            ->where('customer_id', $this->customer_id)
            ->where('machine_unit_id', $this->machine_unit_id)
            ->where('intervention_type', ServiceReport::TYPE_MANUTENZIONE_ORDINARIA)
            ->whereIn('status', ServiceReport::CLOSED_STATUSES)
            ->orderByDesc('intervention_date')
            ->first();

        if ($last) {
            $this->markServiced($last);
        }
    }

    /**
     * Ricalcola la scadenza di un piano di tipo lavaggio dall'ultimo lavaggio
     * registrato (per data, non per data di inserimento). Usa il MAX tra
     * tutti i lavaggi collegati, non solo quello appena salvato, per restare
     * corretta anche modificando/cancellando lavaggi storici (era la stessa
     * logica prima su Customer::recalculateLavaggioNextDue()).
     */
    public function recalculateLavaggioNextDue(): void
    {
        $last = $this->lavaggi()->orderByDesc('data')->first();

        if (! $last) {
            return;
        }

        // "Ultimo lavaggio" va aggiornato sempre, anche sui piani "a
        // chiamata" (senza frequency_days/filtro): solo la prossima scadenza
        // automatica non ha senso senza una cadenza fissa.
        $update = [
            'last_lavaggio_id' => $last->id,
            // Stessa formula per tutti i beverage_type, acqua inclusa:
            // ultimo lavaggio + cadenza in giorni impostata sul piano. Prima
            // l'acqua usava una regola diversa (sanificazione ogni 4 mesi
            // dall'ultimo CAMBIO FILTRO, non dall'ultimo lavaggio) che senza
            // un lavaggio marcato "filtro sostituito" lasciava next_due_date
            // sempre null, anche a fronte di una data messa a mano.
            'next_due_date' => $this->frequency_days ? $last->data->copy()->addDays($this->frequency_days) : null,
        ];

        if ($this->beverage_type === self::BEVERAGE_ACQUA) {
            // last_filter_change_id resta tracciato solo come informazione
            // (vedi "Ultima sostituzione filtro" in UI), non guida piu' la
            // scadenza.
            $update['last_filter_change_id'] = $this->lavaggi()->where('filtro_sostituito', true)->orderByDesc('data')->first()?->id;
        }

        $this->update($update);
    }
}
