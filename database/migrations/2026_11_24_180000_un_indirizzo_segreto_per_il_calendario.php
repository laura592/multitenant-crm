<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il gettone con cui si sottoscrive il calendario del CRM in Outlook
 * (24/11/2026).
 *
 * Il feed .ics non puo' passare dal login: Outlook lo scarica da solo, in
 * background, senza nessuno davanti allo schermo che possa autenticarsi.
 * L'unica chiave praticabile e' un indirizzo lungo e impossibile da
 * indovinare — e' cosi' che lo fanno Google Calendar e Outlook stesso.
 *
 * Sta sull'utente e non sul tenant perche' si deve poter revocare per una
 * persona sola: chi se ne va di casa con il link nel telefono continuerebbe
 * a vedere l'agenda per sempre. Rigenerarlo spegne il vecchio all'istante.
 *
 * Nullable: si crea alla prima richiesta del link, non per tutti in
 * anticipo. Un gettone che nessuno ha chiesto e' solo un'altra cosa che
 * puo' uscire di casa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('calendar_token', 64)->nullable()->unique()->after('remember_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('calendar_token');
        });
    }
};
