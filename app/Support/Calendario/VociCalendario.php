<?php

namespace App\Support\Calendario;

use App\Models\Deadline;
use App\Models\InformationRequestAppointment;
use App\Models\InterventoProgrammato;
use App\Models\MaintenanceSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Cosa sta in agenda, e con quali regole.
 *
 * Esiste perche' adesso l'agenda si guarda da due posti — la pagina Agenda
 * nel pannello e il feed .ics che Outlook sottoscrive — e due elenchi che
 * per lo stesso giorno dicono cose diverse sono il modo piu' rapido di far
 * smettere alla gente di fidarsi di entrambi.
 *
 * Le regole che contano, e che valgono per tutti e due:
 *
 * - i piani si prendono con inCorso() e non con "status = attivo": quelli
 *   in pausa per la chiusura stagionale restano attivi di proposito per
 *   tenersi la storia, ma non scadono. Un calendario che a novembre mostra
 *   la chiusura di aprile fa perdere fiducia in tutto il resto.
 * - le scadenze solo se ATTIVA: una rinnovata o pagata e' una pratica
 *   chiusa, e rimetterla in agenda vuol dire rimettere in agenda lavoro
 *   gia' fatto.
 */
class VociCalendario
{
    /** @return Collection<int, InformationRequestAppointment> */
    public static function appuntamenti(Carbon $da, Carbon $a): Collection
    {
        return InformationRequestAppointment::query()
            ->whereBetween('scheduled_at', [$da->copy()->startOfDay(), $a->copy()->endOfDay()])
            ->with('informationRequest.customer')
            ->get();
    }

    /** @return Collection<int, InterventoProgrammato> */
    public static function interventi(Carbon $da, Carbon $a): Collection
    {
        return InterventoProgrammato::query()
            ->whereBetween('data', [$da->toDateString(), $a->toDateString()])
            ->with('customer')
            ->get();
    }

    /** @return Collection<int, MaintenanceSchedule> */
    public static function piani(Carbon $da, Carbon $a): Collection
    {
        return MaintenanceSchedule::query()
            ->inCorso()
            ->whereNotNull('next_due_date')
            ->whereBetween('next_due_date', [$da->toDateString(), $a->toDateString()])
            ->with('customer')
            ->get();
    }

    /** @return Collection<int, Deadline> */
    public static function scadenze(Carbon $da, Carbon $a): Collection
    {
        return Deadline::query()
            ->where('status', Deadline::STATUS_ATTIVA)
            ->whereBetween('due_date', [$da->toDateString(), $a->toDateString()])
            ->with('deadlinable')
            ->get();
    }
}
