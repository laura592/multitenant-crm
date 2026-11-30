<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un giro di un lavoro automatico finito male: vedi
 * Support\Lavori\SorveglianzaLavoriNotturni.
 */
class LavoroNotturnoFallito extends Model
{
    protected $table = 'lavori_notturni_falliti';

    protected $fillable = ['comando', 'riga', 'avvenuto_il', 'exit_code', 'motivo', 'segnalato_il', 'rientrato_il'];

    protected $casts = [
        'avvenuto_il' => 'datetime',
        'segnalato_il' => 'datetime',
        'rientrato_il' => 'datetime',
    ];
}
