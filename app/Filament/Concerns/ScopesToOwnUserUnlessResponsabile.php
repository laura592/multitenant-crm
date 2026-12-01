<?php

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Il dipendente vede/corregge solo i propri record; un responsabile
 * (is_super_admin, o ruolo "admin" assegnato via Shield nel tenant
 * corrente) vede tutto il tenant (docs/architecture.md §12.2). Il ruolo
 * "amministrazione" (es. Cristina) vede anch'esso tutti i record — deve
 * compilare ore/ferie per il commercialista — ma NON conta come
 * "responsabile": resta escluso dalle azioni di approvazione ferie e dal
 * poter riassegnare un record a un altro dipendente (vedi isResponsabile()
 * usato separatamente per quei casi).
 */
trait ScopesToOwnUserUnlessResponsabile
{
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if (! $user || static::vedeTuttoIlTenant($user)) {
            return $query;
        }

        return $query->where('user_id', $user->id);
    }

    /**
     * Chi vede i record di tutti e non solo i propri.
     *
     * La stessa domanda se la fanno le tabelle e il riepilogo ore, per non
     * mostrare un filtro "Dipendente" a chi ha un dipendente solo da
     * filtrare: scritta in tre posti, il giorno che la regola cambia uno dei
     * tre resta indietro e mostra una tendina che non filtra niente.
     */
    public static function vedeTuttoIlTenant($user): bool
    {
        return (bool) $user && (static::isResponsabile($user) || $user->hasRole('amministrazione'));
    }

    public static function isResponsabile($user): bool
    {
        return $user->is_super_admin || $user->hasRole('admin');
    }
}
