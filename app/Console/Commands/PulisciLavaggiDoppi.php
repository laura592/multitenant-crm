<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Lavaggio;
use App\Models\MaintenanceSchedule;
use App\Models\ServiceReport;
use App\Support\Lavaggi\DoppioniDiRapportino;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Toglie i lavaggi doppi veri (21/09/2026, visti su "La Strana Coppia"):
 *
 * 1. righe SENZA piano accanto alle righe per piano dello stesso rapportino,
 *    che non portano vie proprie e stanno su un impianto che quelle righe
 *    coprono gia': orfane rimaste quando i piani sono stati divisi per
 *    bevanda (ServiceReport::syncGeneratedLavaggi() non le vedeva);
 * 2. stesso cliente, stesso giorno, stesso piano ripetuto: si tiene quella
 *    agganciata al rapportino (o la piu' vecchia), recuperando da quelle
 *    tolte vie lavate, filtro e note che mancassero.
 *
 * Le righe birra / vino / bibite dello stesso rapportino NON sono doppie:
 * ognuna tiene vie e scadenza della sua bevanda. Restano.
 *
 * Di default mostra soltanto: cancella solo con --esegui, dopo conferma.
 */
class PulisciLavaggiDoppi extends Command
{
    protected $signature = 'lavaggi:pulisci-doppi {--esegui : Cancella davvero (senza, mostra soltanto)}';

    protected $description = 'Mostra (e con --esegui toglie) i lavaggi doppi: righe orfane senza piano e stesso giorno+piano ripetuto';

    public function handle(): int
    {
        [$orfane, $noteOrfane] = $this->orfane();
        [$daTogliere, $daAggiornare] = $this->ripetute();

        $daAggiornare = $daAggiornare->merge($noteOrfane);

        $this->info("Righe senza piano accanto a quelle giuste dello stesso rapportino: {$orfane->count()}");
        $this->info("Righe ripetute stesso cliente + giorno + piano: {$daTogliere->count()}");

        $righe = $orfane->map(fn (Lavaggio $l) => $this->riga($l, 'orfana senza piano'))
            ->merge($daTogliere->map(fn (Lavaggio $l) => $this->riga($l, 'ripetuta')));

        if ($righe->isEmpty()) {
            $this->info('Niente da pulire.');

            return self::SUCCESS;
        }

        $this->table(['Cliente', 'Data', 'Piano', 'Rapportino', 'Note', 'Motivo', 'Id'], $righe->all());

        // Cosa si salva dalle righe tolte va detto prima di toglierle: se la
        // nota finisse sulla riga sbagliata, l'anteprima e' l'unico posto
        // dove accorgersene.
        foreach ($daAggiornare as [$tenuta, $dati]) {
            $this->line(sprintf(
                '  %s %s: sulla riga tenuta passa %s',
                $this->cliente($tenuta)->company_name ?? '—',
                $tenuta->data->format('d/m/Y'),
                collect($dati)->map(fn ($v, $k) => $k.' = '.(is_bool($v) ? ($v ? 'si' : 'no') : (string) $v))->implode(', '),
            ));
        }

        if (! $this->option('esegui')) {
            $this->warn('Solo anteprima: niente e\' stato cancellato. Rilancia con --esegui per togliere queste righe.');

            return self::SUCCESS;
        }

        if (! $this->confirm("Cancellare {$righe->count()} lavaggi?")) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($orfane, $daTogliere, $daAggiornare) {
            foreach ($daAggiornare as [$tenuta, $dati]) {
                $tenuta->fill($dati)->save();
            }

            // delete() sul modello: Lavaggio::booted() ricalcola la scadenza
            // del piano e l'audit registra cosa e' stato tolto.
            $orfane->merge($daTogliere)->each->delete();
        });

        $this->info("Fatto: {$righe->count()} lavaggi tolti.");

        return self::SUCCESS;
    }

    /**
     * Righe senza piano che il loro rapportino ha gia' coperto altrove: la
     * regola di cosa sia un doppione sta in DoppioniDiRapportino, qui si
     * decide solo cosa salvare prima di toglierle.
     *
     * Il filtro sul testo ("Generato da rapportino ...") che stava qui e' via
     * dal 30/11/2026: sbagliava in tutti e due i versi, e il perche' e'
     * scritto in DoppioniDiRapportino con i due casi che l'hanno mostrato.
     *
     * @return array{0: Collection<int, Lavaggio>, 1: Collection<int, array{0: Lavaggio, 1: array<string, mixed>}>}
     */
    private function orfane(): array
    {
        $daTogliere = collect();
        $daAggiornare = collect();

        $orfane = Lavaggio::query()
            ->with(['customer', 'serviceReport'])
            ->whereIn('id', DoppioniDiRapportino::ids()->all())
            ->get();

        if ($orfane->isEmpty()) {
            return [$daTogliere, $daAggiornare];
        }

        $perPiano = Lavaggio::query()
            ->with(['customer', 'maintenanceSchedule'])
            ->whereNotNull('maintenance_schedule_id')
            ->whereIn('service_report_id', $orfane->pluck('service_report_id')->unique()->all())
            ->get()
            ->groupBy('service_report_id');

        foreach ($orfane as $orfana) {
            /** @var Collection<int, Lavaggio> $sorelle */
            $sorelle = $perPiano[$orfana->service_report_id] ?? collect();
            $tenuta = $sorelle->count() === 1 ? $sorelle->first() : null;

            // La nota vera ("San + 4C") non si butta col doppione: passa
            // sulla riga tenuta, come fa gia' ripetute(). Solo con una
            // sorella sola, se no non si sa a quale bevanda appartenga.
            if ($tenuta instanceof Lavaggio
                && $this->notaCheDiceQualcosa($orfana->descrizione)
                && ! $this->notaCheDiceQualcosa($tenuta->descrizione)) {
                $daAggiornare->push([$tenuta, ['descrizione' => $orfana->descrizione]]);
            }

            $daTogliere->push($orfana);
        }

        return [$daTogliere, $daAggiornare];
    }

    /**
     * "Generato da rapportino RT-..." e "Lavaggio Impianto" (l'etichetta
     * dell'import storico) dicono solo che e' un lavaggio, cosa che la riga
     * dice gia' per il fatto di esistere: non vale la pena portarle sulla
     * riga tenuta al posto di quello che c'e'.
     */
    private function notaCheDiceQualcosa(?string $descrizione): bool
    {
        $descrizione = trim((string) $descrizione);

        return $descrizione !== ''
            && ! str_starts_with(mb_strtolower($descrizione), 'generato da rapportino')
            && mb_strtolower($descrizione) !== 'lavaggio impianto';
    }

    /**
     * @return array{0: Collection<int, Lavaggio>, 1: Collection<int, array{0: Lavaggio, 1: array<string, mixed>}>}
     */
    private function ripetute(): array
    {
        $daTogliere = collect();
        $daAggiornare = collect();

        Lavaggio::query()
            ->with(['customer', 'serviceReport', 'maintenanceSchedule'])
            ->whereNotNull('maintenance_schedule_id')
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn (Lavaggio $l) => $l->customer_id.'|'.$l->data->toDateString().'|'.$l->maintenance_schedule_id)
            ->filter(fn (Collection $gruppo) => $gruppo->count() > 1)
            ->each(function (Collection $gruppo) use ($daTogliere, $daAggiornare) {
                $conRapportino = $gruppo->whereNotNull('service_report_id');

                // Due rapportini diversi sullo stesso piano nello stesso
                // giorno sono due documenti Eureka: non si tocca niente.
                if ($conRapportino->pluck('service_report_id')->unique()->count() > 1) {
                    return;
                }

                $tenuta = $conRapportino->first() ?? $gruppo->first();
                $altre = $gruppo->reject(fn (Lavaggio $l) => $l->is($tenuta));

                $dati = [];
                if ($tenuta->lines_washed === null && ($vie = $altre->pluck('lines_washed')->filter()->first())) {
                    $dati['lines_washed'] = $vie;
                }
                if (! $tenuta->filtro_sostituito && $altre->contains('filtro_sostituito', true)) {
                    $dati['filtro_sostituito'] = true;
                }
                if (str_starts_with((string) $tenuta->descrizione, 'Generato da rapportino')
                    && ($nota = $altre->pluck('descrizione')->first(fn ($d) => filled($d) && ! str_starts_with($d, 'Generato da rapportino')))) {
                    $dati['descrizione'] = $nota;
                }

                if ($dati !== []) {
                    $daAggiornare->push([$tenuta, $dati]);
                }

                $altre->each(fn (Lavaggio $l) => $daTogliere->push($l));
            });

        return [$daTogliere, $daAggiornare];
    }

    private function riga(Lavaggio $l, string $motivo): array
    {
        return [
            $this->cliente($l)->company_name ?? '—',
            $l->data->format('d/m/Y'),
            $this->piano($l)->beverage_type ?? '—',
            $this->rapportino($l)->number ?? '—',
            mb_strimwidth((string) $l->descrizione, 0, 40, '…'),
            $motivo,
            $l->id,
        ];
    }

    /**
     * Le relazioni di Lavaggio sono dichiarate senza generics, quindi da qui
     * arriverebbero come Model generico: un refuso su company_name o su
     * beverage_type passerebbe inosservato proprio nell'anteprima su cui si
     * decide cosa cancellare. Questi tre passaggi danno solo un tipo
     * concreto, non c'e' nessuna logica dentro (stessa ragione, e stesso
     * rimedio, di VieMancantiNeiLavaggi::piano()).
     */
    private function cliente(Lavaggio $l): ?Customer
    {
        return $l->customer instanceof Customer ? $l->customer : null;
    }

    private function piano(Lavaggio $l): ?MaintenanceSchedule
    {
        return $l->maintenanceSchedule instanceof MaintenanceSchedule ? $l->maintenanceSchedule : null;
    }

    private function rapportino(Lavaggio $l): ?ServiceReport
    {
        return $l->serviceReport instanceof ServiceReport ? $l->serviceReport : null;
    }
}
