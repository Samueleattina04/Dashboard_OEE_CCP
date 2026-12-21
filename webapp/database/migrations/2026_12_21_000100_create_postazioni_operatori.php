<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Postazione operatori: accesso con link (senza username e password) alla sola registrazione delle tostature.
 * Il link contiene un codice segreto; nel database c'è solo la sua impronta SHA-256.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('postazioni', function (Blueprint $t) {
            $t->id();
            $t->string('nome', 80);
            $t->string('token_hash', 64)->unique()->comment('SHA-256 del codice nel link');
            $t->foreignId('user_id')->constrained('users')->comment('Utente tecnico della postazione (ruolo postazione)');
            $t->boolean('attiva')->default(true);
            $t->timestamp('ultimo_accesso_il')->nullable();
            $t->foreignId('creata_da')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('operatori_forno', function (Blueprint $t) {
            $t->id();
            $t->string('nome', 120)->unique();
            $t->boolean('attivo')->default(true);
            $t->timestamps();
        });
        Schema::table('tostature', function (Blueprint $t) {
            $t->string('operatore_nome', 120)->nullable()->after('operatore_id')
                ->comment('Nome scelto dall\'elenco alla conferma da una postazione (dichiarato, non verificato)');
        });
    }

    public function down(): void
    {
        Schema::table('tostature', function (Blueprint $t) {
            $t->dropColumn('operatore_nome');
        });
        Schema::dropIfExists('operatori_forno');
        Schema::dropIfExists('postazioni');
    }
};
