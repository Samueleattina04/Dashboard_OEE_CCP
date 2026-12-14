<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RicettaTostatura extends Model
{
    protected $table = 'ricette_tostatura';

    protected $fillable = ['codice', 'descrizione', 'temperatura_c', 'permanenza_min', 'limite_critico_c', 'attiva'];

    protected $casts = ['attiva' => 'boolean', 'temperatura_c' => 'float', 'limite_critico_c' => 'float', 'permanenza_min' => 'integer'];

    /** "140x20 (T camera tostatura 140 °C (284 °F) – permanenza 20 min)" */
    public function etichetta(): string
    {
        return self::etichettaDa($this->only(['codice', 'temperatura_c', 'permanenza_min']));
    }

    public static function etichettaDa(array $r): string
    {
        $t = (float) $r['temperatura_c'];
        $f = round($t * 9 / 5 + 32, 1);

        return sprintf('%s (T camera tostatura %s °C (%s °F) – permanenza %d min)', $r['codice'],
            rtrim(rtrim(number_format($t, 1, ',', ''), '0'), ','), rtrim(rtrim(number_format($f, 1, ',', ''), '0'), ','), (int) $r['permanenza_min']);
    }
}
