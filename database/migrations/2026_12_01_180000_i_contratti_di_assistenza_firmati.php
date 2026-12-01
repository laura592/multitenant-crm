<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I contratti di assistenza Full-Service ed Easy-Service, quelli veri
 * (01/12/2026).
 *
 * Fino a oggi un contratto esisteva solo come una colonna dentro una riga di
 * preventivo: si sceglieva il tipo sulla macchina, il programma calcolava il
 * canone e stampava il PDF da far firmare. Poi finiva li'. Un preventivo
 * accettato nessuno lo riapre piu', quindi non c'era modo di sapere quali
 * contratti fossero attivi, dove fosse finita la copia firmata, ne' quando
 * tornare a fatturare il canone -- che si paga OGNI ANNO.
 *
 * Il contratto nasce quando torna indietro firmato, non quando si accetta il
 * preventivo (Laura, 01/12/2026). Finche' la carta non rientra non c'e'
 * niente da fatturare e niente da rinnovare: una riga creata all'accettazione
 * sarebbe un contratto che forse non esiste.
 *
 * Cosa dicono i due contratti dell'ufficio, e perche' queste colonne:
 *   - durata annuale dalla DATA DI ATTIVAZIONE (art. 2) -> `decorrenza`;
 *   - il Full si rinnova in automatico salvo disdetta scritta, fino a un
 *     massimo di CINQUE anni (art. 11 e art. 2) -> la scadenza e il
 *     capolinea si calcolano, non si salvano;
 *   - la disdetta vale solo per PEC o raccomandata A/R (art. 11) ->
 *     `disdetto_il` e `disdetta_mezzo`;
 *   - il canone e' una percentuale del listino RRP in vigore ALLA STIPULA e
 *     a ogni rinnovo -> `canone` e `base_listino` sono una fotografia del
 *     giorno della firma, non un calcolo da rifare;
 *   - l'ultima pagina ha DUE firme, e la seconda (artt. 1341-1342 c.c.)
 *     e' quella che tiene in piedi il rinnovo automatico, gli interessi di
 *     mora e il foro -> `doppia_firma`, perche' un contratto con una firma
 *     sola e' un contratto diverso e chi lo guarda deve saperlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contratti_assistenza')) {
            return;
        }

        Schema::create('contratti_assistenza', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();

            // Chi ha firmato, cioe' chi paga il canone.
            $table->foreignUuid('customer_id')->constrained()->restrictOnDelete();
            // La macchina coperta. Nullable: una macchina venduta puo' essere
            // ancora da censire quando il contratto rientra firmato, e un
            // contratto senza matricola vale comunque piu' di nessun
            // contratto.
            $table->foreignUuid('machine_unit_id')->nullable()->constrained('machine_units')->nullOnDelete();

            // Da dove nasce. Serve a ritrovare il conto del canone: la riga
            // di preventivo e' l'unica che sa di quali optional era fatta la
            // base.
            $table->foreignUuid('quote_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('quote_product_id')->nullable()->constrained('quote_products')->nullOnDelete();

            $table->string('tipo', 20);
            $table->decimal('canone', 10, 2);
            $table->decimal('base_listino', 10, 2)->nullable();

            $table->date('decorrenza');
            $table->date('firmato_il')->nullable();
            $table->boolean('doppia_firma')->default(false);
            $table->string('copia_firmata_path')->nullable();

            $table->date('disdetto_il')->nullable();
            $table->string('disdetta_mezzo', 30)->nullable();

            // Fino a quando il canone e' stato fatturato. E' la colonna che
            // risponde alla domanda per cui esiste questa pagina.
            $table->date('fatturato_fino_al')->nullable();

            $table->text('note')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'decorrenza']);
            $table->index(['tenant_id', 'disdetto_il']);
            $table->index('machine_unit_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contratti_assistenza');
    }
};
