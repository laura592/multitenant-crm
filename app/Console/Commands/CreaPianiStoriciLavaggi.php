<?php

namespace App\Console\Commands;

use App\Models\Lavaggio;
use App\Models\MaintenanceSchedule;
use App\Models\ServiceReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Archivia i lavaggi fatturati che non hanno nessun piano a cui appoggiarsi.
 *
 * Dopo lavaggi:ripara-mancanti restano i rapportini che valgono come
 * lavaggio su clienti che un piano manutenzione non ce l'hanno proprio:
 * misurati il 23/12/2026, 174 rapportini su 93 clienti. Quei lavaggi sono
 * stati fatti e fatturati, ma nel CRM non risultano da nessuna parte, e la
 * contabilita' li vede come una discrepanza fra quello che e' uscito in
 * fattura e quello che l'archivio sa.
 *
 * Il comando crea il piano mancante, ci fa registrare il lavaggio e POI lo
 * chiude (decisione di Laura, 23/12/2026: "fai il piano e poi lo metti come
 * spento ... crea meno discrepanza"). Il passaggio per lo stato attivo non
 * e' un giro inutile: ServiceReport::syncMaintenanceSchedule() guarda solo
 * i piani attivi, quindi un piano creato gia' chiuso non raccoglierebbe
 * niente.
 *
 * PERCHE' CHIUSO E NON ATTIVO: un piano attivo senza bevanda e senza cadenza
 * non scadrebbe mai e sfuggirebbe anche al controllo "Piani senza cadenza"
 * (che guarda i soli acqua e birra), cioe' sarebbe un buco invisibile — lo
 * stesso guaio che il controllo era nato per scoprire. Chiuso, invece, e'
 * quello che e': un contenitore storico. Chi vuole seguirne uno davvero lo
 * riapre dalla scheda e gli mette bevanda e cadenza a mano, che e' una
 * decisione da prendere locale per locale (vedi PianiSenzaCadenza).
 *
 * LA BEVANDA non si inventa: si copia dal tipo dell'impianto quando c'e'
 * (machine_units.type, valorizzato su 55 macchine su 844), altrimenti resta
 * vuota. Indovinarla dal codice materiale non si puo': LAV2 e SANIFICAZIONE
 * si usano su acqua, birra e vino allo stesso modo.
 *
 * I CASI AMBIGUI restano fuori e vengono elencati: un rapportino che non
 * dice su quale impianto si e' lavorato, su un cliente che ha gia' altri
 * piani attivi, registrerebbe il lavaggio anche su quelli e ne sposterebbe
 * la scadenza. Li' il piano giusto lo sa solo chi c'era.
 *
 * Di default mostra soltanto. Scrive solo con --esegui.
 */
class CreaPianiStoriciLavaggi extends Command
{
    protected $signature = 'lavaggi:crea-piani-storici
        {--esegui : Crea davvero i piani (senza, mostra soltanto)}';

    protected $description = 'Crea i piani chiusi che mancano ai lavaggi fatturati e mai registrati';

    /** Da machine_units.type al beverage_type del piano. */
    private const TIPO_IMPIANTO_A_BEVANDA = [
        'impianto_acqua' => MaintenanceSchedule::BEVERAGE_ACQUA,
        'colonna_spina' => MaintenanceSchedule::BEVERAGE_BIRRA,
    ];

    public function handle(): int
    {
        $this->info('Cerco i lavaggi fatturati che non hanno nessun piano…');

        /** @var array<string, list<ServiceReport>> $gruppi cliente|macchina => rapportini */
        $gruppi = [];
        $ambigui = [];

        ServiceReport::query()
            ->with(['materialsUsed.material', 'customer', 'machineUnit'])
            ->whereDoesntHave('lavaggi')
            ->chunkById(200, function ($rapportini) use (&$gruppi, &$ambigui) {
                foreach ($rapportini as $report) {
                    if (! $report->countsAsLavaggio()) {
                        continue;
                    }

                    if ($this->haUnPianoAttivo($report)) {
                        continue;
                    }

                    // Senza macchina, su un cliente che ha gia' piani attivi:
                    // il sync li toccherebbe tutti. Non e' roba da comando.
                    if ($report->machine_unit_id === null && MaintenanceSchedule::query()
                        ->where('customer_id', $report->customer_id)
                        ->where('type', MaintenanceSchedule::TYPE_LAVAGGIO)
                        ->where('status', MaintenanceSchedule::STATUS_ATTIVO)
                        ->exists()
                    ) {
                        $ambigui[] = $report;

                        continue;
                    }

                    $gruppi[$report->customer_id.'|'.($report->machine_unit_id ?? '')][] = $report;
                }
            });

        $totale = collect($gruppi)->map(fn (array $r) => count($r))->sum();

        $this->newLine();
        $this->info('Piani da creare: '.count($gruppi));
        $this->line("Lavaggi che verrebbero archiviati: {$totale}");
        $this->line('Rapportini ambigui lasciati fuori: '.count($ambigui));

        if ($gruppi === []) {
            $this->newLine();
            $this->info('Niente da fare.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->table(
            ['Cliente', 'Impianto', 'Bevanda', 'Lavaggi'],
            collect($gruppi)->take(15)->map(function (array $reports) {
                $primo = $reports[0];

                return [
                    mb_substr((string) ($primo->customer?->company_name ?? $primo->customer?->last_name ?? '—'), 0, 34),
                    mb_substr((string) ($primo->machineUnit?->serial_number ?? $primo->machineUnit?->name ?? '— (non indicato)'), 0, 22),
                    $this->bevandaDa($primo) ?? '—',
                    count($reports),
                ];
            })->values()->all(),
        );
        if (count($gruppi) > 15) {
            $this->line('  … e altri '.(count($gruppi) - 15).' piani.');
        }

        if ($ambigui !== []) {
            $this->newLine();
            $this->warn('Lasciati fuori perche\' il rapportino non dice su quale impianto si e\' lavorato');
            $this->line('e il cliente ha gia\' altri piani attivi (il piano giusto va scelto a mano):');
            foreach (array_slice($ambigui, 0, 10) as $r) {
                $this->line('  · '.$r->number.'  '
                    .mb_substr((string) ($r->customer?->company_name ?? '—'), 0, 40));
            }
            if (count($ambigui) > 10) {
                $this->line('  … e altri '.(count($ambigui) - 10).'.');
            }
        }

        if (! $this->option('esegui')) {
            $this->newLine();
            $this->warn('Prova a vuoto: non ho scritto niente. Rilancia con --esegui per creare i piani.');

            return self::SUCCESS;
        }

        $prima = Lavaggio::query()->count();
        $creati = 0;

        DB::transaction(function () use ($gruppi, &$creati) {
            foreach ($gruppi as $chiave => $reports) {
                [$customerId, $machineUnitId] = explode('|', $chiave, 2);
                $primo = $reports[0];

                $piano = MaintenanceSchedule::create([
                    'tenant_id' => $primo->tenant_id,
                    'customer_id' => $customerId,
                    'machine_unit_id' => $machineUnitId !== '' ? $machineUnitId : null,
                    'type' => MaintenanceSchedule::TYPE_LAVAGGIO,
                    'beverage_type' => $this->bevandaDa($primo),
                    'status' => MaintenanceSchedule::STATUS_ATTIVO,
                    'notes' => 'Creato il '.now()->format('d/m/Y')
                        .' per archiviare lavaggi gia'."'".' fatturati che non avevano un piano. '
                        .'Chiuso subito: bevanda e cadenza non sono note, vanno messe a mano se lo si vuole seguire.',
                ]);

                foreach ($reports as $report) {
                    $report->unsetRelation('materialsUsed');
                    $report->syncMaintenanceSchedule();
                }

                // Chiuso subito: serviva solo a raccogliere lo storico.
                $piano->update(['status' => MaintenanceSchedule::STATUS_CHIUSO]);
                $creati++;
            }
        });

        $righe = Lavaggio::query()->count() - $prima;

        $this->newLine();
        $this->info("Piani creati e chiusi: {$creati}");
        $this->info("Righe di lavaggio archiviate: {$righe}");
        $this->line('Controlla i doppioni con lavaggi:pulisci-doppi.');

        return self::SUCCESS;
    }

    /** La bevanda si copia dall'impianto, se l'impianto la dichiara. */
    private function bevandaDa(ServiceReport $report): ?string
    {
        $tipo = $report->machineUnit?->type;

        return $tipo !== null ? (self::TIPO_IMPIANTO_A_BEVANDA[$tipo] ?? null) : null;
    }

    /** Stessa regola di ServiceReport::syncMaintenanceSchedule(). */
    private function haUnPianoAttivo(ServiceReport $report): bool
    {
        if ($report->maintenanceSchedules()->exists()) {
            return true;
        }

        return MaintenanceSchedule::query()
            ->where('customer_id', $report->customer_id)
            ->where('type', MaintenanceSchedule::TYPE_LAVAGGIO)
            ->where('status', MaintenanceSchedule::STATUS_ATTIVO)
            ->when(
                $report->machine_unit_id,
                fn ($query) => $query->where('machine_unit_id', $report->machine_unit_id),
            )
            ->exists();
    }
}
