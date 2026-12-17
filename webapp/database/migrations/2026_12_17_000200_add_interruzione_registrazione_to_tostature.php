<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quando e perché la lettura al minuto del forno si è fermata per questa registrazione (piano chiuso nel Google Sheet). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tostature', function (Blueprint $t) {
            $t->dateTime('registrazione_interrotta_il')->nullable()->after('ora_y')->comment('Minuto (UTC) da cui la lettura al minuto è ferma');
            $t->string('registrazione_motivo', 500)->nullable()->after('registrazione_interrotta_il');
        });
    }

    public function down(): void
    {
        Schema::table('tostature', function (Blueprint $t) {
            $t->dropColumn(['registrazione_interrotta_il', 'registrazione_motivo']);
        });
    }
};
