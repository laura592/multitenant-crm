<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Lavaggio;
use App\Models\MachineUnit;
use App\Models\MaintenanceSchedule;
use App\Models\ServiceReport;
use App\Models\Tenant;
use App\Support\DisplayName;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Rimette la prossima scadenza sui piani che l'hanno persa, e dice caso per
 * caso da dove ha preso la data (30/11/2026).
 *
 * Su 132 piani, 98 non avevano nessuna prossima scadenza: il digest del
 * lunedi' ne nominava quattro, e undici impianti acqua risultavano non
 * sanificati da quattro mesi a tre anni e mezzo senza comparire in nessun
 * elenco. La causa non e' una sola, e questo comando serve prima di tutto a
 * separarla:
 *
 * - i piani con una cadenza ma senza scadenza (o con una scadenza che non
 *   torna con lo storico) si ricalcolano qui: ultimo lavaggio + cadenza, o
 *   ultima manutenzione ordinaria chiusa + frequenza;
 * - i piani SENZA cadenza non si toccano. Non e' un calcolo sbagliato, e'
 *   un dato che manca: ogni quanto si lava quell'impianto lo sa l'ufficio.
 *   Il comando li elenca con l'intervallo che si osserva nel loro storico —
 *   un'informazione per chi decide, non una data da scrivere. Una cadenza
 *   indovinata diventa una scadenza, una scadenza diventa un giro del
 *   tecnico e una riga in fattura;
 * - i piani chiusi e quelli in pausa per la stagione restano fuori: per
 *   loro non avere una scadenza e' corretto (MaintenanceSchedule::inPausa()).
 *
 * Le date le calcolano i metodi del modello (recalculateLavaggioNextDue e
 * recalculateFromServiceReports), non una formula riscritta qui: il comando
 * e l'applicazione devono dare la stessa data, altrimenti si
 * ridisallineano da soli al primo lavaggio registrato.
 *
 * @phpstan-type Caso array{piano: MaintenanceSchedule, esito: string, cliente: string, impianto: string, cadenza: string, attuale: ?CarbonInterface, calcolata: ?CarbonInterface, fonte: string, ultimo: ?CarbonInterface, osservata: string, motivo: string}
 */
class RicalcolaScadenzePiani extends Command
{
    protected $signature = 'piani:ricalcola-scadenze
                            {--tenant=alex : slug del tenant}
                            {--riallinea : correggi anche le scadenze che ci sono ma non tornano con lo storico}
                            {--tutti : elenca tutte le righe, non solo le prime 30}
                            {--dry-run : mostra cosa cambierebbe senza scrivere}';

    protected $description = 'Ricalcola la prossima scadenza dei piani che hanno una cadenza, dicendo da dove prende ogni data';

    private const ESITO_DA_SCRIVERE = 'da scrivere';

    private const ESITO_DISALLINEATA = 'disallineata, non torna con lo storico';

    private const ESITO_SENZA_CADENZA = 'senza cadenza, nessuna data possibile';

    /**
     * La scadenza torna, ma "ultimo lavaggio" (last_lavaggio_id) punta a un
     * lavaggio che non e' il piu' recente. Si corregge senza chiedere
     * --riallinea: non cambia nessuna data di scadenza, rimette solo in
     * pari la data che l'ufficio legge in elenco e nel digest.
     */
    private const ESITO_ULTIMO_DA_RIALLINEARE = 'ultimo lavaggio da riallineare';

    public function handle(): int
    {
        $tenant = Tenant::query()->where('slug', $this->option('tenant'))->firstOrFail();

        $piani = MaintenanceSchedule::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with(['customer', 'machineUnit', 'lavaggi'])
            ->get();

        $casi = $piani->map(fn (MaintenanceSchedule $piano) => $this->esamina($piano));

        $daScrivere = $casi->where('esito', self::ESITO_DA_SCRIVERE);
        $disallineate = $casi->where('esito', self::ESITO_DISALLINEATA);
        $senzaCadenza = $casi->where('esito', self::ESITO_SENZA_CADENZA);
        $ultimiDaRiallineare = $casi->where('esito', self::ESITO_ULTIMO_DA_RIALLINEARE);

        $this->mostra(
            'Scadenze da rimettere (cadenza dichiarata, nessuna data)',
            ['Cliente', 'Impianto', 'Cadenza', 'Nuova scadenza', 'Da dove'],
            $daScrivere->map(fn (array $caso) => [
                $caso['cliente'],
                $caso['impianto'],
                $caso['cadenza'],
                $this->giorno($caso['calcolata']),
                $caso['fonte'],
            ])->all(),
        );

        $this->mostra(
            'Scadenze che non tornano con lo storico'.($this->option('riallinea') ? '' : ' (servirebbe --riallinea)'),
            ['Cliente', 'Impianto', 'Cadenza', 'A sistema', 'Dallo storico', 'Da dove'],
            $disallineate->map(fn (array $caso) => [
                $caso['cliente'],
                $caso['impianto'],
                $caso['cadenza'],
                $this->giorno($caso['attuale']),
                $this->giorno($caso['calcolata']),
                $caso['fonte'],
            ])->all(),
        );

        $this->mostra(
            'Ultimo lavaggio da riallineare (la scadenza invece va bene)',
            ['Cliente', 'Impianto', 'Ultimo lavaggio vero', 'Scadenza'],
            $ultimiDaRiallineare->map(fn (array $caso) => [
                $caso['cliente'],
                $caso['impianto'],
                $this->giorno($caso['ultimo']),
                $this->giorno($caso['attuale']),
            ])->all(),
        );

        // L'elenco piu' importante del comando, anche se il comando non lo
        // sistema: sono i piani che non compaiono in nessun promemoria. Le
        // ultime due colonne sono quello che serve per decidere la cadenza —
        // da quanto non si passa, e ogni quanto si e' passati finora.
        $this->mostra(
            'Senza cadenza: da decidere a mano, qui non si inventa',
            ['Cliente', 'Impianto', 'Ultimo lavoro', 'Da quanto', 'Finora ogni', 'Perche\''],
            $senzaCadenza->map(fn (array $caso) => [
                $caso['cliente'],
                $caso['impianto'],
                $this->giorno($caso['ultimo']),
                $caso['ultimo'] instanceof CarbonInterface ? (int) $caso['ultimo']->diffInDays(now()).' gg' : '—',
                $caso['osservata'],
                $caso['motivo'],
            ])->all(),
        );

        $this->newLine();
        $this->info('Piani del tenant '.$tenant->name.': '.$piani->count().'.');

        foreach ($casi->countBy('esito')->sortDesc() as $esito => $quanti) {
            $this->line(sprintf('  %-40s %d', (string) $esito, $quanti));
        }

        // Le scadenze che ci sono ma non tornano si correggono solo a
        // richiesta: possono essere una data decisa dall'ufficio dopo
        // l'ultimo lavaggio, e quella la guarda una persona.
        $daFare = $daScrivere->concat($ultimiDaRiallineare);
        $daFare = $this->option('riallinea') ? $daFare->concat($disallineate) : $daFare;

        if ($this->option('dry-run')) {
            $this->warn('--dry-run: niente e\' stato scritto ('.$daFare->count().' piani sarebbero cambiati).');

            return self::SUCCESS;
        }

        if ($daFare->isEmpty() || ! $this->confirm('Scrivo la prossima scadenza su '.$daFare->count().' piani?', false)) {
            $this->line('Annullato: nessuna modifica.');

            return self::SUCCESS;
        }

        foreach ($daFare as $caso) {
            if ($caso['piano']->type === MaintenanceSchedule::TYPE_LAVAGGIO) {
                $caso['piano']->recalculateLavaggioNextDue();

                continue;
            }

            $caso['piano']->recalculateFromServiceReports();
        }

        $this->info('Fatto: '.$daFare->count().' piani con la loro prossima scadenza.');
        $this->line('I '.$senzaCadenza->count().' senza cadenza restano come sono: la cadenza si mette dalla scheda del '
            .'piano, e il controllo "Piani senza cadenza" li tiene in elenco finche\' non ce l\'hanno.');

        return self::SUCCESS;
    }

    /**
     * Cosa si puo' dire di questo piano, senza scrivere niente.
     *
     * @return Caso
     */
    private function esamina(MaintenanceSchedule $piano): array
    {
        if ($piano->status === MaintenanceSchedule::STATUS_CHIUSO) {
            return $this->caso($piano, 'piano chiuso, lasciato stare');
        }

        if ($piano->inPausa()) {
            return $this->caso($piano, 'in pausa stagionale, non deve scadere');
        }

        [$calcolata, $fonte, $ultimo] = $this->dallaStoria($piano);

        if ($calcolata === null) {
            // Una data scritta a mano su un piano senza cadenza non e' un
            // errore (l'ufficio sa quando tornare), ma e' una data che al
            // prossimo lavaggio non si spostera' da sola: va saputa, non
            // corretta. E soprattutto non va toccata da qui:
            // recalculateLavaggioNextDue() su un piano senza cadenza azzera
            // next_due_date, cioe' cancellerebbe proprio quella data.
            if ($piano->next_due_date !== null) {
                return $this->caso($piano, 'senza cadenza, ma con una data messa a mano',
                    ultimo: $ultimo, osservata: $this->intervalloOsservato($piano), motivo: $fonte);
            }

            // Anche se "ultimo lavaggio" puntasse alla riga sbagliata, qui
            // l'esito resta "senza cadenza": e' l'elenco che una persona
            // deve leggere, e un piano che sparisse da li' per un dettaglio
            // di allineamento tornerebbe invisibile — che e' il problema da
            // cui e' nato tutto questo.
            return $this->caso(
                $piano,
                self::ESITO_SENZA_CADENZA,
                ultimo: $ultimo,
                osservata: $this->intervalloOsservato($piano),
                motivo: $fonte,
            );
        }

        if ($piano->next_due_date === null) {
            return $this->caso($piano, self::ESITO_DA_SCRIVERE, $calcolata, $fonte, $ultimo);
        }

        if (! $piano->next_due_date->isSameDay($calcolata)) {
            return $this->caso($piano, self::ESITO_DISALLINEATA, $calcolata, $fonte, $ultimo);
        }

        return $this->caso(
            $piano,
            $this->ultimoDaRiallineare($piano) ? self::ESITO_ULTIMO_DA_RIALLINEARE : 'gia\' a posto',
            $calcolata,
            $fonte,
            $ultimo,
        );
    }

    /**
     * @return Caso
     */
    private function caso(
        MaintenanceSchedule $piano,
        string $esito,
        ?CarbonInterface $calcolata = null,
        string $fonte = '',
        ?CarbonInterface $ultimo = null,
        string $osservata = '—',
        string $motivo = '',
    ): array {
        return [
            'piano' => $piano,
            'esito' => $esito,
            'cliente' => $this->cliente($piano),
            'impianto' => $this->impianto($piano),
            'cadenza' => $this->cadenza($piano),
            'attuale' => $piano->next_due_date,
            'calcolata' => $calcolata,
            'fonte' => $fonte,
            'ultimo' => $ultimo,
            'osservata' => $osservata,
            'motivo' => $motivo,
        ];
    }

    /**
     * La data che lo storico impone, con la frase che spiega da dove salta
     * fuori; quando non c'e', al suo posto c'e' il motivo per cui non c'e'.
     *
     * Su una data che fa partire il giro di un tecnico, "il comando ha
     * scritto il 12 marzo" senza il perche' non e' verificabile da nessuno.
     *
     * @return array{0: ?CarbonInterface, 1: string, 2: ?CarbonInterface}
     */
    private function dallaStoria(MaintenanceSchedule $piano): array
    {
        if ($piano->type === MaintenanceSchedule::TYPE_LAVAGGIO) {
            $ultimo = $this->ultimoLavaggio($piano);

            if (! $piano->frequency_days) {
                return [
                    null,
                    in_array($piano->beverage_type, MaintenanceSchedule::BEVANDE_CON_CADENZA, true)
                        ? 'acqua/birra: la cadenza manca'
                        : 'impianto a chiamata',
                    $ultimo,
                ];
            }

            if (! $ultimo instanceof CarbonInterface) {
                return [null, 'cadenza senza nemmeno un lavaggio da cui partire', null];
            }

            return [
                $ultimo->copy()->addDays((int) $piano->frequency_days),
                'lavaggio del '.$ultimo->format('d/m/Y').' + '.$piano->frequency_days.' gg',
                $ultimo,
            ];
        }

        // La manutenzione resta sempre specifica per macchina: senza
        // machine_unit_id non si sa quali rapportini del cliente riguardino
        // questo piano (stesso criterio di recalculateFromServiceReports()).
        if (! $piano->machine_unit_id) {
            return [null, 'manutenzione senza macchina collegata', null];
        }

        $ultimo = $this->ultimaManutenzione($piano);
        $mesi = MaintenanceSchedule::mesiDellaFrequenza($piano->frequency);

        if ($mesi === null) {
            return [null, 'manutenzione senza frequenza', $ultimo];
        }

        if (! $ultimo instanceof CarbonInterface) {
            return [null, 'frequenza senza nemmeno un rapportino chiuso', null];
        }

        return [
            $ultimo->copy()->addMonths($mesi),
            'manutenzione del '.$ultimo->format('d/m/Y').' + '.$piano->frequency,
            $ultimo,
        ];
    }

    /**
     * Ogni quanti giorni quell'impianto e' stato lavato finora, quando lo
     * storico basta per dirlo.
     *
     * E' un'osservazione, non una proposta: serve a chi deve decidere la
     * cadenza di un impianto acqua (a sistema ce ne sono da 60, 120 e 360
     * giorni) per non ricostruirla a mano dai lavaggi. Sotto i tre lavaggi
     * non si dice niente: due date fanno un intervallo solo, e un intervallo
     * solo puo' essere il caso.
     *
     * La mediana e non la media: una chiusura stagionale lascia un buco di
     * sei mesi, e basta quello per far sembrare da cinquanta giorni un
     * impianto che si lava ogni trenta.
     */
    private function intervalloOsservato(MaintenanceSchedule $piano): string
    {
        $date = $this->dateDeiLavaggi($piano);

        if (count($date) < 3) {
            return '—';
        }

        $intervalli = [];

        foreach (array_slice($date, 1) as $i => $giorno) {
            $giorni = (int) $date[$i]->diffInDays($giorno);

            if ($giorni > 0) {
                $intervalli[] = $giorni;
            }
        }

        if ($intervalli === []) {
            return '—';
        }

        sort($intervalli);

        return '~'.$intervalli[intdiv(count($intervalli), 2)].' gg ('.count($date).' lavaggi)';
    }

    /**
     * "Ultimo lavaggio" punta a un lavaggio che non e' il piu' recente del
     * piano (o a niente, pur essendocene).
     *
     * Succede ai piani a cui e' stato spostato un lavaggio quando i model
     * event non erano in gioco — un import, una UPDATE a mano — e si vede:
     * elenco piani e digest mostrano una data di ultimo lavaggio piu'
     * vecchia del vero, e l'ufficio programma un giro che e' gia' stato
     * fatto.
     */
    private function ultimoDaRiallineare(MaintenanceSchedule $piano): bool
    {
        if ($piano->type !== MaintenanceSchedule::TYPE_LAVAGGIO) {
            return false;
        }

        $ultima = $this->ultimoLavaggio($piano);

        if (! $ultima instanceof CarbonInterface) {
            return false;
        }

        // Si confrontano le DATE, non gli id: con due lavaggi lo stesso
        // giorno (i doppioni di una visita, vedi lavaggi:pulisci-doppi)
        // "orderByDesc('data')->first()" puo' pescarne uno o l'altro, e un
        // confronto per id segnalerebbe per sempre un disallineamento che
        // non c'e'.
        $puntato = null;

        foreach ($piano->lavaggi as $lavaggio) {
            if ($lavaggio instanceof Lavaggio && $lavaggio->id === $piano->last_lavaggio_id) {
                $puntato = $lavaggio->data;
            }
        }

        return ! $puntato instanceof CarbonInterface || ! $puntato->isSameDay($ultima);
    }

    /**
     * Le date dei lavaggi del piano, in ordine.
     *
     * @return list<CarbonInterface>
     */
    private function dateDeiLavaggi(MaintenanceSchedule $piano): array
    {
        $date = [];

        foreach ($piano->lavaggi as $lavaggio) {
            if ($lavaggio instanceof Lavaggio) {
                $date[] = $lavaggio->data;
            }
        }

        usort($date, fn (CarbonInterface $a, CarbonInterface $b) => $a->getTimestamp() <=> $b->getTimestamp());

        return $date;
    }

    /**
     * Lo stesso MAX(data) di recalculateLavaggioNextDue(), letto dalla
     * collezione gia' caricata invece che con una query per piano.
     */
    private function ultimoLavaggio(MaintenanceSchedule $piano): ?CarbonInterface
    {
        $date = $this->dateDeiLavaggi($piano);

        return $date === [] ? null : end($date);
    }

    private function ultimaManutenzione(MaintenanceSchedule $piano): ?CarbonInterface
    {
        $rapportino = ServiceReport::query()
            ->withoutGlobalScopes()
            ->where('customer_id', $piano->customer_id)
            ->where('machine_unit_id', $piano->machine_unit_id)
            ->where('intervention_type', ServiceReport::TYPE_MANUTENZIONE_ORDINARIA)
            ->whereIn('status', ServiceReport::CLOSED_STATUSES)
            ->orderByDesc('intervention_date')
            ->first();

        return $rapportino?->intervention_date instanceof CarbonInterface ? $rapportino->intervention_date : null;
    }

    /**
     * Il nome del cliente, accorciato per la tabella.
     *
     * instanceof Customer e non il solo ?->: la relazione e' dichiarata
     * senza generics, quindi da qui il cliente arriverebbe come Model
     * generico e un refuso sul nome del campo non lo vedrebbe nessuno.
     */
    private function cliente(MaintenanceSchedule $piano): string
    {
        $cliente = $piano->customer;

        return mb_substr(
            DisplayName::titleCase($cliente instanceof Customer ? $cliente->company_name : null) ?? '—',
            0,
            26,
        );
    }

    private function cadenza(MaintenanceSchedule $piano): string
    {
        if ($piano->type === MaintenanceSchedule::TYPE_MANUTENZIONE) {
            return (string) ($piano->frequency ?? '—');
        }

        return $piano->frequency_days ? $piano->frequency_days.' gg' : '—';
    }

    private function impianto(MaintenanceSchedule $piano): string
    {
        $macchina = $piano->machineUnit instanceof MachineUnit ? $piano->machineUnit->serial_number : '—';

        return mb_substr(trim($macchina.' '.($piano->beverage_type ?? $piano->type)), 0, 30);
    }

    private function giorno(?CarbonInterface $data): string
    {
        return $data instanceof CarbonInterface ? $data->format('d/m/Y') : '—';
    }

    /**
     * Un elenco, troncato alle prime trenta righe se non si chiede --tutti.
     *
     * Prende le righe gia' costruite e non la collezione dei casi: i
     * generics di Collection sono invarianti, quindi un parametro
     * "collezione di casi qualsiasi" non combacia mai con la forma precisa
     * che gli arriva, e l'alternativa sarebbe allargare i tipi fino a
     * perderli.
     *
     * @param  array<int, string>  $intestazioni
     * @param  array<int, array<int, string>>  $righe
     */
    private function mostra(string $titolo, array $intestazioni, array $righe): void
    {
        if ($righe === []) {
            return;
        }

        $quante = $this->option('tutti') ? count($righe) : 30;

        $this->newLine();
        $this->line('<comment>'.$titolo.': '.count($righe).'</comment>');
        $this->table($intestazioni, array_slice($righe, 0, $quante));

        if (count($righe) > $quante) {
            $this->line('  …e altri '.(count($righe) - $quante).' (--tutti per vederli).');
        }
    }
}
