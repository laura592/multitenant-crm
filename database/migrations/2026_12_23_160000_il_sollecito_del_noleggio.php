<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distingue, fra gli invii di un noleggio, il contratto dal sollecito.
 *
 * Serve a contare: "da quanto tace" riparte anche da un sollecito, ma
 * "quando gli abbiamo mandato il contratto" no — altrimenti la mail che
 * chiede una risposta sposterebbe la data del documento, e al telefono si
 * direbbe "come da nostra mail del..." citando il promemoria invece della
 * proposta. Stessa distinzione che i preventivi fanno con
 * quote_emails.tipo.
 *
 * Il default e' 'contratto' perche' tutti gli invii fatti finora lo sono:
 * il sollecito dei noleggi nasce oggi.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('noleggio_emails', 'tipo')) {
            return;
        }

        Schema::table('noleggio_emails', function (Blueprint $table) {
            $table->string('tipo', 20)->default('contratto')->after('user_id');
            // Si legge sempre insieme al noleggio ("gli ultimi solleciti di
            // questo contratto"), mai da solo.
            $table->index(['noleggio_id', 'tipo'], 'noleggio_emails_noleggio_id_tipo_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('noleggio_emails', 'tipo')) {
            return;
        }

        Schema::table('noleggio_emails', function (Blueprint $table) {
            $table->dropIndex('noleggio_emails_noleggio_id_tipo_index');
            $table->dropColumn('tipo');
        });
    }
};
