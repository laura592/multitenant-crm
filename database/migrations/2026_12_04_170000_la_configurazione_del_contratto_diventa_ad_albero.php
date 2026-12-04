<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La configurazione del contratto da lista piatta ad albero (04/12/2026).
 *
 * Laura: "la macchina dovrebbe essere come i preventivi, elementi e sotto
 * elementi". Nel preventivo la macchina e' la riga base e le opzioni le
 * sono appese (parent_quote_product_id); sul contratto stavano invece tutte
 * sullo stesso piano, e in una configurazione da sette voci la macchina e
 * un paio di piedini si assomigliavano troppo.
 *
 * Qui si converte quello che c'e' gia': la voce con `perche` = "macchina"
 * diventa l'elemento, tutte le altre finiscono nelle sue `opzioni`. Tutti i
 * contratti a sistema hanno una macchina sola, quindi la conversione e'
 * senza ambiguita'.
 *
 * I NUMERI NON SI TOCCANO: `base_listino` e `canone` restano quelli che
 * sono. La somma e' la stessa — ContrattoAssistenza::voci() appiattisce
 * l'albero prima di sommare — e un canone gia' proposto a un cliente non
 * puo' cambiare perche' noi abbiamo spostato delle parentesi graffe.
 *
 * Senza voce "macchina" (una configurazione scritta tutta a mano) si
 * prende la prima come elemento: e' l'ordine in cui sono state scritte, e
 * la prima e' la macchina in tutti i casi visti. Non si indovina oltre.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('contratti_assistenza')->whereNotNull('configurazione')->get() as $contratto) {
            $voci = json_decode((string) $contratto->configurazione, true);

            if (! is_array($voci) || $voci === []) {
                continue;
            }

            // Gia' ad albero: una conversione due volte annidata le opzioni
            // dentro se stesse.
            if (array_key_exists('opzioni', $voci[0] ?? [])) {
                continue;
            }

            $iMacchina = null;

            foreach ($voci as $i => $voce) {
                if (($voce['perche'] ?? null) === 'macchina') {
                    $iMacchina = $i;
                    break;
                }
            }

            $iMacchina ??= 0;

            $macchina = $voci[$iMacchina];
            $macchina['perche'] = 'macchina';
            $macchina['opzioni'] = array_values(array_filter(
                $voci,
                fn ($chiave) => $chiave !== $iMacchina,
                ARRAY_FILTER_USE_KEY
            ));

            DB::table('contratti_assistenza')
                ->where('id', $contratto->id)
                ->update(['configurazione' => json_encode([$macchina])]);
        }
    }

    /**
     * Si torna alla lista piatta appiattendo l'albero, nello stesso ordine
     * in cui lo si era costruito.
     */
    public function down(): void
    {
        foreach (DB::table('contratti_assistenza')->whereNotNull('configurazione')->get() as $contratto) {
            $albero = json_decode((string) $contratto->configurazione, true);

            if (! is_array($albero) || $albero === []) {
                continue;
            }

            $piatte = [];

            foreach ($albero as $elemento) {
                $opzioni = $elemento['opzioni'] ?? [];
                unset($elemento['opzioni']);
                $piatte[] = $elemento;

                foreach ($opzioni as $opzione) {
                    $piatte[] = $opzione;
                }
            }

            DB::table('contratti_assistenza')
                ->where('id', $contratto->id)
                ->update(['configurazione' => json_encode($piatte)]);
        }
    }
};
