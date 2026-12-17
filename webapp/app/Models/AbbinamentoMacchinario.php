<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Macchina del MES ↔ macchinario del Google Sheet (gestito in Configurazione). */
class AbbinamentoMacchinario extends Model
{
    protected $table = 'macchinari_google_sheet';

    protected $fillable = ['macchina_mes', 'gs_macchinario'];

    /** Nome nel Google Sheet della macchina MES; se non configurato, il valore di config/tostatura.php. */
    public static function gsDi(?string $macchinaMes = null): string
    {
        $macchinaMes ??= (string) config('tostatura.macchina');

        return (string) (static::where('macchina_mes', $macchinaMes)->value('gs_macchinario')
            ?? config('tostatura.gs_macchinario_forno'));
    }
}
