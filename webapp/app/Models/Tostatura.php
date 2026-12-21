<?php

namespace App\Models;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Registrazione di tostatura (un ciclo continuo X → Y di un lotto sul forno). Orari in UTC. */
class Tostatura extends Model
{
    use SoftDeletes;   // eliminazione logica: la registrazione resta nel database (con chi, quando e perché)

    protected $table = 'tostature';

    public const STATI = ['aperta' => 'In corso', 'confermata' => 'Da approvare', 'approvata' => 'Approvata'];

    protected $fillable = ['macchina', 'lotto', 'prodotto', 'ricetta_id', 'ricetta', 'gs_piano_id', 'note', 'creata_da'];

    protected $casts = ['ricetta' => 'array', 'esito' => 'array'];

    public function ricettaTostatura(): BelongsTo
    {
        return $this->belongsTo(RicettaTostatura::class, 'ricetta_id');
    }

    public function operatore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operatore_id');
    }

    public function approvatore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approvatore_id');
    }

    public function eliminataDa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'eliminata_da');
    }

    public function eventi(): HasMany
    {
        return $this->hasMany(TostaturaEvento::class)->orderBy('creato_il')->orderBy('id');
    }

    public function istante(string $campo): ?DateTimeImmutable
    {
        $v = $this->getRawOriginal($campo);

        return $v ? new DateTimeImmutable($v, new DateTimeZone('UTC')) : null;
    }

    /** Chi ha confermato: il nome scelto dall'elenco (postazione) oppure l'utente con accesso personale. */
    public function nomeOperatore(): ?string
    {
        return $this->operatore_nome ?: $this->operatore?->name;
    }

    public function limite(): float
    {
        return (float) ($this->ricetta['limite_critico_c'] ?? 0);
    }

    public function modificabile(): bool
    {
        return $this->stato === 'aperta';
    }
}
