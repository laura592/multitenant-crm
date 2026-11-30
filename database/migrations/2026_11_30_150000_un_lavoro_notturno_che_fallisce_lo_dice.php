<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il registro dei lavori automatici che sono andati male (30/11/2026).
 *
 * Il 15 e il 16 novembre tredici giri notturni sono falliti di fila e
 * nessuno l'ha saputo per giorni: l'unica traccia era un
 * "Scheduled command [...] failed with exit code [1]" nel log di giornata —
 * e sul 16 nemmeno quello, perche' il file di quel giorno era di proprieta'
 * di www-data e il cron, che gira come deploy, non ci poteva scrivere.
 *
 * Perche' una tabella e non il log: un log si legge solo se qualcuno lo
 * apre, e queste righe servono a due cose che il file non sa fare — dire
 * "da quanti giorni e' rotto" (il log di giornata dura 14 giorni, e i
 * fallimenti si contano fra giorni diversi) e ricordare cosa e' GIA' stato
 * segnalato, che e' l'unico modo di avvisare una volta per guasto invece di
 * una volta per giro (brevo:sincronizza-consensi fallisce ogni ora: sarebbe
 * una mail all'ora).
 *
 * Non si lega a nessun tenant: uno scheduler e' della macchina, non
 * dell'azienda, e quando fallisce spesso e' proprio prima di sapere per
 * quale tenant stesse girando.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lavori_notturni_falliti')) {
            Schema::create('lavori_notturni_falliti', function (Blueprint $table) {
                $table->id('id');
                // Il nome artisan nudo ("brevo:sincronizza-consensi"), che e'
                // la chiave con cui si raggruppa un guasto nel tempo.
                $table->string('comando', 120);
                // La riga intera com'e' stata lanciata, opzioni comprese: un
                // comando puo' essere schedulato due volte con argomenti
                // diversi (le partite aperte girano alle 05:30 e alle 14:00)
                // e quando a fallire e' il parsing delle opzioni la riga e'
                // l'unica cosa che spiega il perche'.
                $table->text('riga')->nullable();
                $table->timestamp('avvenuto_il');
                $table->integer('exit_code')->nullable();
                // Quello che il comando ha stampato prima di morire: e' il
                // "perche'". Senza, resta "exit code 1", che non si puo'
                // mandare a nessuno.
                $table->text('motivo')->nullable();
                // Quando questo fallimento e' finito in un avviso. NULL =
                // mai segnalato, ed e' il filtro su cui lavora
                // lavori:controlla.
                $table->timestamp('segnalato_il')->nullable();
                // Quando lo stesso comando e' tornato a girare bene. Serve a
                // distinguere "e' rotto adesso" da "ha fatto un buco e si e'
                // ripreso": il minuto in cui si rilascia una versione nuova
                // queue:work muore una volta e riparte subito dopo, e un
                // avviso per quello sarebbe rumore a ogni deploy.
                $table->timestamp('rientrato_il')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->index(['comando', 'avvenuto_il'], 'lavori_notturni_falliti_comando_avvenuto_il_index');
                // Le due domande che si fanno sempre: "cosa e' rotto adesso"
                // e "cosa non e' ancora stato detto a nessuno".
                $table->index(['comando', 'rientrato_il'], 'lavori_notturni_falliti_comando_rientrato_il_index');
                $table->index(['segnalato_il'], 'lavori_notturni_falliti_segnalato_il_index');
            });
        }

        if (! Schema::hasColumn('tenants', 'notify_lavori_notturni_emails')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->json('notify_lavori_notturni_emails')->nullable()->after('notify_gestionale_sync_failed_emails');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lavori_notturni_falliti');

        if (Schema::hasColumn('tenants', 'notify_lavori_notturni_emails')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->dropColumn('notify_lavori_notturni_emails');
            });
        }
    }
};
