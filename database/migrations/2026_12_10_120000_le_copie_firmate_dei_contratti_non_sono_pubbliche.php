<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Le copie firmate dei contratti di assistenza stavano sul disco "public":
 * chi aveva l'indirizzo /storage/contratti-assistenza/... le apriva senza
 * entrare nel CRM. Sono contratti con dati del cliente: vanno sul disco
 * privato, come quelli firmati online. Il pannello le apre con un link
 * firmato e a tempo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('contratti_assistenza')
            ->whereNotNull('copia_firmata_path')
            ->where('copia_firmata_path', 'not like', 'contratti-assistenza/copie-firmate/%')
            ->orderBy('id')
            ->get(['id', 'copia_firmata_path'])
            ->each(function (object $riga) {
                $vecchio = (string) $riga->copia_firmata_path;

                if (! Storage::disk('public')->exists($vecchio)) {
                    return;
                }

                $nuovo = 'contratti-assistenza/copie-firmate/'.basename($vecchio);

                Storage::disk('local')->put($nuovo, Storage::disk('public')->get($vecchio));

                if (Storage::disk('local')->exists($nuovo)) {
                    DB::table('contratti_assistenza')->where('id', $riga->id)->update(['copia_firmata_path' => $nuovo]);
                    Storage::disk('public')->delete($vecchio);
                }
            });
    }

    public function down(): void
    {
        // Non si rimettono in pubblico.
    }
};
