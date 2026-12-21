<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Eliminazione logica delle registrazioni di tostatura (solo Admin/SuperAdmin): restano nel database con chi, quando e perché. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tostature', function (Blueprint $t) {
            $t->softDeletes()->comment('Eliminata (UTC): nascosta dagli elenchi, conservata per tracciabilità');
            $t->foreignId('eliminata_da')->nullable()->constrained('users')->nullOnDelete();
            $t->string('eliminata_motivo', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tostature', function (Blueprint $t) {
            $t->dropConstrainedForeignId('eliminata_da');
            $t->dropColumn(['deleted_at', 'eliminata_motivo']);
        });
    }
};
