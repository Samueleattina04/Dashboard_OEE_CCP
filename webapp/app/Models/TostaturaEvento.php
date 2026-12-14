<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TostaturaEvento extends Model
{
    protected $table = 'tostature_eventi';

    public $timestamps = false;

    protected $fillable = ['tostatura_id', 'user_id', 'azione', 'dettagli', 'motivo', 'creato_il'];

    protected $casts = ['dettagli' => 'array'];

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
