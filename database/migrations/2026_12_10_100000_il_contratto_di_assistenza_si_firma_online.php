<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il contratto di assistenza si firma online, come i preventivi (10/12/2026).
 *
 * Fino a qui tornava stampato, firmato a penna e scansionato: Kopac e Milar
 * sono rientrati cosi', e la scansione andava caricata a mano. Adesso nella
 * mail delle bozze c'e' un link: il cliente sceglie Full o Easy e firma due
 * volte — l'accettazione e il riquadro degli artt. 1341-1342 — e il PDF
 * firmato si archivia da solo.
 *
 * Le colonne della firma stanno sul contratto, non in una tabella a parte:
 * un contratto si firma una volta sola, e una seconda firma e' un contratto
 * nuovo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contratti_assistenza', function (Blueprint $table) {
            $table->string('public_token', 64)->nullable()->unique()->after('note');
            $table->timestamp('client_first_viewed_at')->nullable()->after('public_token');
            $table->timestamp('client_last_viewed_at')->nullable()->after('client_first_viewed_at');
            $table->unsignedInteger('client_view_count')->default(0)->after('client_last_viewed_at');

            $table->timestamp('firmato_online_at')->nullable()->after('client_view_count');
            $table->string('firma_nome', 120)->nullable()->after('firmato_online_at');
            $table->string('firma_luogo', 120)->nullable()->after('firma_nome');
            $table->string('firma_path')->nullable()->after('firma_luogo');
            $table->string('firma_clausole_path')->nullable()->after('firma_path');
            $table->string('firmato_pdf_path')->nullable()->after('firma_clausole_path');
            $table->string('firmato_pdf_sha256', 64)->nullable()->after('firmato_pdf_path');
            $table->string('firma_ip', 45)->nullable()->after('firmato_pdf_sha256');
            $table->string('firma_user_agent', 500)->nullable()->after('firma_ip');
        });
    }

    public function down(): void
    {
        Schema::table('contratti_assistenza', function (Blueprint $table) {
            $table->dropUnique(['public_token']);
            $table->dropColumn([
                'public_token', 'client_first_viewed_at', 'client_last_viewed_at', 'client_view_count',
                'firmato_online_at', 'firma_nome', 'firma_luogo', 'firma_path', 'firma_clausole_path',
                'firmato_pdf_path', 'firmato_pdf_sha256', 'firma_ip', 'firma_user_agent',
            ]);
        });
    }
};
