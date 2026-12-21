<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Postazione operatori: link senza username e password, solo per la registrazione delle tostature. */
class Postazione extends Model
{
    protected $table = 'postazioni';

    /** Cookie (cifrato da Laravel) che tiene aperta la postazione sul tablet dopo la prima apertura del link. */
    public const COOKIE = 'postazione_operatori';

    protected $fillable = ['nome', 'token_hash', 'user_id', 'attiva', 'ultimo_accesso_il', 'creata_da'];

    protected $casts = ['attiva' => 'boolean', 'ultimo_accesso_il' => 'datetime'];

    protected $hidden = ['token_hash'];

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function impronta(string $codice): string
    {
        return hash('sha256', $codice);
    }

    public static function daCodice(?string $codice): ?self
    {
        if (! $codice || strlen($codice) < 32) {
            return null;
        }

        return static::where('token_hash', self::impronta($codice))->where('attiva', true)->first();
    }

    /** Crea la postazione con il suo utente tecnico; restituisce [postazione, codice in chiaro da mettere nel link]. */
    public static function crea(string $nome, ?int $creataDa): array
    {
        $codice = Str::random(48);

        return DB::transaction(function () use ($nome, $codice, $creataDa) {
            $utente = User::forceCreate([
                'name' => 'Postazione '.$nome,
                'email' => 'postazione-'.Str::lower(Str::random(12)).'@postazione.invalid',
                'password' => Hash::make(Str::random(64)),   // nessuno la conosce: si entra solo dal link
                'ruolo' => 'postazione',
                'attivo' => true,
            ]);
            $p = static::create(['nome' => $nome, 'token_hash' => self::impronta($codice), 'user_id' => $utente->id, 'creata_da' => $creataDa]);

            return [$p, $codice];
        });
    }

    /** Nuovo codice: il link precedente smette di funzionare. */
    public function rigenera(): string
    {
        $codice = Str::random(48);
        $this->update(['token_hash' => self::impronta($codice)]);

        return $codice;
    }
}
