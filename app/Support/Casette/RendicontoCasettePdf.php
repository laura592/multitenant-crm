<?php

namespace App\Support\Casette;

use App\Models\LetturaCasetta;
use App\Models\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Database\Eloquent\Collection as CollezioneEloquent;
use Illuminate\Support\Collection;

/**
 * Il rendiconto che il Comune riceve, su carta.
 *
 * Esisteva solo in Excel (LettureCasetteExport): un foglio per casetta, da
 * aprire con un programma e da impaginare a mano prima di poterlo allegare
 * a una mail o metterlo in un fascicolo. Il Comune non ci fa i conti sopra,
 * lo archivia — quindi il formato giusto e' il PDF, con la carta intestata
 * (Laura, 30/11/2026). L'Excel resta per chi i conti ce li vuole rifare.
 *
 * UNA PAGINA PER CASETTA, orizzontale: le colonne sono dodici e in verticale
 * diventerebbero illeggibili.
 *
 * Le colonne "del periodo" restano VUOTE quando la differenza non si puo'
 * fare — prima lettura in assoluto, o contatore non annotato. E' la stessa
 * regola del foglio Excel e non e' pignoleria: i vecchi fogli di calcolo
 * sottraevano celle vuote e stampavano "Totale mese -1.052.210". Una
 * casella vuota si vede e si chiede, un numero sbagliato si fattura.
 */
final class RendicontoCasettePdf
{
    /**
     * @param  CollezioneEloquent<int, LetturaCasetta>  $letture  gia' filtrate e ordinate come a schermo
     */
    public static function per(CollezioneEloquent $letture, ?Tenant $tenant): DomPdf
    {
        $letture->loadMissing(['machineUnit', 'customer', 'rilevataDa']);

        return Pdf::loadView('pdf.rendiconto-casette', [
            'casette' => self::raggruppa($letture),
            'tenant' => $tenant,
            'stampatoIl' => now(),
        ])->setPaper('a4', 'landscape');
    }

    /**
     * Le letture divise per casetta, ognuna in ordine di data.
     *
     * Si raggruppa sulla MATRICOLA e non sul Comune: un Comune puo' avere
     * piu' casette, e sommarle in un foglio solo renderebbe le differenze di
     * periodo la somma di due contatori diversi, cioe' un numero che non
     * vuol dire niente.
     *
     * @param  CollezioneEloquent<int, LetturaCasetta>  $letture
     * @return array<int, array{casetta: string, comune: ?string, unita: string, letture: Collection<int, LetturaCasetta>, totali: array<string, ?float>}>
     */
    private static function raggruppa(CollezioneEloquent $letture): array
    {
        return $letture
            ->groupBy(fn (LetturaCasetta $l): string => (string) ($l->machineUnit?->serial_number ?: '—'))
            ->map(fn (Collection $gruppo, string $casetta): array => [
                'casetta' => $casetta,
                'comune' => $gruppo->first()?->customer?->company_name,
                'unita' => $gruppo->first()?->unitaBreve() ?? 'm³',
                'letture' => $gruppo->sortBy('data')->values(),
                'totali' => self::totali($gruppo),
            ])
            ->sortBy('comune')
            ->values()
            ->all();
    }

    /**
     * La riga di chiusura: somma SOLO le differenze di periodo.
     *
     * I contatori sono progressivi e sommarli non vuol dire niente — il
     * totale di una colonna di letture del contatore e' un numero senza
     * significato, ed e' esattamente quello che i vecchi fogli mettevano in
     * fondo.
     *
     * Null e non zero quando non c'e' NESSUN addendo: sum() su una
     * collezione vuota torna 0, e una casetta al primo rendiconto uscirebbe
     * con le celle vuote e in fondo "Totale 0", cioe' l'unico numero del
     * foglio direbbe al Comune che non e' stata erogata acqua.
     *
     * @param  Collection<int, LetturaCasetta>  $letture
     * @return array<string, ?float>
     */
    private static function totali(Collection $letture): array
    {
        $somma = function (callable $valore) use ($letture): ?float {
            $valori = $letture->map($valore)->filter(fn (?float $v): bool => $v !== null);

            return $valori->isEmpty() ? null : round($valori->sum(), 2);
        };

        return [
            'erogato' => $somma(fn (LetturaCasetta $l): ?float => $l->erogato()),
            'incasso' => $somma(fn (LetturaCasetta $l): ?float => $l->incassoPeriodo()),
            'venduto' => $somma(fn (LetturaCasetta $l): ?float => $l->vendutoPeriodo()),
            'scarto' => $somma(fn (LetturaCasetta $l): ?float => $l->scarto()),
        ];
    }
}
