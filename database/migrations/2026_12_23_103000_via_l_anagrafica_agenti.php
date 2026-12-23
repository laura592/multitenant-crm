<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Via l'anagrafica agenti (23/12/2026).
 *
 * Era nata il 02/11/2026 per tenere scritto chi segue quale cliente. In
 * quasi due mesi non e' stato inserito un agente ne' assegnato un cliente:
 * l'informazione ha continuato a stare nella testa dell'ufficio, che e'
 * dove stava anche prima. Tolta su richiesta di Laura insieme alla pagina
 * e ai filtri.
 *
 * Si cancella solo se e' davvero vuota: se qualcuno nel frattempo ci avesse
 * messo dentro qualcosa, la migrazione si ferma invece di buttarlo via.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agenti')) {
            $agenti = DB::table('agenti')->count();
            $assegnati = Schema::hasColumn('customers', 'agente_id')
                ? DB::table('customers')->whereNotNull('agente_id')->count()
                : 0;

            if ($agenti > 0 || $assegnati > 0) {
                throw new RuntimeException(
                    "L'anagrafica agenti non e' vuota ({$agenti} agenti, {$assegnati} clienti assegnati): "
                    .'la cancellazione e\' ferma qui apposta. Prima si decide che fine fanno quei dati.'
                );
            }
        }

        if (Schema::hasColumn('customers', 'agente_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropIndex(['tenant_id', 'agente_id']);
                $table->dropColumn('agente_id');
            });
        }

        Schema::dropIfExists('agenti');
    }

    public function down(): void
    {
        Schema::create('agenti', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('nome');
            $table->string('zona')->nullable();
            $table->string('email')->nullable();
            $table->string('telefono')->nullable();
            $table->boolean('attivo')->default(true);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'nome']);
            $table->unique(['tenant_id', 'nome']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->uuid('agente_id')->nullable()->after('billing_customer_id');
            $table->index(['tenant_id', 'agente_id']);
        });
    }
};
