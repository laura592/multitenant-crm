<?php

use App\Filament\Actions\ConfigureMachineAction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le sezioni di configurazione delle macchine, in italiano (01/12/2026).
 *
 * Meta' catalogo aveva le etichette in inglese -- Addon su 33 prodotti,
 * License su 33, Powder su 30, Grinder su 27, Steam su 18, Cooling Unit su
 * 15 -- e l'altra meta' le stesse sezioni gia' in italiano. Due nomi diversi
 * per la stessa sezione fanno sembrare diverse due macchine che diverse non
 * sono, ed e' quello che si nota aprendo una A300 dopo una Mytico.
 *
 * Il nome giusto non si decide qui: si prende da
 * ConfigureMachineAction::KNOWN_SLOTS, che e' l'elenco con cui il
 * configuratore intitola i suoi passi da sempre. Finora quei titoli e le
 * etichette salvate sui prodotti erano due cose scollegate, e infatti il
 * venditore vedeva "Macinacaffe'" nel configuratore e "Grinder" nella scheda
 * del prodotto.
 *
 * Tocca solo le etichette con cui si chiama una sezione, non i prodotti che
 * ci stanno dentro ne' i preventivi gia' fatti: un preventivo salva le righe
 * scelte, non il titolo del passo da cui sono state scelte.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_option_slots')) {
            return;
        }

        foreach (ConfigureMachineAction::KNOWN_SLOTS as $slotName => $etichetta) {
            DB::table('product_option_slots')
                ->where('slot_name', $slotName)
                ->where(function ($query) use ($etichetta) {
                    $query->where('label', '!=', $etichetta)->orWhereNull('label');
                })
                ->update(['label' => $etichetta, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Non si torna indietro: l'inglese non era una scelta, era il nome
        // con cui le righe sono nate dagli import dei listini Franke, e
        // rimetterlo vorrebbe dire sapere quali righe ce l'avevano -- cosa
        // che questa migrazione non salva apposta, perche' non serve a
        // nessuno.
    }
};
