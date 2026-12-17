<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Collegamento tra il codice macchina del MES (FOBJECT) e il nome del macchinario nel Google Sheet. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('macchinari_google_sheet', function (Blueprint $t) {
            $t->id();
            $t->string('macchina_mes', 40)->unique()->comment('FOBJECT del MES, es. FORNOKING500');
            $t->string('gs_macchinario', 60)->comment('Colonna "Macchinario" del Google Sheet, es. FORNO GRANDE');
            $t->timestamps();
        });
        // Abbinamento già in uso (verificato con tostatura:verifica-forno): FORNOKING500 = FORNO GRANDE
        DB::table('macchinari_google_sheet')->insert([
            'macchina_mes' => config('tostatura.macchina', 'FORNOKING500'),
            'gs_macchinario' => config('tostatura.gs_macchinario_forno', 'FORNO GRANDE'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('macchinari_google_sheet');
    }
};
