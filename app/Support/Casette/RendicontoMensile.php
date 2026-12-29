<?php

namespace App\Support\Casette;

use App\Models\LetturaCasetta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Le letture di una casetta divise per mese, con il totale di ogni mese.
 *
 * Il rendiconto va al Comune mese per mese (Laura, 29/12/2026): il tecnico
 * passa tre o quattro volte al mese, e un foglio con un totale solo in fondo
 * costringeva a rifare le somme a mano per sapere quanto e' stato erogato a
 * novembre e quanto a dicembre. I passaggi restano tutti, perche' sono la
 * prova che pulizia, sanificazione, CO2 e filtro sono stati fatti: cambia che
 * adesso sono divisi per mese e ogni mese chiude con il suo totale.
 *
 * Raggruppare per mese NON tocca i conti delle singole righe: la differenza
 * di periodo si calcola sulla lettura precedente cercata nel database
 * (LetturaCasetta::precedente()), non su quella che precede nell'elenco. La
 * prima riga di dicembre continua a misurare rispetto all'ultimo passaggio di
 * novembre, come deve.
 *
 * Questa classe sta qui e non dentro l'export o il PDF perche' i due formati
 * devono dire la stessa cosa: se i totali li calcolasse ognuno per conto suo,
 * prima o poi direbbero due numeri diversi per lo stesso mese.
 */
final class RendicontoMensile
{
    /**
     * @param  Collection<int, LetturaCasetta>  $letture  di UNA sola casetta
     * @return array<int, array{etichetta: string, chiave: string, letture: Collection<int, LetturaCasetta>, totali: array<string, ?float>, conteggi: array<string, int>}>
     */
    public static function perMese(Collection $letture): array
    {
        return $letture
            ->sortBy([['data', 'asc'], ['created_at', 'asc']])
            ->groupBy(fn (LetturaCasetta $l): string => $l->data->format('Y-m'))
            ->map(fn (Collection $mese, string $chiave): array => [
                'chiave' => $chiave,
                'etichetta' => self::etichetta($chiave),
                'letture' => $mese->values(),
                'totali' => self::totali($mese),
                'conteggi' => self::conteggi($mese),
            ])
            ->sortKeys()
            ->values()
            ->all();
    }

    /** "2026-11" diventa "Novembre 2026". */
    public static function etichetta(string $chiave): string
    {
        return ucfirst(Carbon::createFromFormat('Y-m', $chiave)->translatedFormat('F Y'));
    }

    /**
     * Somma SOLO le differenze di periodo.
     *
     * I contatori sono progressivi e sommarli non vuol dire niente: il totale
     * di una colonna di letture del contatore e' un numero senza significato,
     * ed e' esattamente quello che i vecchi fogli di calcolo mettevano in
     * fondo.
     *
     * Null e non zero quando non c'e' NESSUN addendo: sum() su una collezione
     * vuota torna 0, e una casetta al primo rendiconto — una lettura sola,
     * nessuna precedente — uscirebbe con le celle vuote e in fondo "Totale 0",
     * cioe' l'unico numero del foglio direbbe al Comune che non e' stata
     * erogata acqua. Una casella vuota si chiede, uno zero si fattura.
     *
     * @param  Collection<int, LetturaCasetta>  $letture
     * @return array<string, ?float>
     */
    public static function totali(Collection $letture): array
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

    /**
     * Quante volte e' stata fatta ogni manutenzione. Al Comune interessa il
     * conteggio, non il dettaglio: "a novembre sanificata una volta".
     *
     * @param  Collection<int, LetturaCasetta>  $letture
     * @return array<string, int>
     */
    public static function conteggi(Collection $letture): array
    {
        return [
            'passaggi' => $letture->count(),
            'controllo_pulizia' => $letture->where('controllo_pulizia', true)->count(),
            'sanificazione' => $letture->where('sanificazione', true)->count(),
            'ricarica_co2' => $letture->where('ricarica_co2', true)->count(),
            'sostituzione_filtro' => $letture->where('sostituzione_filtro', true)->count(),
        ];
    }
}
