<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Via gli ordini materiali.
 *
 * In sei mesi ne e' stato fatto uno: MAT-2026-0001 del 20/07/2026, fornitore
 * John Guest, 42 righe e nessun prezzo. Niente di piu', mai piu'. Laura il
 * 23/12/2026: "ordini materiali puoi anche cancellarlo".
 *
 * Non lascia niente in sospeso: le righe del log modifiche che puntavano a
 * questi due modelli erano ZERO (controllato in produzione prima di
 * scrivere), quindi la pagina "Log modifiche" non si trova davanti a una
 * classe che non esiste piu'.
 *
 * Il down() ricostruisce le tabelle ma non i dati: quell'unico ordine se ne
 * va per sempre, ed e' il motivo per cui questa migrazione si deploya solo
 * dopo un "si" esplicito.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Prima le righe: hanno la chiave esterna verso la testata.
        Schema::dropIfExists('material_order_items');
        Schema::dropIfExists('material_orders');
    }

    public function down(): void
    {
        if (! Schema::hasTable('material_orders')) {
            Schema::create('material_orders', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id');
                $table->uuid('supplier_id')->nullable();
                $table->string('number')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->index(['tenant_id'], 'material_orders_tenant_id_index');
                $table->unique(['tenant_id', 'number'], 'material_orders_tenant_id_number_unique');
                $table->foreign(['supplier_id'], 'material_orders_supplier_id_foreign')
                    ->references(['id'])->on('suppliers')->nullOnDelete();
                $table->foreign(['tenant_id'], 'material_orders_tenant_id_foreign')
                    ->references(['id'])->on('tenants')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('material_order_items')) {
            Schema::create('material_order_items', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('material_order_id');
                $table->uuid('material_id');
                $table->unsignedInteger('quantity')->default(1);
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique(['material_order_id', 'material_id'], 'material_order_items_material_order_id_material_id_unique');
                $table->foreign(['material_id'], 'material_order_items_material_id_foreign')
                    ->references(['id'])->on('materials')->cascadeOnDelete();
                $table->foreign(['material_order_id'], 'material_order_items_material_order_id_foreign')
                    ->references(['id'])->on('material_orders')->cascadeOnDelete();
            });
        }
    }
};
