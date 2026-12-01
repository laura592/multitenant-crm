<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quali voci di una fornitura NON fanno canone di assistenza (01/12/2026).
 *
 * Il canone Full/Easy e' una percentuale della fornitura della macchina, e
 * la regola scritta il 26/10/2026 dice che la manodopera resta fuori:
 * "l'installazione si paga una volta e non e' attrezzatura, e nessuno dei
 * due contratti la nomina fra le voci del calcolo"
 * (ContrattoAssistenza::opzioniDellaRiga).
 *
 * Il calcolo pero' la teneva dentro lo stesso, e il motivo non era la
 * regola: era il catalogo. L'esclusione guardava il tipo del prodotto
 * (TYPE_SERVICE), e "Installazione" a catalogo e' registrata come
 * `option`, non come `service`. Sul preventivo PRV-2026-0133 dell'Albergo
 * Al Sole quei 1.500 euro di installazione hanno gonfiato il canone di 150
 * euro l'anno, per sempre.
 *
 * Il tipo non si cambia -- "Installazione" sta nello slot degli accessori
 * del configuratore, ed e' da li' che la si mette in un preventivo:
 * spostarla fra i servizi la toglierebbe di mezzo mentre si vende.
 * Si segna invece sul prodotto se fa canone o no, che e' una cosa
 * commerciale e deve poterla cambiare l'ufficio da solo, senza passare da
 * un programmatore.
 *
 * Parte a `true` per tutti: la regola di oggi e' che la fornitura fa canone,
 * e le eccezioni sono poche e si scrivono qui sotto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'conta_nel_canone')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('conta_nel_canone')->default(true)->after('type');
            });
        }

        // L'unica eccezione di oggi: la manodopera di installazione, che la
        // regola del 26/10 gia' voleva fuori. Il trattamento acqua e la
        // pompa restano DENTRO, perche' il 26/10 e' stato deciso cosi' --
        // "sono fornitura di quella macchina, quindi fanno base". Se la
        // decisione cambia, si toglie la spunta dalla scheda del prodotto.
        // "Installazione" secca, cioe' la posa. NON i "Kit prima
        // installazione forno CHEFTOP-X / MIND.Maps": quelli sono pezzi, si
        // consegnano e restano li', e un pezzo fa canone come gli altri.
        // Un `like %installazione%` li prendeva tutti e tre.
        DB::table('products')
            ->where('name', 'like', '%nstallazione%')
            ->where('name', 'not like', '%Kit%')
            ->where('type', '!=', 'machine')
            ->update(['conta_nel_canone' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'conta_nel_canone')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('conta_nel_canone');
            });
        }
    }
};
