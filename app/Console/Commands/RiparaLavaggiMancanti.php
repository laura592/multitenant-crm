<?php

namespace App\Console\Commands;

use App\Models\Lavaggio;
use App\Models\MaintenanceSchedule;
use App\Models\ServiceReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recupera i lavaggi che sono stati fatti e fatturati ma non sono mai
 * finiti in archivio.
 *
 * Il guasto stava in ImportEurekaServiceReports::syncDetailRows(): le righe
 * materiale venivano create DOPO il save() del rapportino, quindi l'hook
 * saved() chiamava syncMaintenanceSchedule() quando countsAsLavaggio() non
 * poteva ancora vedere nessun materiale. Tutti i rapportini riconoscibili
 * solo dal codice (LAV2, LAV2MART, LAVMART, SANIFICAZIONE) — cioe' senza
 * una parola di testo libero ne' il tipo intervento giusto — non generavano
 * niente. Misurati il 23/12/2026: 183 casi dal 2023, 29.068 EUR fatturati,
 * di cui 107 su clienti con un piano attivo, la cui scadenza e' quindi
 * rimasta ferma a una visita gia' fatta.
 *
 * La causa e' corretta nell'import; questo comando ripassa lo storico.
 * Non inventa niente: richiama la stessa syncMaintenanceSchedule() che
 * sarebbe dovuta partire allora, quindi crea righe SOLO dove un piano
 * attivo c'e' davvero. I rapportini su clienti senza piano restano fuori,
 * e vengono elencati a parte: quelli sono una decisione, non una riparazione.
 *
 * Di default mostra soltanto. Scrive solo con --esegui.
 */
class RiparaLavaggiMancanti extends Command
{
    protected $signature = 'lavaggi:ripara-mancanti
        {--esegui : Genera davvero le righe (senza, mostra soltanto)}
        {--anno= : Limita a un anno di data intervento}';

    protected $description = 'Rigenera i lavaggi dei rapportini che li fatturano senza averli mai registrati';

    public function handle(): int
    {
        $anno = $this->option('anno') ? (int) $this->option('anno') : null;

        $this->info('Cerco i rapportini che valgono come lavaggio e non hanno nessuna riga in archivio…');

        /** @var array<int, ServiceReport> $daRiparare */
        $daRiparare = [];
        $senzaPiano = 0;

        ServiceReport::query()
            ->with(['materialsUsed.material', 'customer'])
            ->when($anno, fn ($q) => $q->whereYear('intervention_date', $anno))
            ->whereDoesntHave('lavaggi')
            ->chunkById(200, function ($rapportini) use (&$daRiparare, &$senzaPiano) {
                foreach ($rapportini as $report) {
                    if (! $report->countsAsLavaggio()) {
                        continue;
                    }

                    if (! $this->haUnPianoAttivo($report)) {
                        $senzaPiano++;

                        continue;
                    }

                    $daRiparare[] = $report;
                }
            });

        $this->newLine();
        $this->info('Rapportini da riparare (hanno un piano attivo): '.count($daRiparare));
        $this->line("Rapportini che valgono come lavaggio ma il cliente non ha nessun piano attivo: {$senzaPiano}");
        $this->line('  (quelli non si riparano da soli: va deciso se creare il piano, vedi Controlli)');

        if ($daRiparare === []) {
            $this->newLine();
            $this->info('Niente da fare.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->table(
            ['Numero', 'Data', 'Cliente'],
            collect($daRiparare)->take(20)->map(fn (ServiceReport $r) => [
                $r->number,
                $r->intervention_date?->format('d/m/Y') ?? '—',
                mb_substr((string) ($r->customer?->company_name ?? $r->customer?->last_name ?? '—'), 0, 40),
            ])->all(),
        );
        if (count($daRiparare) > 20) {
            $this->line('  … e altri '.(count($daRiparare) - 20).'.');
        }

        if (! $this->option('esegui')) {
            $this->newLine();
            $this->warn('Prova a vuoto: non ho scritto niente. Rilancia con --esegui per generare le righe.');
            $this->line('Attenzione: generare queste righe riporta INDIETRO la scadenza dei piani');
            $this->line('interessati, quindi il primo digest del lunedi\' sara\' piu\' lungo del solito.');

            return self::SUCCESS;
        }

        $prima = Lavaggio::query()->count();

        DB::transaction(function () use ($daRiparare) {
            foreach ($daRiparare as $report) {
                $report->syncMaintenanceSchedule();
            }
        });

        $create = Lavaggio::query()->count() - $prima;

        $this->newLine();
        $this->info("Righe di lavaggio create: {$create}");
        $this->line('Controlla i doppioni con lavaggi:pulisci-doppi prima del prossimo digest.');

        return self::SUCCESS;
    }

    /**
     * Stessa regola di ServiceReport::syncMaintenanceSchedule(): il piano
     * lavaggio del cliente, ristretto alla macchina solo se il rapportino ne
     * indica una (senza, il lavaggio vale per tutti gli impianti attivi).
     */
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
