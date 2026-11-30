<?php

namespace App\Support\Lavaggi;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quali lavaggi sono una riga in piu' di un lavaggio gia' registrato
 * (30/11/2026).
 *
 * Quando un rapportino viene risincronizzato dopo che i piani sono stati
 * divisi per bevanda, resta una riga senza piano accanto alle righe per
 * piano che lo stesso rapportino ha prodotto. Quella riga non e' un
 * lavaggio in piu': e' la stessa visita contata due volte.
 *
 * La regola sta qui e non dentro un comando perche' la usano in due:
 * `lavaggi:pulisci-doppi` per toglierle e `lavaggi:vie-mancanti` per non
 * chiederne le vie. Scritta due volte, prima o poi i due comandi non
 * sarebbero piu' d'accordo su cosa sia un doppione — e in mezzo c'e' un
 * campo che va in fattura.
 *
 * Tre condizioni, tutte necessarie:
 *
 * 1. la riga non ha un piano, ma il suo rapportino ha prodotto righe per
 *    piano: sono quelle a dire cosa e' stato lavato;
 * 2. la riga non porta vie proprie. Se un numero ce l'ha, dice qualcosa che
 *    va in fattura e non si tocca, qualunque cosa ci sia scritto nella nota;
 * 3. l'impianto della riga (quando ce l'ha) e' fra quelli che le righe per
 *    piano coprono. Senza questa, Ginevra Gelateria del 31/03/2026 ci
 *    cascherebbe: la sua riga sta su IMP-ACQUA-008 mentre le righe per piano
 *    di quel rapportino stanno tutte su IMP-SPINA-013, quindi e' l'unica
 *    traccia del lavaggio dell'impianto acqua, non un doppione.
 */
class DoppioniDiRapportino
{
    /**
     * Gli id dei lavaggi doppi, per un tenant o per tutti.
     *
     * @return Collection<int, string>
     */
    public static function ids(?string $tenantId = null): Collection
    {
        return DB::table('lavaggi as l')
            ->when($tenantId, fn ($q, $id) => $q->where('l.tenant_id', $id))
            ->whereNull('l.maintenance_schedule_id')
            ->whereNotNull('l.service_report_id')
            ->where(fn ($q) => $q->whereNull('l.lines_washed')->orWhere('l.lines_washed', 0))
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('lavaggi as sorella')
                ->whereColumn('sorella.service_report_id', 'l.service_report_id')
                ->whereNotNull('sorella.maintenance_schedule_id'))
            ->where(fn ($q) => $q
                ->whereNull('l.machine_unit_id')
                ->orWhereIn('l.machine_unit_id', fn ($sub) => $sub
                    ->from('lavaggi as sorella')
                    ->join('maintenance_schedules as piano', 'piano.id', '=', 'sorella.maintenance_schedule_id')
                    ->whereColumn('sorella.service_report_id', 'l.service_report_id')
                    ->selectRaw('COALESCE(piano.machine_unit_id, sorella.machine_unit_id)')))
            ->pluck('l.id');
    }
}
