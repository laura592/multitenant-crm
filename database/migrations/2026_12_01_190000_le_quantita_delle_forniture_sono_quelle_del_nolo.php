<?php

use App\Models\Noleggio;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le quantita' delle forniture di noleggio sono quelle del PERIODO DI NOLO,
 * non quote annue (01/12/2026).
 *
 * "Le quantita' che ho messo sono quelle consegnate per il periodo di nolo,
 * non le quote anno" (Laura). Il programma le leggeva annue e le divideva per
 * dodici: su NOL-2026-0008, due mesi, i 2 kg di cioccolato valevano 2,97 al
 * mese invece di 17,80, e il contratto ne stampava 1 invece di 2 -- la
 * quantita' veniva riportata alla durata e 2/12*2 arrotonda a uno.
 *
 * Il divisore adesso sono i mesi di contratto. Cambiarlo senza toccare i dati
 * avrebbe spostato ogni noleggio gia' scritto, perche' quelle righe erano
 * annue per davvero: Stalon (NOL-2026-0002, quattro mesi, ATTIVO e firmato)
 * sarebbe passato da 1.121,41 a 2.644 di canone alla prima modifica, e NATO
 * (sessanta mesi) da 2.292,72 a 952. Quindi le righe vecchie si convertono:
 *
 *     quantita del nolo = quantita annua / 12 * mesi
 *
 * che mandata nel divisore nuovo da' esattamente il mensile di prima. Nessun
 * canone si muove, nessun contratto gia' mandato al cliente stampa un numero
 * diverso: la vista riporta la quantita' alla finestra di dodici mesi e il
 * conto torna identico.
 *
 * L'eccezione e' NOL-2026-0008, l'unico scritto col criterio nuovo (da Laura,
 * oggi): le sue quantita' sono gia' quelle del nolo e convertirle le
 * dividerebbe per sei. Si rifa' solo il mensile delle sue righe e il canone,
 * che col divisore vecchio erano sbagliati. E' una bozza: non c'e' nessun
 * documento firmato da smentire.
 */
return new class extends Migration
{
    /** Scritto col criterio nuovo: le quantita' non si convertono. */
    private const GIA_SUL_NOLO = ['NOL-2026-0008'];

    public function up(): void
    {
        $esclusi = DB::table('noleggi')->whereIn('number', self::GIA_SUL_NOLO)->pluck('id')->all();

        // Un UPDATE con JOIN e non una riga alla volta: le forniture sono
        // poche adesso, ma il canone si rifa' comunque dopo e non serve che
        // ogni riga passi dal modello.
        $convertite = DB::table('noleggio_forniture')
            ->join('noleggi', 'noleggi.id', '=', 'noleggio_forniture.noleggio_id')
            ->where('noleggi.mesi', '>', 0)
            ->where('noleggi.mesi', '!=', 12)
            ->when($esclusi !== [], fn ($q) => $q->whereNotIn('noleggi.id', $esclusi))
            ->update([
                'noleggio_forniture.quantita' => DB::raw('noleggio_forniture.quantita / 12 * noleggi.mesi'),
                'noleggio_forniture.updated_at' => now(),
            ]);

        // Le righe scritte col criterio nuovo hanno il mensile calcolato col
        // divisore vecchio: si rifa' salvandole dal modello, che adesso divide
        // per i mesi giusti, e il canone si rifa' da se' dietro.
        foreach (self::GIA_SUL_NOLO as $numero) {
            $noleggio = Noleggio::withoutGlobalScopes()->where('number', $numero)->first();

            if (! $noleggio) {
                continue;
            }

            $noleggio->forniture()->each(fn ($fornitura) => $fornitura->save());
            $noleggio->refresh()->save();
        }

        echo "righe riportate al periodo di nolo: {$convertite}".PHP_EOL;
    }

    public function down(): void
    {
        $esclusi = DB::table('noleggi')->whereIn('number', self::GIA_SUL_NOLO)->pluck('id')->all();

        DB::table('noleggio_forniture')
            ->join('noleggi', 'noleggi.id', '=', 'noleggio_forniture.noleggio_id')
            ->where('noleggi.mesi', '>', 0)
            ->where('noleggi.mesi', '!=', 12)
            ->when($esclusi !== [], fn ($q) => $q->whereNotIn('noleggi.id', $esclusi))
            ->update([
                'noleggio_forniture.quantita' => DB::raw('noleggio_forniture.quantita * 12 / noleggi.mesi'),
                'noleggio_forniture.updated_at' => now(),
            ]);
    }
};
