<?php

namespace App\Support\Clienti;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;

/**
 * Chi, fra le 2.517 anagrafiche, ha ancora qualcosa a che fare con noi.
 *
 * IL PROBLEMA. Al 23/12/2026 il CRM tiene 2.517 clienti, ma solo 357 hanno
 * una macchina installata e 216 un intervento nell'ultimo anno: 1.991 non
 * hanno ne' un rapportino ne' un preventivo. Sono anagrafiche arrivate
 * dall'importazione di Eureka, non errori — solo, pesano su ogni ricerca e
 * ogni elenco, e cercare un cliente vuol dire scorrere nove schede morte
 * per trovarne una viva.
 *
 * COSA VUOL DIRE ATTIVO. Non "ha comprato di recente": un filo qualunque
 * che lo lega al lavoro, anche vecchio. Una macchina installata, un
 * rapportino, un preventivo, un noleggio, un lavaggio, una richiesta
 * informazioni, o il fatto di pagare per qualcun altro.
 *
 * QUELL'ULTIMO CASO NON E' UN DETTAGLIO. Un gestore che ha messo le
 * macchine in comodato presso i suoi chioschi non ha niente di suo: niente
 * macchine installate, niente rapportini (stanno sul chiosco, dove si
 * lavora davvero), spesso nemmeno un preventivo. Guardando solo le prime
 * sei condizioni finirebbe fra i fermi — cioe' si metterebbe a dormire
 * l'anagrafica a cui si mandano le fatture.
 *
 * NESSUNO CANCELLA NIENTE. "Fermo" e' una risposta a una domanda, non uno
 * stato sul cliente: serve a non vederli per difetto negli elenchi e a
 * sapere quali guardare quando si decide chi mettere a dormire su Eureka.
 */
class Attivita
{
    /**
     * Solo i clienti con un filo che li lega al lavoro.
     *
     * Un OR di EXISTS e non dei conteggi: a MySQL basta trovare UNA riga
     * per chiudere la pratica su quel cliente, mentre un COUNT le
     * conterebbe tutte per poi guardare solo se e' maggiore di zero.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public static function soloAttivi(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => self::condizioni($q));
    }

    /**
     * Solo i clienti senza nessun filo: l'elenco da cui si decide chi
     * mettere a dormire.
     *
     * whereNot() e non una whereDoesntHave per ogni relazione: la negazione
     * sta FUORI dall'OR, cosi' "fermo" e' esattamente il complemento di
     * "attivo". Scrivendo sette condizioni negate in AND si otterrebbe la
     * stessa cosa solo finche' nessuno aggiunge l'ottava senza accorgersi
     * di doverla negare.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public static function soloFermi(Builder $query): Builder
    {
        return $query->whereNot(fn (Builder $q) => self::condizioni($q));
    }

    /**
     * I sette fili, in OR.
     *
     * Le macchine fuse sono escluse di proposito: una matricola fusa in
     * un'altra non e' una macchina in piu' presso il cliente, e' la stessa
     * macchina contata due volte (vedi macchine:ripara-fusioni).
     *
     * @param  Builder<Customer>  $query
     */
    private static function condizioni(Builder $query): void
    {
        $query
            ->whereHas('installedMachineUnits', fn (Builder $q) => $q->whereNull('fusa_in_id'))
            ->orWhereHas('serviceReports')
            ->orWhereHas('quotes')
            ->orWhereHas('noleggi')
            ->orWhereHas('lavaggi')
            ->orWhereHas('informationRequests')
            // Paga per qualcun altro: o per un'anagrafica intera (il
            // gestore e i suoi chioschi) o per singole macchine (il
            // torrefattore e la macchina in comodato).
            ->orWhereHas('paidCustomers')
            ->orWhereHas('macchinePagate');
    }
}
