<?php

namespace App\Support\Controlli;

use App\Models\MaintenanceSchedule;
use Illuminate\Database\Eloquent\Builder;

/**
 * I piani fermi per la stagione che nessuno ha detto quando riaprire.
 *
 * La pausa stagionale puo' avere una data di fine (il piano riparte da
 * solo quel giorno) oppure no (resta fermo finche' qualcuno lo riapre a
 * mano). Il 23/12/2026, su 86 piani lavaggio in pausa, soltanto 14 avevano
 * una data: gli altri 72 aspettano che se ne ricordi una persona. Un piano
 * in pausa esce apposta da ogni elenco — digest del lunedi', scaduti,
 * widget "in scadenza" — quindi se a marzo nessuno ci pensa, quegli
 * impianti attraversano tutta la stagione senza che nulla li nomini. E'
 * lo stesso meccanismo di PianiSenzaCadenza, solo rimandato alla
 * primavera.
 *
 * PERCHE' NON UNA DATA MESSA DA NOI. Chiedere al CRM di indovinare quando
 * un locale riapre e' lo stesso errore della cadenza indovinata: la
 * riapertura la decide il cliente, non lo storico. «non so se vanno
 * riaperti o no» (Laura, 23/12/2026) e' la risposta giusta a dicembre, non
 * un'incertezza da risolvere: a dicembre non si puo' sapere.
 *
 * PERCHE' NON "il tecnico e' passato di recente". Era il primo criterio
 * provato, e i dati lo hanno smentito: su Bar Miki la pausa e' del
 * 21/12/2026 e l'ultimo intervento e' del 21/12/2026, lo stesso giorno.
 * Ovvio col senno di poi — il tecnico va a CHIUDERE l'impianto, scrive il
 * rapportino, e in quell'occasione i piani vengono messi in pausa. Quel
 * rapportino e' la chiusura, non la prova di una riapertura, e un controllo
 * costruito cosi' avrebbe segnalato 17 piani appena chiusi come «da
 * riaprire».
 *
 * COSA FA ALLORA: suona a stagione aperta. Da marzo a ottobre mette in
 * pagina i piani senza data di riapertura, perche' quello e' il periodo in
 * cui la domanda ha senso; da novembre a febbraio conta zero, perche' in
 * inverno e' giusto che siano fermi. Non decide niente: fa in modo che la
 * decisione arrivi davanti a qualcuno nel mese in cui si puo' prendere.
 */
class PianiDaRiaprire
{
    /** I mesi in cui la domanda ha senso: la stagione e' aperta. */
    private const MESI_DI_STAGIONE = [3, 4, 5, 6, 7, 8, 9, 10];

    /**
     * La condizione, su una query qualsiasi.
     *
     * In pausa senza una data che li faccia ripartire: con una data il
     * piano si riapre da solo e non manca niente a nessuno. La data gia'
     * passata non entra qui perche' inPausa() la considera gia' finita.
     */
    public static function applica(Builder $query): Builder
    {
        return $query
            ->where('type', MaintenanceSchedule::TYPE_LAVAGGIO)
            ->where('status', MaintenanceSchedule::STATUS_ATTIVO)
            ->where('in_pausa', true)
            ->whereNull('in_pausa_fino_al');
    }

    /** @return Builder<MaintenanceSchedule> */
    public static function query(): Builder
    {
        return self::applica(MaintenanceSchedule::query());
    }

    /**
     * Siamo nel periodo in cui vale la pena chiederselo?
     *
     * Fuori stagione il controllo resta in pagina e dice zero: lo zero qui
     * non e' "non ci sono piani fermi", e' "e' inverno, e' giusto cosi'" —
     * per questo il testo dello zero lo dice.
     */
    public static function inStagione(): bool
    {
        return in_array((int) now()->format('n'), self::MESI_DI_STAGIONE, true);
    }

    public static function conta(): int
    {
        return self::inStagione() ? self::query()->count() : 0;
    }
}
