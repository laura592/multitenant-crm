<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il contratto di assistenza nasce prima della firma (04/12/2026).
 *
 * La tabella era fatta per i contratti gia' rientrati firmati, e il form lo
 * diceva fin dal titolo: "Registra un contratto firmato". Ma il giro vero e'
 * un altro (Laura, 04/12/2026): si guarda com'e' fatta la macchina, si
 * vedono i due canoni -- Full al 10%, Easy al 5% -- si mandano TUTTE E DUE
 * le bozze, e il cliente sceglie quale rimandare indietro firmata.
 *
 * Perche' queste colonne:
 *
 *   - `descrizione` e `configurazione`: finora la base di listino era un
 *     numero scritto a mano in una casella, e il conto da cui usciva non
 *     stava da nessuna parte. Sul contratto di Menardi i 14.465 euro sono
 *     sei voci di listino Franke sommate; chi riapre il contratto fra due
 *     anni deve poterle rileggere, non fidarsi del totale. E' la stessa
 *     idea del noleggio operativo, dove il canone si ricostruisce dagli
 *     ingredienti e non si scrive a mano.
 *
 *   - `proposta_inviata_il`: quando sono partite le due bozze. Senza, una
 *     proposta mandata e una mai mandata si assomigliano troppo.
 *
 *   - `tipo` e `canone` diventano NULLABILI: finche' il cliente non sceglie,
 *     il contratto non ha un tipo. Obbligarli voleva dire sapere in anticipo
 *     quale dei due sarebbe tornato indietro.
 *
 * Non si aggiunge una colonna "stato": bozza, proposto e firmato si leggono
 * gia' da `proposta_inviata_il` e `firmato_il`, e una terza copia della
 * stessa informazione e' la prima a disallinearsi. Vedi
 * ContrattoAssistenza::stato(), che per la stessa ragione non salva ne' la
 * scadenza ne' il capolinea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contratti_assistenza', function (Blueprint $table) {
            $table->string('descrizione')->nullable()->after('quote_product_id');
            $table->json('configurazione')->nullable()->after('base_listino');
            $table->date('proposta_inviata_il')->nullable()->after('decorrenza');
        });

        // In due passaggi: cambiare il tipo di una colonna e aggiungerne
        // altre nella stessa chiamata fa litigare doctrine/dbal su MySQL.
        Schema::table('contratti_assistenza', function (Blueprint $table) {
            $table->string('tipo', 20)->nullable()->change();
            $table->decimal('canone', 10, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('contratti_assistenza', function (Blueprint $table) {
            $table->dropColumn(['descrizione', 'configurazione', 'proposta_inviata_il']);
        });
    }
};
