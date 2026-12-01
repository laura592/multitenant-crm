<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un'iscrizione alla newsletter in attesa che qualcuno dimostri di avere
 * quella casella di posta.
 *
 * Finche' `confermata_il` e' NULL non esiste nessun consenso e nessuna
 * anagrafica: e' proprio questo che ferma i bot.
 *
 * Non usa BelongsToTenant: queste righe nascono da una chiamata del sito,
 * fuori dal pannello, dove non c'e' nessun tenant corrente da cui filtrare.
 */
class IscrizioneNewsletter extends Model
{
    use HasUuids;

    protected $table = 'iscrizioni_newsletter';

    protected $fillable = [
        'tenant_id',
        'email',
        'nome',
        'origine',
        'external_id',
        'richiesta_il',
        'mail_inviata_il',
        'confermata_il',
        'customer_id',
    ];

    protected $casts = [
        'richiesta_il' => 'datetime',
        'mail_inviata_il' => 'datetime',
        'confermata_il' => 'datetime',
    ];

    /**
     * Quanto dura il link della mail di conferma.
     *
     * Sette giorni: chi si iscrive di venerdi' e apre la posta il lunedi'
     * dopo le ferie deve trovarlo ancora buono, ma un link che non scade mai
     * resta valido anche in una casella che nel frattempo ha cambiato
     * padrone.
     */
    public const GIORNI_DI_VALIDITA = 7;

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function confermata(): bool
    {
        return $this->confermata_il !== null;
    }

    public function scaduta(): bool
    {
        return ! $this->confermata()
            && $this->richiesta_il->addDays(self::GIORNI_DI_VALIDITA)->isPast();
    }
}
