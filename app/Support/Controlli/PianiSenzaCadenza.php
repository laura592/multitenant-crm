<?php

namespace App\Support\Controlli;

use App\Models\MaintenanceSchedule;
use Illuminate\Database\Eloquent\Builder;

/**
 * I piani che non sanno quando tornare: nessuna cadenza dichiarata, quindi
 * nessuna prossima scadenza possibile.
 *
 * E' il rovescio di PianiScaduti. Quello elenca le date passate; qui ci sono
 * i piani che una data non ce l'hanno e non l'avranno mai, e che per questo
 * non compaiono in nessun elenco: ne' nel digest del lunedi' (che filtra
 * whereNotNull('next_due_date')), ne' fra gli scaduti, ne' nel widget
 * "Piani in scadenza". Su 132 piani, 98 erano senza scadenza, e undici
 * impianti acqua risultavano non sanificati da quattro mesi a tre anni e
 * mezzo senza che nulla li nominasse (30/11/2026).
 *
 * IL PUNTO DELICATO: "senza cadenza" preso alla lettera conta quasi tutti i
 * piani, e la grande maggioranza e' corretta cosi'. Vino, bibite, selz e
 * spritz si lavano a chiamata (docs/regole-di-business.md §4): un piano a
 * chiamata senza cadenza non e' incompleto, e' un piano che aspetta la
 * telefonata del cliente. Il segnale sono i soli impianti per cui la cadenza e'
 * obbligatoria (MaintenanceSchedule::BEVANDE_CON_CADENZA: acqua e birra) e
 * le manutenzioni senza frequenza, dove la scadenza non si puo' calcolare
 * pur dovendo esistere.
 *
 * Qui NON si inventa niente: il controllo chiede una cadenza a una persona,
 * non la indovina dallo storico. Una cadenza indovinata diventa una data,
 * una data diventa un giro del tecnico e una riga in fattura.
 */
class PianiSenzaCadenza
{
    /**
     * La condizione, su una query qualsiasi.
     *
     * Una sola, condivisa fra il conteggio della scheda dei controlli, il
     * filtro della tabella piani e il blocco in coda al digest dei lavaggi:
     * tre copie della stessa domanda prima o poi raccontano tre storie
     * diverse.
     *
     * inCorso() come in PianiScaduti: un piano in pausa per la stagione o
     * chiuso non deve avere una scadenza, quindi non gli manca niente.
     *
     * @param  Builder<MaintenanceSchedule>  $query
     * @return Builder<MaintenanceSchedule>
     */
    public static function applica(Builder $query): Builder
    {
        return $query
            ->inCorso()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $lavaggio) => $lavaggio
                    ->where('type', MaintenanceSchedule::TYPE_LAVAGGIO)
                    ->whereIn('beverage_type', MaintenanceSchedule::BEVANDE_CON_CADENZA)
                    ->whereNull('frequency_days'))
                ->orWhere(fn (Builder $manutenzione) => $manutenzione
                    ->where('type', MaintenanceSchedule::TYPE_MANUTENZIONE)
                    ->whereNull('frequency')));
    }

    /** @return Builder<MaintenanceSchedule> */
    public static function query(): Builder
    {
        return self::applica(MaintenanceSchedule::query());
    }
}
