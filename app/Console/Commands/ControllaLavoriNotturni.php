<?php

namespace App\Console\Commands;

use App\Mail\LavoriNotturniFallitiMail;
use App\Models\LavoroNotturnoFallito;
use App\Models\Tenant;
use App\Support\Gestionale\DiarioEsecuzioni;
use App\Support\Lavori\SorveglianzaLavoriNotturni;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Una volta al giorno, a notte finita: c'e' un lavoro automatico che non
 * funziona? Se si', lo dice a una persona.
 *
 * Nasce dal 15 e 16 novembre 2026, quando tredici giri notturni sono caduti
 * di fila senza che nessuno lo sapesse per giorni (vedi
 * Support\Lavori\SorveglianzaLavoriNotturni per la ricostruzione completa).
 *
 * LE DUE REGOLE CHE LO TENGONO LEGGIBILE, perche' un avviso che arriva ogni
 * giorno diventa un avviso che nessuno apre:
 *
 *   - un guasto si segnala UNA VOLTA, non un giro per mail.
 *     brevo:sincronizza-consensi fallisce ogni ora da due giorni: sono 48
 *     fallimenti e una sola riga nell'avviso. Poi silenzio, e un richiamo
 *     solo una volta a settimana finche' resta rotto.
 *   - si segnala solo cio' che e' ANCORA rotto. Un lavoro che e' caduto e si
 *     e' ripreso da solo non sveglia nessuno: i 500 a raffica di Eureka sono
 *     documentati e EurekaClient li ritenta a 5, 15 e 45 secondi. La
 *     differenza fra "ha ritentato ed e' andata" e "ha rinunciato" e' il
 *     codice di uscita del comando, ed e' quello che si guarda qui.
 *
 * Il limite, scritto perche' non sembri una garanzia: se muore il cron
 * stesso, muore anche questo controllo. Un cron fermo lo dice solo qualcosa
 * fuori da questa macchina.
 */
class ControllaLavoriNotturni extends Command
{
    protected $signature = 'lavori:controlla
        {--tenant= : lo slug dell\'azienda a cui mandare l\'avviso (default: quella master)}
        {--prova : stampa l\'avviso e non lo manda, senza segnare niente come segnalato}';

    protected $description = 'Avvisa se un lavoro automatico sta fallendo, una volta per guasto e non una per giro';

    /** Un guasto gia' segnalato si richiama dopo una settimana, non ogni giorno. */
    private const GIORNI_RICHIAMO = 7;

    /** Per quanto si tiene la storia di un guasto gia' rientrato. */
    private const GIORNI_STORIA = 90;

    public function handle(): int
    {
        $tenant = $this->option('tenant')
            ? Tenant::where('slug', $this->option('tenant'))->firstOrFail()
            : Tenant::where('is_master', true)->firstOrFail();

        // Un lavoro che fallisce ogni minuto (queue:work) lascia 1.440 righe
        // al giorno: una volta rientrato e raccontato, quella storia non
        // serve piu' a nessuno e il registro non deve crescere per sempre.
        LavoroNotturnoFallito::whereNotNull('rientrato_il')
            ->where('avvenuto_il', '<', now()->subDays(self::GIORNI_STORIA))
            ->delete();

        $this->apriLavoriFermi();

        $guasti = SorveglianzaLavoriNotturni::guasti();

        if ($guasti === []) {
            $this->info('Nessun lavoro automatico in avaria.');

            return self::SUCCESS;
        }

        $daDire = array_values(array_filter($guasti, fn (array $guasto) => $guasto['segnalato'] === null
            || $guasto['segnalato']->lt(now()->subDays(self::GIORNI_RICHIAMO))));

        $nomiDaDire = array_column($daDire, 'comando');

        foreach ($guasti as $guasto) {
            $nuovo = in_array($guasto['comando'], $nomiDaDire, true);

            $this->line(sprintf(
                '%s %s: %s dal %s%s',
                $nuovo ? '→' : ' ',
                $guasto['comando'],
                $guasto['quanti'] === 1 ? 'un giro fallito' : $guasto['quanti'].' giri falliti',
                $guasto['da']->format('d/m/Y H:i'),
                $nuovo ? '' : " (gia' segnalato)",
            ));
        }

        if ($daDire === []) {
            $this->info("Tutti i guasti aperti sono gia' stati segnalati: nessuna mail.");

            return self::SUCCESS;
        }

        $destinatari = $tenant->notificationRecipients('lavori_notturni');

        if ($destinatari === []) {
            // Non e' un fallimento del comando: e' una configurazione che
            // manca, e lo si dice senza far cadere lo scheduler (che poi
            // segnalerebbe questo stesso comando come rotto).
            $this->warn('Nessun destinatario per gli avvisi dei lavori automatici: niente mail. Impostazioni > Notifiche.');

            return self::SUCCESS;
        }

        if ($this->option('prova')) {
            $this->info('Prova: l\'avviso sarebbe andato a '.implode(', ', $destinatari).'.');

            return self::SUCCESS;
        }

        Mail::to($destinatari)->send(new LavoriNotturniFallitiMail($tenant, $daDire));

        // Si segnano segnalati tutti i giri aperti dei comandi appena detti,
        // non solo quelli letti qui: domani ce ne saranno altri dello stesso
        // guasto, e devono restare zitti.
        LavoroNotturnoFallito::whereIn('comando', array_column($daDire, 'comando'))
            ->whereNull('rientrato_il')
            ->update(['segnalato_il' => now()]);

        $this->info(count($daDire).' guasti segnalati a '.implode(', ', $destinatari).'.');

        return self::SUCCESS;
    }

    /**
     * Un lavoro che non fallisce ma non gira piu' affatto.
     *
     * Non lascia nessun fallimento da nessuna parte: non essere eseguito non
     * produce un codice di uscita. Lo sa solo il diario dei lavori Eureka,
     * che conosce ogni quanto ciascuno dovrebbe girare — e il silenzio di un
     * import e' indistinguibile da una notte senza novita'.
     *
     * Si apre una riga nello stesso registro dei fallimenti, cosi' il
     * silenzio segue la stessa strada di un errore: segnalato una volta,
     * richiamato ogni settimana, chiuso da solo al primo giro riuscito.
     */
    private function apriLavoriFermi(): void
    {
        foreach (DiarioEsecuzioni::stato() as $lavoro) {
            if (! in_array($lavoro['stato'], ['fermo', 'mai'], true)) {
                continue;
            }

            $comando = $lavoro['comando'];

            $giaAperto = LavoroNotturnoFallito::where('comando', $comando)
                ->whereNull('rientrato_il')
                ->exists();

            if ($giaAperto) {
                continue;
            }

            LavoroNotturnoFallito::create([
                'comando' => $comando,
                'avvenuto_il' => now(),
                'motivo' => $lavoro['stato'] === 'mai'
                    ? 'Non e\' mai girato da quando viene tenuto d\'occhio.'
                    : 'Nessun giro riuscito da piu\' tempo del previsto ('.$lavoro['quando'].'): o non parte, o cade prima di registrarsi.',
            ]);
        }
    }
}
