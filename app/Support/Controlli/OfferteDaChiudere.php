<?php

namespace App\Support\Controlli;

use App\Models\Quote;
use App\Models\QuoteGroup;
use Illuminate\Database\Eloquent\Builder;

/**
 * Offerte che risultano aperte ma che dentro non hanno piu' niente in gioco.
 *
 * Un'offerta e' un contenitore: il gruppo (OFF-...) e le soluzioni a
 * confronto (PRV-...). I due livelli hanno due stati distinti, e possono
 * andare fuori sincrono: le soluzioni vengono chiuse una per una mentre il
 * gruppo resta "Inviato". Chi guarda l'elenco delle offerte aperte vede un
 * numero piu' alto del vero, e per accorgersene deve aprirle una a una.
 *
 * SUCCESSO DAVVERO. Il 24/12/2026 erano aperte dieci offerte. Tre di
 * queste — OFF-2026-0002 e 0003 (Westrafo, 39.000 euro in due) e
 * OFF-2026-0020 (Mass Bianchet) — avevano tutti i preventivi gia'
 * "rifiutato" e il gruppo fermo su "inviato". La piu' vecchia era li' da
 * 154 giorni. Le offerte davvero aperte erano sette, non dieci.
 *
 * PERCHE' L'ALLINEAMENTO AUTOMATICO NON BASTA. Dal 12/11/2026 (commit
 * 90555a7) Quote::booted() allinea il gruppo da solo: all'ultimo "rifiutato"
 * il gruppo diventa "rifiutato", al primo "accettato" diventa "scelto".
 * Quelle tre erano state chiuse a luglio e a ottobre, prima che quel codice
 * esistesse, e nessuno le ha piu' toccate. Ma restano due strade per cui un
 * disallineamento puo' nascere anche adesso:
 *
 *   - lo SCADUTO non ha nessun allineamento. Se le soluzioni scadono una a
 *     una il gruppo resta "Inviato" per sempre: non c'e' codice che lo
 *     chiuda, ne' una data del gruppo che possa passare;
 *   - una scrittura che non passa da Eloquent (import, correzione a mano sul
 *     database, update di massa) non fa scattare nessun evento del modello.
 *
 * Per questo il controllo guarda il RISULTATO e non la causa: un gruppo
 * "Inviato" in cui nessuna soluzione e' piu' in piedi — qualunque sia il
 * motivo, e qualunque sia il mix di rifiutate e scadute dentro.
 *
 * PERCHE' NON LO SISTEMA DA SOLO. Un gruppo "Inviato" con tutte le
 * soluzioni scadute puo' voler dire due cose diverse: l'offerta e' morta,
 * oppure si sta per rimandarla con date nuove. Chiuderla d'ufficio
 * toglierebbe dall'elenco una trattativa ancora viva, che e' il danno
 * opposto a quello che questo controllo vuole evitare. La riga va in pagina,
 * la decisione resta a chi conosce il cliente.
 */
class OfferteDaChiudere
{
    /**
     * Gli stati in cui una soluzione e' ancora in gioco.
     *
     * Bozza compresa: una soluzione non ancora spedita e' comunque qualcosa
     * su cui si sta lavorando, e un'offerta che ne contiene una non e' da
     * chiudere.
     */
    private const SOLUZIONI_IN_PIEDI = [
        Quote::STATUS_BOZZA,
        Quote::STATUS_INVIATO,
    ];

    /**
     * La condizione, su una query qualsiasi.
     *
     * Solo i gruppi "inviato": una bozza di offerta non e' ancora in mano a
     * nessuno, e "scelto", "rifiutato" e "scaduto" sono gia' chiusi. Il
     * gruppo deve avere almeno una soluzione dentro, altrimenti entrerebbe
     * anche l'offerta vuota appena creata — che e' un'anomalia diversa e
     * non va confusa con questa.
     */
    public static function applica(Builder $query): Builder
    {
        return $query
            ->where('status', 'inviato')
            ->whereHas('quotes')
            ->whereDoesntHave('quotes', fn (Builder $q) => $q->whereIn('status', self::SOLUZIONI_IN_PIEDI));
    }

    /** @return Builder<QuoteGroup> */
    public static function query(): Builder
    {
        return self::applica(QuoteGroup::query());
    }

    public static function conta(): int
    {
        return self::query()->count();
    }
}
