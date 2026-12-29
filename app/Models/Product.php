<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\LogsAuditTrail;
use App\Models\Concerns\SharedAcrossTenants;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use BelongsToTenant, HasUuids, LogsAuditTrail, SharedAcrossTenants;

    public const TYPE_MACHINE = 'machine';

    public const TYPE_AUXILIARY_UNIT = 'auxiliary_unit';

    public const TYPE_OPTION = 'option';

    public const TYPE_ACCESSORY = 'accessory';

    public const TYPE_SERVICE = 'service';

    public const SOURCE_FRANKE = 'franke_ufficiale';

    public const SOURCE_THIRD_PARTY = 'terzo';

    protected $fillable = [
        'tenant_id',
        'category_id',
        'brand_id',
        'product_family_id',
        'sku',
        'type',
        'conta_nel_canone',
        'name',
        'description',
        'image',
        'source',
        'eureka_article_id',
        'gestionale_code',
        'gestionale_suggested_code',
        'gestionale_suggested_label',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'conta_nel_canone' => 'boolean',
    ];

    /**
     * Questa voce entra nel conto del canone di assistenza?
     *
     * Default vero: la fornitura di una macchina fa canone. Falso solo dove
     * l'ufficio l'ha tolto dalla scheda del prodotto — oggi la manodopera di
     * installazione, che si paga una volta e non e' attrezzatura.
     *
     * La colonna non ammette nulli e nasce a `true`, quindi i prodotti che
     * c'erano prima della colonna continuano a fare canone come facevano.
     */
    public function faCanone(): bool
    {
        return (bool) $this->conta_nel_canone;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(ProductFamily::class, 'product_family_id');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    /**
     * Slot di configurazione di questo prodotto (quando e' una "machine" base):
     * ciascuno rappresenta una categoria di opzioni con min/max selezionabili.
     */
    public function slots(): HasMany
    {
        return $this->hasMany(ProductOptionSlot::class)->orderBy('sort_order');
    }

    /**
     * Altri prodotti richiesti se questo è selezionato (es. DualMilk -> Self-Serve Package).
     */
    public function requiredProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_requirements', 'product_id', 'requires_product_id');
    }

    /**
     * Prodotti incompatibili con questo, se selezionato.
     */
    public function excludedProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_exclusions', 'product_id', 'excludes_product_id');
    }

    /**
     * Il prezzo in vigore oggi, o null se non ce n'e' uno.
     *
     * Niente ripiego sull'ultimo prezzo inserito: un listino che e' scaduto
     * e' scaduto. Il ripiego pescava per data di inserimento, non di
     * validita', quindi su una macchina ritirata a fine 2026 — con il 2026
     * chiuso e nessun 2027 — restituiva il prezzo 2025, caricato dopo il
     * 2026 e percio' "piu' recente". Un preventivo usciva con una cifra
     * di due anni prima senza che nulla lo segnalasse. Meglio niente
     * prezzo: si vede subito, e chi quota se ne accorge.
     */
    public function getCurrentPrice(): ?ProductPrice
    {
        $today = now()->toDateString();

        return $this->prices()
            ->where(function ($query) use ($today) {
                $query->where('valid_from', '<=', $today)->orWhereNull('valid_from');
            })
            ->where(function ($query) use ($today) {
                $query->where('valid_to', '>=', $today)->orWhereNull('valid_to');
            })
            ->orderByDesc('created_at')
            ->first();
    }

    public function isMachine(): bool
    {
        return $this->type === self::TYPE_MACHINE;
    }
}
