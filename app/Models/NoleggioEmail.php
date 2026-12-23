<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un invio di un noleggio — il contratto o un sollecito — riuscito o fallito. */
class NoleggioEmail extends Model
{
    use HasUuids;

    /** La proposta vera e propria, col PDF del contratto. */
    public const TIPO_CONTRATTO = 'contratto';

    /**
     * La mail che chiede un si' o un no su un contratto gia' mandato.
     *
     * Conta a parte perche' sposta il silenzio ma non la data del
     * documento: "da quanto tace" riparte da qui, "quando gliel'abbiamo
     * mandato" no.
     */
    public const TIPO_SOLLECITO = 'sollecito';

    protected $table = 'noleggio_emails';

    protected $fillable = [
        'noleggio_id', 'user_id', 'tipo', 'recipient_email', 'cc_email',
        'subject', 'message', 'status', 'error_message',
    ];

    public function noleggio(): BelongsTo
    {
        return $this->belongsTo(Noleggio::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
