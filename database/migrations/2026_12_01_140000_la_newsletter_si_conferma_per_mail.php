<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le iscrizioni alla newsletter in attesa di conferma (01/12/2026).
 *
 * Fino a oggi un'iscrizione dal campo in fondo al sito diventava subito
 * consenso marketing su un'anagrafica, e di li' finiva su Brevo entro
 * un'ora. Dal 03/11, da quando il campo esiste, le iscrizioni sono state in
 * tutto UNA: un bot ("Artem", alekgiv81@mail.ru, 01/12 alle 09:42), che e'
 * arrivato fino a dentro la lista di marketing.
 *
 * Adesso l'iscrizione aspetta qui finche' non si clicca il link ricevuto per
 * mail: i bot non aprono la posta della vittima. E' anche il modo corretto
 * di raccogliere un consenso — un'iscrizione fatta con l'indirizzo di un
 * altro non e' un consenso di nessuno, ed e' il genere di cosa per cui Brevo
 * sospende un account.
 *
 * Perche' una tabella a parte e non una colonna sul cliente: un'anagrafica
 * non deve nascere da un indirizzo che nessuno ha ancora dimostrato di
 * possedere. Qui le righe non confermate restano da sole, e non sporcano
 * l'elenco clienti.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('iscrizioni_newsletter')) {
            return;
        }

        Schema::create('iscrizioni_newsletter', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('nome')->nullable();
            // L'URL della pagina da cui e' partita. Vale come indizio: una
            // persona vera arriva da un indirizzo completo
            // ("https://www.alexcaffe.com/contatti?..."), il bot del 01/12
            // da "http://alexcaffe.com" nudo.
            $table->string('origine', 2048)->nullable();
            // L'id della submission lato sito: e' la chiave di idempotenza,
            // il job del sito puo' riprovare quanto vuole senza mandare due
            // mail di conferma.
            $table->string('external_id')->unique();
            $table->timestamp('richiesta_il');
            // Quando e' partita la mail di conferma. Serve a non diventare
            // noi lo strumento dello spam: chi riempie il form con
            // l'indirizzo di un altro non deve poter riempire la casella di
            // quell'altro di mail nostre.
            $table->timestamp('mail_inviata_il')->nullable();
            $table->timestamp('confermata_il')->nullable();
            // L'anagrafica nata (o aggiornata) alla conferma. NULL finche'
            // nessuno ha cliccato: e' il punto di tutta la tabella.
            $table->foreignUuid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            // "Ho gia' scritto a questo indirizzo di recente?" e "quali sono
            // rimaste in attesa?": le due uniche domande che si fanno qui.
            $table->index(['email', 'mail_inviata_il']);
            $table->index(['tenant_id', 'confermata_il']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iscrizioni_newsletter');
    }
};
