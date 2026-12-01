<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una voce compresa nel canone: tot kg di caffe', tot pastiglie, tot cacao.
 *
 * Il costo mensile si ricalcola a ogni salvataggio da quantita', prezzo e
 * ricarico, come il canone: un prezzo scritto a mano si scollega dai numeri
 * che lo giustificano al primo aggiornamento del listino.
 */
class NoleggioFornitura extends Model
{
    use HasUuids;

    protected $table = 'noleggio_forniture';

    public const GRUPPO_CAFFE = 'caffe';

    public const GRUPPO_POLVERI = 'polveri';

    public const GRUPPO_DETERGENTI = 'detergenti';

    /** Bicchieri, palette, zucchero: non sono ingredienti ne' detergenti, e
     *  se non si elencano il contratto non dice se sono compresi o no. */
    public const GRUPPO_CONSUMABILI = 'consumabili';

    protected $fillable = [
        'noleggio_id', 'voce', 'prodotto_caffe_id', 'material_id', 'gruppo',
        'quantita', 'unita', 'prezzo_unitario', 'prezzo_acquisto', 'costo_mensile',
        'ordine',
    ];

    protected $casts = [
        'quantita' => 'decimal:3',
        'prezzo_unitario' => 'decimal:4',
        'prezzo_acquisto' => 'decimal:4',
        'costo_mensile' => 'decimal:2',
        'ordine' => 'integer',
    ];

    /**
     * Da dove arriva la voce. Nulle quando e' scritta a mano: i detergenti
     * che si usano davvero non stanno in nessun listino.
     */
    public function prodottoCaffe(): BelongsTo
    {
        return $this->belongsTo(ProdottoCaffe::class);
    }

    public function materiale(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    protected static function booted(): void
    {
        static::saving(function (self $f) {
            // La quantita' e' quella CONSEGNATA IN TUTTO IL NOLO, non annua
            // (Laura, 01/12/2026): "le quantita' che ho messo sono quelle
            // consegnate per il periodo di nolo, non le quote anno". Il costo
            // mensile la divide quindi per i mesi di contratto.
            //
            // Prima divideva per dodici. Su NOL-2026-0008, due mesi, i 2 kg di
            // cioccolato di Laura valevano 2,97 al mese invece di 17,80: la
            // merce si consegna in due mesi e il canone la deve recuperare in
            // due mesi, non in dodici. La conversione delle righe scritte col
            // criterio vecchio sta nella migrazione del 01/12/2026.
            //
            // Il prezzo scritto sulla riga e' gia' quello di vendita: il
            // ricarico riga per riga e' stato tolto il 27/11/2026, era a
            // zero su tutte e quaranta le righe a sistema.
            $f->costo_mensile = round((float) $f->quantita / $f->mesiDiContratto() * (float) $f->prezzo_unitario, 2);
        });

        // Il canone del noleggio dipende da queste righe: va rifatto.
        static::saved(fn (self $f) => $f->noleggio?->save());
        static::deleted(fn (self $f) => $f->noleggio?->save());
    }

    public function noleggio(): BelongsTo
    {
        return $this->belongsTo(Noleggio::class);
    }

    /**
     * Su quanti mesi si spalma questa fornitura.
     *
     * Si rilegge dal database e non dalla relazione caricata, per la stessa
     * ragione spiegata in Noleggio::totaleForniture(): il form ha quattro
     * ripetitori sulla stessa relazione e quello che si carica per ultimo
     * lascia sul modello un oggetto che non e' detto sia aggiornato.
     *
     * Senza durata si torna a dodici: e' il criterio con cui sono state
     * scritte tutte le righe fino al 01/12/2026, e un noleggio senza mesi ha
     * un canone da rifare comunque.
     */
    public function mesiDiContratto(): int
    {
        $mesi = $this->noleggio_id
            ? (int) Noleggio::withoutGlobalScopes()->whereKey($this->noleggio_id)->value('mesi')
            : 0;

        return $mesi > 0 ? $mesi : 12;
    }

    public static function gruppiLabels(): array
    {
        return [
            self::GRUPPO_CAFFE => 'Caffè',
            self::GRUPPO_POLVERI => 'Polveri e solubili',
            self::GRUPPO_DETERGENTI => 'Detergenti e igiene',
            self::GRUPPO_CONSUMABILI => 'Consumabili',
        ];
    }
}
