<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Report di tostatura per lotto (CCP2): letture al minuto del forno, dati importati dal Google Sheet,
 * ricette con limite critico, registrazioni di tostatura con eventi tracciati.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Letture al minuto da FIOLINES (NetPro conserva solo l'ultimo valore: lo storico al minuto esiste solo qui).
        Schema::create('forno_letture', function (Blueprint $t) {
            $t->id();
            $t->string('macchina', 40);
            $t->string('segnale', 20);
            $t->dateTime('minuto')->comment('Minuto di riferimento (UTC, secondi a zero)');
            $t->dateTime('campionato_il', 3)->comment('Quando la dashboard ha letto (UTC)');
            $t->string('valore_registrato', 40)->nullable()->comment('FIOLINES.FVALUE come registrato');
            $t->decimal('valore', 10, 3)->nullable();
            $t->string('letto_plc_il', 23)->nullable()->comment('FIOLINES.FREADDATE, ora locale MES');
            $t->boolean('valida')->comment('false = valore non aggiornato dal PLC (lettura vecchia)');
            $t->unique(['macchina', 'segnale', 'minuto']);
        });

        // Google Sheet "Madero Tracking Omni": piani di lavoro e movimenti (solo forni).
        Schema::create('gs_piani', function (Blueprint $t) {
            $t->string('id', 20)->primary()->comment('IDPianificazione');
            $t->string('macchinario', 60);
            $t->string('prodotto', 200)->nullable()->comment('ProdottoOmogeneoInSelezione');
            $t->dateTime('creato_il')->nullable()->comment('LogTime (UTC)');
            $t->boolean('finito')->default(false);
            $t->dateTime('finito_il')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamp('importato_il')->useCurrent();
            $t->index(['macchinario', 'creato_il']);
        });

        Schema::create('gs_movimenti', function (Blueprint $t) {
            $t->string('id', 20)->primary()->comment('IDSelezione');
            $t->string('id_piano', 20)->nullable();
            $t->string('macchinario', 60);
            $t->string('tipologia', 60)->nullable();
            $t->string('operazione', 20)->comment('CARICO | SCARICO');
            $t->string('lotto', 80)->nullable()->comment('LOTTO_OMNI');
            $t->string('lotto_fornitore', 120)->nullable();
            $t->dateTime('avvenuto_il')->nullable()->comment('Data + Ora (UTC)');
            $t->decimal('kg', 10, 2)->nullable();
            $t->string('operatore', 80)->nullable();
            $t->string('note', 500)->nullable();
            $t->unsignedInteger('riga')->nullable()->comment('Riga del foglio');
            $t->timestamp('importato_il')->useCurrent();
            $t->index(['macchinario', 'avvenuto_il']);
            $t->index('id_piano');
            $t->index('lotto');
        });

        Schema::create('ricette_tostatura', function (Blueprint $t) {
            $t->id();
            $t->string('codice', 40)->unique()->comment('es. 140x20');
            $t->string('descrizione', 200)->nullable();
            $t->decimal('temperatura_c', 6, 1)->comment('T camera di tostatura impostata');
            $t->unsignedSmallInteger('permanenza_min');
            $t->decimal('limite_critico_c', 6, 1)->comment('Conforme se T >= limite per tutto X → Y');
            $t->boolean('attiva')->default(true);
            $t->timestamps();
        });

        Schema::create('tostature', function (Blueprint $t) {
            $t->id();
            $t->string('macchina', 40);
            $t->string('lotto', 80);
            $t->string('prodotto', 200);
            $t->foreignId('ricetta_id')->constrained('ricette_tostatura');
            $t->json('ricetta')->comment('Copia della ricetta al momento della registrazione (codice, T, permanenza, limite)');
            $t->string('gs_piano_id', 20)->nullable();
            $t->dateTime('riscaldamento_il')->nullable()->comment('Inizio riscaldamento (UTC)');
            $t->dateTime('ora_x')->nullable()->comment('Ingresso primo prodotto (UTC)');
            $t->dateTime('ora_y')->nullable()->comment('Uscita ultimo prodotto (UTC)');
            $t->string('stato', 20)->default('aperta')->comment('aperta | confermata | approvata');
            $t->foreignId('creata_da')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('operatore_id')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('confermata_il')->nullable();
            $t->foreignId('approvatore_id')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('approvata_il')->nullable();
            $t->string('decisione', 20)->nullable()->comment('rilasciato | bloccato');
            $t->string('nc_numero', 40)->nullable();
            $t->json('esito')->nullable()->comment('Valutazione congelata all\'approvazione');
            $t->string('pdf_percorso', 255)->nullable();
            $t->string('pdf_sha256', 64)->nullable();
            $t->string('note', 1000)->nullable();
            $t->timestamps();
            $t->index(['stato', 'ora_x']);
            $t->index('lotto');
        });

        Schema::create('tostature_eventi', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tostatura_id')->constrained('tostature')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('azione', 40);
            $t->json('dettagli')->nullable();
            $t->string('motivo', 500)->nullable();
            $t->dateTime('creato_il', 3);
            $t->index('tostatura_id');
        });

        Schema::create('gs_sync', function (Blueprint $t) {
            $t->string('scheda', 60)->primary();
            $t->unsignedInteger('ultima_riga')->default(0);
            $t->dateTime('ultimo_successo')->nullable();
            $t->dateTime('ultimo_tentativo')->nullable();
            $t->string('errore', 1000)->nullable();
        });
    }

    public function down(): void
    {
        foreach (['gs_sync', 'tostature_eventi', 'tostature', 'ricette_tostatura', 'gs_movimenti', 'gs_piani', 'forno_letture'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
