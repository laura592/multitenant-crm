<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo storico delle richieste di recensione su Google, una riga per invio.
 *
 * Stessa forma delle altre tabelle <entita>_emails del CRM, tenant compreso:
 * non c'e' una colonna tenant_id perche' il tenant e' gia' quello del
 * cliente, come per lettura_casetta_emails e quote_emails. Serve a sapere
 * a chi e' gia' stata chiesta e quando, perche' una recensione si chiede
 * una volta sola e chiederla due volte allo stesso cliente e' il modo piu'
 * rapido per farsi dire di no.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('richiesta_recensione_emails', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient_email');
            $table->string('cc_email')->nullable();
            $table->string('subject');
            $table->text('message')->nullable();
            $table->string('status')->default('sent');
            $table->text('error_message')->nullable();
            $table->timestamps();

            // La colonna "Recensione" nell'elenco clienti filtra su questi due.
            $table->index(['customer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('richiesta_recensione_emails');
    }
};
