<?php

namespace App\Support\Controlli;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;

/**
 * I clienti che hanno gia' un lavoro in ballo e non hanno ne' P.IVA ne'
 * codice fiscale: non si possono mandare in Eureka, quindi non si puo'
 * fatturare quello che e' gia' stato fatto.
 *
 * IL PUNTO DELICATO: "senza dati fiscali" da solo contava 954 anagrafiche
 * (24/11/2026). Sono i lead arrivati dal sito e i 101 soci ABA: un dato
 * fiscale non ce l'hanno perche' non l'hanno mai avuto, e per ora va bene
 * cosi'. Un numero cosi' grande non e' un controllo, e' uno sfondo. Il
 * segnale e' la contraddizione: gli abbiamo gia' fatto un preventivo o un
 * rapportino e non sappiamo a chi intestarlo.
 *
 * SECONDA STRETTA (23/12/2026): fuori anche chi ha un PAGANTE con i dati
 * fiscali. Una sede operativa — il chiosco, l'albergo dentro la societa' —
 * la P.IVA non ce l'ha e non deve averla: la fattura va al gestore, e
 * invoiceRecipient() sa gia' dove mandarla. Segnalarla come problema
 * significa chiedere a qualcuno di cercare un dato che non esiste.
 * Misurato in produzione: su 204 segnalati, 121 erano coperti da un
 * pagante (70 col pagante in scheda, 51 col pagante sulla singola
 * macchina), e fra questi i clienti con PIU' lavoro di tutti — Sutto
 * Caffe' con 71 rapportini, Hotel Beau Rivage con 59. Restano 83 scoperti
 * per davvero, e il piu' grosso ha 7 rapportini.
 *
 * QUELLO CHE QUESTO CONTROLLO NON E': non e' "lavoro che non si puo'
 * fatturare". Verificato il 23/12/2026 interrogando Eureka: 1.771
 * rapportini su 1.778 di questi clienti risultano gia' in_gestionale, e
 * sulle anagrafiche Eureka corrispondenti partita_iva e codice_fiscale
 * sono null tanto quanto qui — il dato non manca solo al CRM, non esiste
 * da nessuna parte, e il gestionale le schede le accetta lo stesso. Il
 * nodo e' a valle, quando si emette la fattura elettronica.
 */
class ClientiSenzaDatiFiscali
{
    /**
     * La condizione, su una query qualsiasi.
     *
     * Esiste separata da query() perche' la stessa condizione serve al
     * conteggio della scheda e al filtro della tabella clienti: se fossero
     * due query scritte due volte, il giorno in cui una cambia il numero
     * sulla scheda e le righe nell'elenco smettono di combaciare, ed e'
     * peggio di non avere il filtro.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public static function applica(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $q) => self::senzaDatiFiscali($q))
            ->where(fn (Builder $q) => $q->whereHas('quotes')->orWhereHas('serviceReports'))
            // Il pagante in scheda…
            ->whereDoesntHave('billingCustomer', fn (Builder $q) => self::conDatiFiscali($q))
            // …oppure quello della singola macchina: una sede puo' avere il
            // gestore scritto solo sull'impianto, non sull'anagrafica.
            ->whereDoesntHave(
                'installedMachineUnits.billingCustomer',
                fn (Builder $q) => self::conDatiFiscali($q),
            );
    }

    /**
     * Niente P.IVA e niente codice fiscale.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    private static function senzaDatiFiscali(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->whereNull('vat_number')->orWhereRaw("TRIM(vat_number) = ''"))
            ->where(fn (Builder $q) => $q->whereNull('tax_code')->orWhereRaw("TRIM(tax_code) = ''"));
    }

    /**
     * Almeno uno dei due: tanto basta per intestare una fattura.
     *
     * Il tipo e' largo di proposito: whereDoesntHave() passa al closure il
     * builder della relazione, che PHPStan vede come Builder<Model> anche
     * quando la relazione porta a un Customer.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<covariant \Illuminate\Database\Eloquent\Model>
     */
    private static function conDatiFiscali(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereRaw("TRIM(COALESCE(vat_number, '')) <> ''")
            ->orWhereRaw("TRIM(COALESCE(tax_code, '')) <> ''"));
    }

    /** @return Builder<Customer> */
    public static function query(): Builder
    {
        return self::applica(Customer::query());
    }
}
