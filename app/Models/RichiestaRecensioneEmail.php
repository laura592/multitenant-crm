<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una richiesta di recensione su Google partita verso un cliente.
 *
 * Nasce 'sent' e passa a 'failed' solo se l'invio solleva: cosi' la riga
 * resta comunque la piu' recente e un tentativo fallito non si legge come
 * "gia' chiesta" (stessa regola di LetturaCasettaEmail).
 */
class RichiestaRecensioneEmail extends Model
{
    use HasUuids;

    protected $fillable = [
        'customer_id',
        'user_id',
        'recipient_email',
        'cc_email',
        'subject',
        'message',
        'status',
        'error_message',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Chi l'ha mandata: la recensione si chiede a mano, quindi c'e' sempre un nome. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
