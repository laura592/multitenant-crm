<?php

namespace App\Console\Commands;

use App\Filament\Resources\MaintenanceScheduleResource;
use App\Mail\LavaggiDigestMail;
use App\Models\Customer;
use App\Models\Lavaggio;
use App\Models\MaintenanceSchedule;
use App\Models\Tenant;
use App\Support\Controlli\PianiSenzaCadenza;
use App\Support\DisplayName;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Digest settimanale dei piani di LAVAGGIO scaduti o in scadenza, inviato ai
 * destinatari configurati in Notifiche > Lavaggi da programmare
 * (Tenant::notify_lavaggio_emails). Gemello di SendDeadlineReminders, ma su
 * MaintenanceSchedule invece che sullo scadenzario: qui non c'e' niente da
 * "segnare come fatto", il piano esce dall'elenco da solo quando viene
 * registrato un lavaggio e recalculateLavaggioNextDue() sposta next_due_date.
 *
 * Solo type=lavaggio: i piani di manutenzione ordinaria hanno un giro loro
 * (rapportini) e mescolarli renderebbe l'elenco inutilizzabile per chi
 * programma i lavaggi.
 *
 * In coda alla stessa mail viaggiano gli IMPIANTI SENZA CADENZA
 * (PianiSenzaCadenza). Sono il rovescio del digest: l'elenco sopra ricorda
 * le scadenze che ci sono, questo blocco segnala i piani che una scadenza
 * non ce l'hanno e non l'avranno mai, e che per questo non sono mai
 * comparsi qui — su 132 piani il digest ne nominava quattro, mentre undici
 * impianti acqua risultavano non sanificati da mesi (30/11/2026). Stessa
 * scelta gia' fatta per i mezzi senza documenti nel digest scadenze
 * (SendDeadlineReminders, 23/11/2026): una seconda mail settimanale
 * avrebbe diviso in due posti la stessa domanda, "cosa devo programmare?".
 */
class SendLavaggiReminders extends Command
{
    /**
     * 7 giorni e non i 30 del filtro "In scadenza" della tabella: la cadenza
     * tipica di un impianto birra e' 30 giorni, quindi una finestra di 30
     * giorni conterrebbe praticamente ogni piano attivo ad ogni invio (27 su
     * 29 con data, al 2026-09-01) e la mail smetterebbe di dire qualcosa. Con
     * 7 giorni ogni digest settimanale copre esattamente la settimana da
     * organizzare, piu' tutto l'arretrato scaduto.
     */
    protected $signature = 'lavaggi:send-reminders
                            {--days=7 : Giorni di anticipo con cui segnalare un lavaggio in scadenza}
                            {--dry-run : stampa cosa manderebbe senza mandare niente}';

    protected $description = 'Invia il digest settimanale dei lavaggi scaduti o in scadenza';

    public function handle(): int
    {
        $days = max(0, (int) $this->option('days'));

        $tenants = Tenant::query()->where('is_active', true)->get();

        $sent = 0;

        foreach ($tenants as $tenant) {
            $recipients = $tenant->notificationRecipients('lavaggio');

            if (empty($recipients)) {
                continue;
            }

            $schedules = MaintenanceSchedule::query()
                ->where('tenant_id', $tenant->id)
                ->where('type', MaintenanceSchedule::TYPE_LAVAGGIO)
                // inCorso(): attivo e non in pausa stagionale — d'inverno i
                // campeggi sono chiusi e il promemoria non serve a nessuno.
                ->inCorso()
                // I piani "a chiamata" non hanno una scadenza (next_due_date
                // nullo, vedi recalculateLavaggioNextDue): non sono in ritardo,
                // aspettano una telefonata del cliente.
                ->whereNotNull('next_due_date')
                ->whereDate('next_due_date', '<=', now()->addDays($days))
                ->with(['customer', 'lastLavaggio'])
                ->orderBy('next_due_date')
                ->get();

            // I piani che non possono scadere, quindi non sono mai
            // nell'elenco qui sopra: la condizione e' quella del controllo
            // "Piani senza cadenza", una sola per pagina e mail.
            // Ordinati per ultimo lavaggio dal piu' vecchio: chi e' indietro
            // di piu' va letto per primo.
            $senzaCadenza = PianiSenzaCadenza::applica(
                MaintenanceSchedule::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('type', MaintenanceSchedule::TYPE_LAVAGGIO)
            )
                ->with(['customer', 'machineUnit', 'lastLavaggio'])
                ->get()
                ->sortBy(fn (MaintenanceSchedule $piano) => $this->ultimoLavaggio($piano)?->getTimestamp() ?? 0)
                ->values();

            if ($schedules->isEmpty() && $senzaCadenza->isEmpty()) {
                continue;
            }

            if ($this->option('dry-run')) {
                $this->line("[{$tenant->name}] -> ".implode(', ', $recipients));
                $this->line("  scaduti o in scadenza entro {$days} giorni: {$schedules->count()}");
                foreach ($schedules as $schedule) {
                    $this->line('    - '.$schedule->next_due_date?->format('d/m/Y')
                        .' '.$this->cliente($schedule)
                        .' — '.MaintenanceScheduleResource::impiantoHero($schedule));
                }
                $this->line("  senza cadenza, non possono scadere: {$senzaCadenza->count()}");
                foreach ($senzaCadenza as $schedule) {
                    $this->line('    - ultimo lavaggio '.($this->ultimoLavaggio($schedule)?->format('d/m/Y') ?? 'mai')
                        .' '.$this->cliente($schedule)
                        .' — '.MaintenanceScheduleResource::impiantoHero($schedule));
                }

                continue;
            }

            Mail::to($recipients)->send(new LavaggiDigestMail($tenant, $schedules, $days, $senzaCadenza));
            $sent++;

            $this->line("{$tenant->name}: {$schedules->count()} lavaggi segnalati e {$senzaCadenza->count()} impianti senza cadenza a ".implode(', ', $recipients));
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nessuna mail inviata.');

            return self::SUCCESS;
        }

        $this->info("Digest lavaggi inviato a {$sent} tenant.");

        return self::SUCCESS;
    }

    /**
     * I due passaggi sotto servono solo a dare un tipo concreto a due
     * relazioni dichiarate senza generics: da qui arriverebbero come Model
     * generico, e un refuso sul nome di un campo che finisce nel promemoria
     * non lo vedrebbe nessuno.
     */
    private function ultimoLavaggio(MaintenanceSchedule $piano): ?CarbonInterface
    {
        $lavaggio = $piano->lastLavaggio;

        return $lavaggio instanceof Lavaggio ? $lavaggio->data : null;
    }

    private function cliente(MaintenanceSchedule $piano): string
    {
        $cliente = $piano->customer;

        return DisplayName::titleCase($cliente instanceof Customer ? $cliente->company_name : null) ?? '—';
    }
}
