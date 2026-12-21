<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Nomi degli operatori del forno tra cui scegliere alla conferma da una postazione. */
class OperatoreForno extends Model
{
    protected $table = 'operatori_forno';

    protected $fillable = ['nome', 'attivo'];

    protected $casts = ['attivo' => 'boolean'];
}
