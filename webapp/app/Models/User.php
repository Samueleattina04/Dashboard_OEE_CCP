<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'ruolo', 'attivo'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Ruoli e permessi (prompt "Ruoli" + SuperAdmin). */
    public const RUOLI = [
        'superadmin' => 'SuperAdmin',
        'admin' => 'Admin',
        'direzione' => 'Direzione',
        'qualita' => 'Qualità',
        'operatore' => 'Operatore forno',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'attivo' => 'boolean',
        ];
    }

    public function haRuolo(string ...$ruoli): bool
    {
        return in_array($this->ruolo, $ruoli, true);
    }

    /** Configurazione (turni, capacità, soglie, regole, target). */
    public function puoConfigurare(): bool
    {
        return $this->haRuolo('superadmin', 'admin');
    }

    /** Gestione utenti e inviti. */
    public function puoGestireUtenti(): bool
    {
        return $this->haRuolo('superadmin');
    }

    /** Viste OEE (panoramica, stato, storico, export): tutti tranne gli operatori di reparto. */
    public function vedeOee(): bool
    {
        return ! $this->haRuolo('operatore', 'postazione');
    }

    /** Utente tecnico di una postazione operatori (accesso con link): vede solo la sezione operatori. */
    public function ePostazione(): bool
    {
        return $this->haRuolo('postazione');
    }

    /** Registrazioni di tostatura: creare, segnare gli orari, confermare come operatore. */
    public function puoRegistrareTostatura(): bool
    {
        return $this->haRuolo('superadmin', 'admin', 'qualita', 'operatore');
    }

    /** Approvazione del report di tostatura (Responsabile CQ-FG), riapertura, ricette e limiti critici. */
    /** Eliminazione (logica) delle registrazioni di tostatura non approvate. */
    public function puoEliminareTostatura(): bool
    {
        return $this->haRuolo('superadmin', 'admin');
    }

    public function puoApprovareTostatura(): bool
    {
        return $this->haRuolo('superadmin', 'admin', 'qualita');
    }

    public function etichettaRuolo(): string
    {
        return self::RUOLI[$this->ruolo] ?? ($this->ruolo === 'postazione' ? 'Postazione operatori' : $this->ruolo);
    }
}
