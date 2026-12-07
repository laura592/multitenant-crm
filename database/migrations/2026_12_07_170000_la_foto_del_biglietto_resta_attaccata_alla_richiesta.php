<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La foto del biglietto resta attaccata alla richiesta (07/12/2026).
 *
 * La pagina "Nuovo contatto da biglietto" faceva scattare la foto, la
 * leggeva e poi la lasciava nello storage senza che nulla la nominasse: un
 * file orfano. Ma il biglietto E' la prova di cosa c'era scritto, e serve
 * proprio nei casi in cui il riconoscimento sbaglia — un cellulare con una
 * cifra storta si scopre solo riguardando la foto.
 *
 * Sta sulla richiesta e non sul cliente perche' il biglietto e' il momento
 * in cui quel contatto e' nato: lo stesso cliente puo' lasciarne un altro
 * fra due anni, con numeri diversi, e sono due fatti distinti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('information_requests', function (Blueprint $table) {
            $table->string('foto_biglietto')->nullable()->after('raw_payload');
        });
    }

    public function down(): void
    {
        Schema::table('information_requests', function (Blueprint $table) {
            $table->dropColumn('foto_biglietto');
        });
    }
};
