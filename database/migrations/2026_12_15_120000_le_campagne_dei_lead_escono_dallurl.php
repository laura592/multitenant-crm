<?php

use App\Support\Lead\Campagna;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I parametri di campagna escono dalla query string e diventano colonne
 * (15/12/2026).
 *
 * `origin_url` li contiene da sempre, ma e' un TEXT: per sapere quanti lead
 * arrivano da Google Ads bisognava aprirli uno a uno. Erano 7 su 24, e
 * nessuno lo sapeva.
 *
 * Le colonne vengono riempite all'indietro leggendo gli URL gia' salvati,
 * cosi' il confronto 2026 parte completo e non dal giorno della migrazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('information_requests', function (Blueprint $table) {
            $table->string('utm_source')->nullable()->after('origin_url');
            $table->string('utm_medium')->nullable()->after('utm_source');
            $table->string('utm_campaign')->nullable()->after('utm_medium');
            $table->string('utm_content')->nullable()->after('utm_campaign');
            $table->string('utm_term')->nullable()->after('utm_content');
            $table->string('click_id')->nullable()->after('utm_term');

            // L'indice serve al filtro "solo lead da campagna" e al
            // raggruppamento per sorgente nell'elenco richieste.
            $table->index(['tenant_id', 'utm_source'], 'information_requests_campagna_index');
        });

        DB::table('information_requests')
            ->whereNotNull('origin_url')
            ->orderBy('id')
            ->chunk(200, function ($richieste) {
                foreach ($richieste as $richiesta) {
                    $payload = json_decode((string) ($richiesta->raw_payload ?? '[]'), true);
                    $campagna = Campagna::daPayload(
                        is_array($payload) ? $payload : [],
                        $richiesta->origin_url,
                    );

                    if ($campagna->vuota()) {
                        continue;
                    }

                    DB::table('information_requests')
                        ->where('id', $richiesta->id)
                        ->update($campagna->colonne());
                }
            });
    }

    public function down(): void
    {
        Schema::table('information_requests', function (Blueprint $table) {
            $table->dropIndex('information_requests_campagna_index');
            $table->dropColumn(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'click_id']);
        });
    }
};
