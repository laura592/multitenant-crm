<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Chi si puo' ancora scegliere come tecnico o come dipendente.
 *
 * Chi se ne va non si cancella: i suoi rapportini, le sue letture e le sue
 * timbrature restano e devono restare leggibili. Quello che deve smettere e'
 * il futuro — non deve piu' comparire fra le scelte di un lavoro nuovo
 * (Cristina, poi Manuel: Laura, 01/12/2026).
 *
 * Per questo le opzioni sono "chi e' in forza PIU' chi e' gia' scritto su
 * questo record": filtrare e basta farebbe sparire il nome dai lavori vecchi,
 * e un intervento fatto da Manuel diventerebbe un intervento fatto da nessuno.
 */
final class Dipendenti
{
    /**
     * @param  string|null  $giaScelto  l'id gia' salvato su questo record, che resta
     *                                  in elenco anche se non e' piu' in forza
     * @return array<string, ?string>
     */
    public static function opzioni(?string $giaScelto = null): array
    {
        return User::query()
            ->where(fn (Builder $query) => $query
                ->where('is_active', true)
                ->when(filled($giaScelto), fn (Builder $oppure) => $oppure->orWhere('id', $giaScelto)))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->map(fn (?string $nome): ?string => DisplayName::titleCase($nome))
            ->all();
    }
}
