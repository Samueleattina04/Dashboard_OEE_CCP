<?php

namespace Tests\Feature;

use App\Domain\ValutazioneTostatura;
use App\GoogleSheet\FileXlsx;
use App\GoogleSheet\ImportatoreFoglio;
use App\Mes\SorgenteNetProLive;
use App\Models\OperatoreForno;
use App\Models\Postazione;
use App\Models\RicettaTostatura;
use App\Models\Tostatura;
use App\Models\User;
use App\Services\Tostatura\RegistroTostature;
use Database\Seeders\MacchineSeeder;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class FornoFinto implements SorgenteNetProLive
{
    public string $valore = '141.40000';

    public ?string $letto = null;

    public function segnaliCorrenti(): array
    {
        $letto = $this->letto ?? now()->setTimezone('Europe/Rome')->format('Y-m-d H:i:s.v');

        return [
            ['FIOLINE' => 'FORNOKING500.TTOST', 'FOBJECT' => 'FORNOKING500', 'FDESCR' => 'Temperatura di tostatura', 'FVALUE' => $this->valore, 'FREADDATE' => $letto],
            ['FIOLINE' => 'FORNOKING500.TDRY', 'FOBJECT' => 'FORNOKING500', 'FDESCR' => 'Temperatura di essiccazione', 'FVALUE' => '120.5', 'FREADDATE' => $letto],
            ['FIOLINE' => 'HEUFT.CTOT', 'FOBJECT' => 'HEUFT', 'FDESCR' => 'Contenitori', 'FVALUE' => '10', 'FREADDATE' => $letto],
        ];
    }

    public function statoMacchine(): array
    {
        return [];
    }
}

class TostaturaTest extends TestCase
{
    use RefreshDatabase;

    private function utc(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone('UTC'));
    }

    /** Piano del Google Sheet (importato) con i suoi carichi. */
    private function piano(string $id, array $lotti = ['3246-34526280'], string $macchinario = 'FORNO GRANDE', bool $finito = false, string $prodotto = 'Pistacchio California intero'): void
    {
        $creato = now()->utc()->subHour();
        DB::table('gs_piani')->insert(['id' => $id, 'macchinario' => $macchinario, 'prodotto' => $prodotto,
            'creato_il' => $creato->format('Y-m-d H:i:s'), 'finito' => $finito]);
        foreach ($lotti as $i => $lotto) {
            DB::table('gs_movimenti')->insert(['id' => "{$id}-c{$i}", 'id_piano' => $id, 'macchinario' => $macchinario, 'operazione' => 'CARICO',
                'lotto' => $lotto, 'kg' => 500, 'avvenuto_il' => $creato->copy()->addMinutes(5 + $i)->format('Y-m-d H:i:s')]);
        }
    }

    public function test_lettura_al_minuto_valida_solo_se_aggiornata_dal_plc(): void
    {
        $finto = new FornoFinto;
        $this->app->instance(SorgenteNetProLive::class, $finto);

        $this->artisan('forno:campiona')->expectsOutputToContain('2 letture salvate (2 valide')->assertExitCode(0);
        $this->artisan('forno:campiona')->expectsOutputToContain('2 già presenti')->assertExitCode(0);   // stesso minuto
        $r = DB::table('forno_letture')->where('segnale', 'TTOST')->first();
        $this->assertSame('141.40000', $r->valore_registrato);
        $this->assertEqualsWithDelta(141.4, (float) $r->valore, 0.0001);
        $this->assertSame(0, DB::table('forno_letture')->where('macchina', 'HEUFT')->count());

        // Valore non aggiornato dal PLC da 10 minuti: salvato ma non valido
        $this->travel(1)->minutes();
        $finto->letto = now()->subMinutes(10)->setTimezone('Europe/Rome')->format('Y-m-d H:i:s.v');
        $this->artisan('forno:campiona')->expectsOutputToContain('(0 valide')->assertExitCode(0);
    }

    public function test_lettura_al_minuto_si_ferma_quando_il_piano_e_chiuso(): void
    {
        $log = storage_path('logs/test-forno.log');
        @unlink($log);
        config(['logging.channels.forno' => ['driver' => 'single', 'path' => $log, 'level' => 'info']]);
        $this->app->instance(SorgenteNetProLive::class, new FornoFinto);
        $op = User::factory()->create(['ruolo' => 'operatore']);
        $ricetta = RicettaTostatura::create(['codice' => '140x20', 'temperatura_c' => 140, 'permanenza_min' => 20, 'limite_critico_c' => 140]);
        $this->travelTo($this->utc('2026-11-20 06:50:00'));
        $this->piano('P1', ['L1']);   // 500 kg caricati
        $this->actingAs($op)->post('/tostatura', ['gs_piano_id' => 'P1', 'lotto' => 'L1', 'ricetta_id' => $ricetta->id])->assertSessionHasNoErrors();
        $t = Tostatura::firstOrFail();
        $this->artisan('forno:campiona')->expectsOutputToContain('2 letture salvate')->assertExitCode(0);

        $scarico = fn (string $id, float $kg, string $quando) => DB::table('gs_movimenti')->insert(['id' => $id, 'id_piano' => 'P1',
            'macchinario' => 'FORNO GRANDE', 'operazione' => 'SCARICO', 'lotto' => 'L1', 'kg' => $kg, 'avvenuto_il' => $quando]);

        // Scaricato ma piano non ancora Finito: si registra
        $scarico('s1', 400, '2026-11-20 06:40:00');
        $this->travel(1)->minutes();
        $this->artisan('forno:campiona')->expectsOutputToContain('2 letture salvate')->assertExitCode(0);

        // Finito ma saldo 100 kg oltre la tolleranza (50): si registra
        DB::table('gs_piani')->where('id', 'P1')->update(['finito' => true, 'finito_il' => '2026-11-20 06:45:00']);
        $this->travel(1)->minutes();
        $this->artisan('forno:campiona')->expectsOutputToContain('2 letture salvate')->assertExitCode(0);

        // Con tolleranza 120 kg il piano risulta chiuso: lettura interrotta, motivo registrato
        config(['tostatura.saldo_tolleranza_kg' => 120]);
        $this->travel(1)->minutes();
        $this->artisan('forno:campiona')->expectsOutputToContain('minuto non registrato')->assertExitCode(0);
        $t->refresh();
        $this->assertSame('2026-11-20 06:53:00', $t->getRawOriginal('registrazione_interrotta_il'));
        $this->assertStringContainsString('saldo 100,0 kg', $t->registrazione_motivo);
        $this->assertSame(6, DB::table('forno_letture')->count());
        $this->assertSame('registrazione_interrotta', $t->eventi->last()->azione);
        $this->actingAs($op)->get("/tostatura/{$t->id}")->assertOk()->assertSee('Lettura al minuto interrotta il 20/11/2026 07:53')
            ->assertSee('ultimo movimento SCARICO');
        $this->assertStringContainsString('non registrato', file_get_contents($log));

        // Resta ferma anche se il piano venisse riaperto, finché non si crea una nuova registrazione
        DB::table('gs_piani')->where('id', 'P1')->update(['finito' => false]);
        $this->travel(1)->minutes();
        $this->artisan('forno:campiona')->expectsOutputToContain('minuto non registrato')->assertExitCode(0);
        $this->assertSame(6, DB::table('forno_letture')->count());

        // Ultimo movimento CARICO: il piano non è chiuso → nuova registrazione e lettura ripresa
        $this->piano('P2', ['L2']);
        $this->actingAs($op)->post('/tostatura', ['gs_piano_id' => 'P2', 'lotto' => 'L2', 'ricetta_id' => $ricetta->id])->assertSessionHasNoErrors();
        DB::table('gs_piani')->where('id', 'P2')->update(['finito' => true]);
        $this->travel(1)->minutes();
        $this->artisan('forno:campiona')->expectsOutputToContain('2 letture salvate')->assertExitCode(0);
        @unlink($log);
    }

    public function test_valutazione_ccp(): void
    {
        $x = $this->utc('2026-11-20 07:00:20');
        $y = $this->utc('2026-11-20 07:45:10');
        $letture = [];
        for ($m = $this->utc('2026-11-20 06:50'); $m <= $this->utc('2026-11-20 07:50'); $m = $m->modify('+1 minute')) {
            $dentro = $m >= $this->utc('2026-11-20 07:00') && $m <= $this->utc('2026-11-20 07:45');
            $letture[$m->format('Y-m-d H:i')] = ['valore' => $dentro ? 140.0 : 120.0, 'valida' => true];
        }
        $v = ValutazioneTostatura::calcola($letture, $x, $y, $this->utc('2026-11-20 06:50'), 140.0);
        $this->assertSame('conforme', $v['riepilogo']['esito']);           // pari al limite = conforme
        $this->assertSame(45, $v['riepilogo']['durata_minuti']);
        $this->assertSame(46, $v['riepilogo']['letture_attese']);
        $this->assertCount(10 + 46 + 5, $v['righe']);
        $this->assertSame('Tostatura – X', $v['righe'][10]['fase']);
        $this->assertSame('Svuotamento', $v['righe'][56]['fase']);
        $this->assertFalse($v['righe'][0]['nell_intervallo']);

        $letture['2026-11-20 07:20'] = ['valore' => 139.96, 'valida' => true];
        $v = ValutazioneTostatura::calcola($letture, $x, $y, null, 140.0);
        $this->assertSame('non_conforme', $v['riepilogo']['esito']);
        $this->assertSame(1, $v['riepilogo']['letture_sotto_limite']);
        $this->assertSame('139,96', ValutazioneTostatura::testo(139.96, 140.0));   // non "140,0"
        $this->assertSame('140,0', ValutazioneTostatura::testo(140.04, 140.0));

        $letture['2026-11-20 07:20'] = ['valore' => 150.0, 'valida' => false];   // lettura non aggiornata dal PLC
        unset($letture['2026-11-20 07:30']);
        $v = ValutazioneTostatura::calcola($letture, $x, $y, null, 140.0);
        $this->assertSame('incompleta', $v['riepilogo']['esito']);
        $this->assertSame(2, $v['riepilogo']['letture_mancanti']);
    }

    public function test_flusso_operatore_qualita_e_pdf_archiviato(): void
    {
        Storage::fake('local');
        $operatore = User::factory()->create(['ruolo' => 'operatore', 'name' => 'Mario Operatore']);
        $qualita = User::factory()->create(['ruolo' => 'qualita', 'name' => 'Anna Qualità']);
        $ricetta = RicettaTostatura::create(['codice' => '140x20', 'temperatura_c' => 140, 'permanenza_min' => 20, 'limite_critico_c' => 140]);

        // L'operatore vede solo la sua sezione
        $this->actingAs($operatore)->get('/')->assertRedirect(route('tostatura.index'));
        $this->actingAs($operatore)->get('/stato')->assertForbidden();
        $this->actingAs($operatore)->get('/tostatura/ricette')->assertForbidden();

        $this->travelTo($this->utc('2026-11-20 06:50:05'));
        $this->piano('P1');
        $this->actingAs($operatore)->post('/tostatura', ['gs_piano_id' => 'P1', 'lotto' => '3246-34526280',
            'ricetta_id' => $ricetta->id, 'avvia' => 'riscaldamento_il'])->assertSessionHasNoErrors()->assertRedirect();
        $t = Tostatura::firstOrFail();
        $this->assertSame(['3246-34526280', 'Pistacchio California intero', 'P1'], [$t->lotto, $t->prodotto, $t->gs_piano_id]);
        $this->travelTo($this->utc('2026-11-20 07:00:10'));
        $this->actingAs($operatore)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_x'])->assertSessionHasNoErrors();
        $this->travelTo($this->utc('2026-11-20 07:45:30'));
        $this->actingAs($operatore)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_y'])->assertSessionHasNoErrors();
        // Correzione senza motivo: rifiutata
        $this->actingAs($operatore)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_y', 'ora' => '2026-11-20T08:46'])->assertSessionHasErrors('motivo');

        $righe = [];
        for ($m = $this->utc('2026-11-20 06:50'); $m <= $this->utc('2026-11-20 07:50'); $m = $m->modify('+1 minute')) {
            $righe[] = ['macchina' => 'FORNOKING500', 'segnale' => 'TTOST', 'minuto' => $m->format('Y-m-d H:i:s'), 'campionato_il' => $m->format('Y-m-d H:i:s'),
                'valore_registrato' => '141.2', 'valore' => 141.2, 'letto_plc_il' => null, 'valida' => true];
        }
        DB::table('forno_letture')->insert($righe);

        $this->actingAs($operatore)->post("/tostatura/{$t->id}/conferma")->assertSessionHasNoErrors();
        $this->actingAs($operatore)->post("/tostatura/{$t->id}/approva", ['decisione' => 'rilasciato'])->assertForbidden();
        $this->actingAs($operatore)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_x', 'ora' => '2026-11-20T08:01', 'motivo' => 'x'])
            ->assertSessionHasErrors('stato');

        $html = $this->actingAs($qualita)->get("/tostatura/{$t->id}")->assertOk()->getContent();
        $this->assertStringContainsString('Conforme', $html);
        $this->assertStringContainsString('20/11/2026 08:00', $html);   // ora X in ora locale
        $this->actingAs($qualita)->get("/tostatura/{$t->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($qualita)->post("/tostatura/{$t->id}/approva", ['decisione' => 'bloccato'])->assertSessionHasErrors('nc_numero');
        $this->actingAs($qualita)->post("/tostatura/{$t->id}/approva", ['decisione' => 'rilasciato'])->assertSessionHasNoErrors();

        $t->refresh();
        $this->assertSame('approvata', $t->stato);
        $this->assertSame('conforme', $t->esito['riepilogo']['esito']);
        Storage::disk('local')->assertExists($t->pdf_percorso);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($t->pdf_percorso)), $t->pdf_sha256);
        $pdf = $this->actingAs($qualita)->get("/tostatura/{$t->id}/pdf")->assertOk();
        $this->assertSame($t->pdf_sha256, hash('sha256', $pdf->getContent()));   // restituito identico all'archiviato
        $this->assertSame(['creata', 'riscaldamento_il', 'ora_x', 'ora_y', 'confermata', 'approvata'], $t->eventi->pluck('azione')->all());
        $this->assertSame(2, DB::table('log_export')->where('vista', 'report_tostatura')->count());
    }

    public function test_fasi_in_sequenza_obbligatoria_e_annullamento(): void
    {
        $op = User::factory()->create(['ruolo' => 'operatore']);
        $ricetta = RicettaTostatura::create(['codice' => '140x20', 'temperatura_c' => 140, 'permanenza_min' => 20, 'limite_critico_c' => 140]);
        $this->travelTo($this->utc('2026-11-20 06:50:00'));
        $this->piano('P1', ['L1']);
        $this->actingAs($op)->post('/tostatura', ['gs_piano_id' => 'P1', 'lotto' => 'L1', 'ricetta_id' => $ricetta->id])->assertSessionHasNoErrors();
        $t = Tostatura::firstOrFail();
        $this->assertSame('riscaldamento_il', RegistroTostature::faseCorrente($t));

        // Fuori sequenza: rifiutato dal server, anche a mano con motivo
        $this->actingAs($op)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_x'])->assertSessionHasErrors('campo');
        $this->actingAs($op)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_y', 'ora' => '2026-11-20T07:40', 'motivo' => 'm'])->assertSessionHasErrors('campo');
        $this->actingAs($op)->post("/tostatura/{$t->id}/conferma")->assertSessionHasErrors('conferma');
        $this->assertNull($t->fresh()->ora_x);

        $this->actingAs($op)->post("/tostatura/{$t->id}/ora", ['campo' => 'riscaldamento_il'])->assertSessionHasNoErrors();
        $this->travelTo($this->utc('2026-11-20 07:00:00'));
        $this->actingAs($op)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_x'])->assertSessionHasNoErrors();
        $this->travelTo($this->utc('2026-11-20 07:30:00'));
        $this->actingAs($op)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_y'])->assertSessionHasNoErrors();
        $this->assertSame('conferma', RegistroTostature::faseCorrente($t->fresh()));

        // Pulsanti senza "Ora X/Y"; la scheda riepilogo mantiene le diciture
        $html = $this->actingAs($op)->get("/tostatura/{$t->id}")->assertOk()->getContent();
        foreach (['Inizio Riscaldamento', 'Ingresso Primo Prodotto', 'Uscita Ultimo Prodotto', 'Conferma Operatore Tostatura', 'Ora X – inizio tostatura'] as $testo) {
            $this->assertStringContainsString($testo, $html);
        }
        $this->assertStringNotContainsString('X · Primo prodotto', $html);

        // Annullamento dell'ultima fase: motivo obbligatorio, valore conservato nello storico
        $this->actingAs($op)->post("/tostatura/{$t->id}/annulla-fase", [])->assertSessionHasErrors('motivo');
        $this->actingAs($op)->post("/tostatura/{$t->id}/annulla-fase", ['motivo' => 'premuto per errore'])->assertSessionHasNoErrors();
        $t->refresh();
        $this->assertNull($t->ora_y);
        $this->assertSame('ora_y', RegistroTostature::faseCorrente($t));
        $ev = $t->eventi->last();
        $this->assertSame(['fase_annullata', 'ora_y', '2026-11-20 07:30:00'], [$ev->azione, $ev->dettagli['campo'], $ev->dettagli['precedente']]);

        // Registrazione nata prima della sequenza (ora X senza riscaldamento): prosegue senza bloccarsi
        $vecchia = Tostatura::create(['macchina' => 'FORNOKING500', 'lotto' => 'L0', 'prodotto' => 'P', 'ricetta_id' => $ricetta->id, 'ricetta' => ['limite_critico_c' => 140]])->refresh();
        $vecchia->forceFill(['ora_x' => '2026-11-20 06:00:00'])->save();
        $this->assertSame('ora_y', RegistroTostature::faseCorrente($vecchia));
        $this->actingAs($op)->post("/tostatura/{$vecchia->id}/ora", ['campo' => 'ora_y'])->assertSessionHasNoErrors();
        $this->actingAs($op)->post("/tostatura/{$vecchia->id}/ora", ['campo' => 'riscaldamento_il', 'ora' => '2026-11-20T06:40', 'motivo' => 'non premuto'])
            ->assertSessionHasNoErrors();   // completata a mano
        $this->actingAs($op)->post("/tostatura/{$vecchia->id}/conferma")->assertSessionHasNoErrors();
    }

    public function test_nuova_tostatura_solo_da_piani_non_finiti_del_forno_abbinato(): void
    {
        $op = User::factory()->create(['ruolo' => 'operatore']);
        $admin = User::factory()->create(['ruolo' => 'admin']);
        $ricetta = RicettaTostatura::create(['codice' => '140x20', 'temperatura_c' => 140, 'permanenza_min' => 20, 'limite_critico_c' => 140]);
        $this->travelTo($this->utc('2026-11-20 06:50:00'));
        $this->piano('APERTO', ['L1', 'L2']);
        $this->piano('FINITO', ['L3'], finito: true, prodotto: 'Piano finito');
        $this->piano('ALTRO', ['L4'], 'FORNO PICCOLO', prodotto: 'Piano altro forno');
        $this->piano('VUOTO', []);

        $html = $this->actingAs($op)->get('/tostatura/nuova')->assertOk()->getContent();
        $this->assertStringContainsString('APERTO', $html);
        $this->assertStringNotContainsString('Piano finito', $html);
        $this->assertStringNotContainsString('Piano altro forno', $html);

        $base = ['ricetta_id' => $ricetta->id];
        $this->actingAs($op)->post('/tostatura', $base + ['lotto' => 'L1'])->assertSessionHasErrors('gs_piano_id');
        $this->actingAs($op)->post('/tostatura', $base + ['gs_piano_id' => 'FINITO', 'lotto' => 'L3'])->assertSessionHasErrors('gs_piano_id');
        $this->actingAs($op)->post('/tostatura', $base + ['gs_piano_id' => 'ALTRO', 'lotto' => 'L4'])->assertSessionHasErrors('gs_piano_id');
        $this->actingAs($op)->post('/tostatura', $base + ['gs_piano_id' => 'APERTO', 'lotto' => 'INVENTATO'])->assertSessionHasErrors('lotto');
        $this->actingAs($op)->post('/tostatura', $base + ['gs_piano_id' => 'APERTO', 'lotto' => 'L2', 'prodotto' => 'scritto a mano'])->assertSessionHasNoErrors();
        $t = Tostatura::firstOrFail();
        $this->assertSame(['L2', 'Pistacchio California intero'], [$t->lotto, $t->prodotto]);
        // Il lotto si cambia solo con un altro lotto del piano
        $this->actingAs($op)->post("/tostatura/{$t->id}/dati", ['lotto' => 'X9', 'ricetta_id' => $ricetta->id, 'motivo' => 'm'])->assertSessionHasErrors('lotto');

        // Piano senza carichi: lotto da scegliere prima della conferma (la prima scelta non chiede motivo)
        $this->actingAs($op)->post('/tostatura', $base + ['gs_piano_id' => 'VUOTO', 'avvia' => 'riscaldamento_il'])->assertSessionHasNoErrors();
        $v = Tostatura::latest('id')->firstOrFail();
        $this->assertSame('', $v->lotto);
        $this->travelTo($this->utc('2026-11-20 07:00:00'));
        $this->actingAs($op)->post("/tostatura/{$v->id}/ora", ['campo' => 'ora_x']);
        $this->travelTo($this->utc('2026-11-20 07:30:00'));
        $this->actingAs($op)->post("/tostatura/{$v->id}/ora", ['campo' => 'ora_y']);
        $this->actingAs($op)->post("/tostatura/{$v->id}/conferma")->assertSessionHasErrors('conferma');
        DB::table('gs_movimenti')->insert(['id' => 'v1', 'id_piano' => 'VUOTO', 'macchinario' => 'FORNO GRANDE', 'operazione' => 'CARICO', 'lotto' => 'L9', 'kg' => 100,
            'avvenuto_il' => '2026-11-20 07:01:00']);
        $this->actingAs($op)->get("/tostatura/{$v->id}")->assertOk()->assertSee('Imposta lotto');
        $this->actingAs($op)->post("/tostatura/{$v->id}/dati", ['lotto' => 'L9', 'ricetta_id' => $ricetta->id])->assertSessionHasNoErrors();
        $this->actingAs($op)->post("/tostatura/{$v->id}/conferma")->assertSessionHasNoErrors();

        // Abbinamento MES ↔ Google Sheet dalla Configurazione: cambia i piani proposti
        $this->actingAs($op)->post('/admin/macchinari-google-sheet', ['macchina_mes' => 'FORNOKING500', 'gs_macchinario' => 'FORNO PICCOLO'])->assertForbidden();
        $this->actingAs($admin)->get('/admin/configurazione')->assertOk()->assertSee('Macchinari MES e Google Sheet');
        $this->actingAs($admin)->post('/admin/macchinari-google-sheet', ['macchina_mes' => 'FORNOKING500', 'gs_macchinario' => 'FORNO PICCOLO'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('macchinari_google_sheet')->count());
        $this->assertSame(1, DB::table('audit_modifiche')->where('tabella', 'macchinari_google_sheet')->count());
        $this->actingAs($op)->get('/tostatura/nuova')->assertOk()->assertSee('Piano altro forno')->assertDontSee('APERTO');
    }

    public function test_postazione_operatori_con_link_senza_credenziali(): void
    {
        Storage::fake('local');
        $super = User::factory()->create(['ruolo' => 'superadmin']);
        $qualita = User::factory()->create(['ruolo' => 'qualita']);
        $ricetta = RicettaTostatura::create(['codice' => '140x20', 'temperatura_c' => 140, 'permanenza_min' => 20, 'limite_critico_c' => 140]);
        $this->travelTo($this->utc('2026-11-20 06:50:00'));
        $this->piano('P1', ['L1']);

        // Il SuperAdmin crea la postazione (link mostrato una volta) e l'elenco dei nomi
        $link = $this->actingAs($super)->post('/admin/postazioni', ['nome' => 'Tablet forno'])->assertSessionHasNoErrors()->getSession()->get('link_postazione');
        $this->assertStringContainsString('/postazione/', $link);
        $this->actingAs($super)->post('/admin/operatori-forno', ['nome' => 'Mario Rossi'])->assertSessionHasNoErrors();
        $this->actingAs($super)->post('/admin/operatori-forno', ['nome' => 'Ex Operatore']);
        $ex = OperatoreForno::where('nome', 'Ex Operatore')->firstOrFail();
        $this->actingAs($super)->post("/admin/operatori-forno/{$ex->id}/attivo", ['attivo' => 0]);
        $this->actingAs($super)->get('/admin/utenti')->assertOk()->assertDontSee('Postazione Tablet forno');
        // Anche l'Admin gestisce la postazione operatori; Qualità no
        $admin = User::factory()->create(['ruolo' => 'admin']);
        $this->actingAs($admin)->get('/tostatura')->assertSee('Postazione operatori');
        $this->actingAs($admin)->get('/admin/postazioni')->assertOk()->assertSee('Tablet forno')->assertSee('Mario Rossi');
        $this->actingAs($admin)->post('/admin/operatori-forno', ['nome' => 'Luca Admin'])->assertSessionHasNoErrors();
        $this->assertTrue(OperatoreForno::where('nome', 'Luca Admin')->exists());
        $this->actingAs($qualita)->get('/admin/postazioni')->assertForbidden();
        $this->assertStringNotContainsString('token_hash', (string) DB::table('audit_modifiche')->where('tabella', 'postazioni')->value('valore_nuovo'));
        Auth::logout();

        // Il SuperAdmin collegato che apre il link resta SuperAdmin (niente sostituzione dell'accesso)
        $this->actingAs($super)->get('/postazione/'.substr($link, strrpos($link, '/') + 1))->assertRedirect(route('tostatura.index'));
        $this->assertTrue(Auth::user()->is($super));
        $this->actingAs($super)->get('/tostatura')->assertOk()->assertSee('Filtra');
        Auth::logout();

        // Link sbagliato: niente accesso
        $this->get('/postazione/'.str_repeat('x', 48))->assertForbidden();
        $this->get('/operatori')->assertForbidden();

        // Apertura del link: solo la sezione operatori
        $codice = substr($link, strrpos($link, '/') + 1);
        $this->get("/postazione/{$codice}")->assertRedirect(route('operatori.index'))->assertCookie(Postazione::COOKIE);
        $this->get('/')->assertRedirect(route('operatori.index'));
        $this->get('/tostatura')->assertRedirect(route('operatori.index'));
        $this->get('/admin/configurazione')->assertRedirect(route('operatori.index'));

        // Prima di tutto "Chi sei?": nome dall'elenco degli operatori attivi
        $this->get('/operatori')->assertRedirect(route('operatori.chi'));
        $this->get('/operatori/nuova')->assertRedirect(route('operatori.chi'));
        $this->get('/operatori/chi')->assertOk()->assertSee('Chi sei?')->assertSee('Mario Rossi')->assertDontSee('Ex Operatore');
        $this->post('/operatori/chi', ['operatore_nome' => 'Ex Operatore'])->assertSessionHasErrors('operatore_nome');
        $this->post('/operatori/chi', ['operatore_nome' => 'Mario Rossi'])->assertRedirect(route('operatori.index'));
        $this->get('/operatori')->assertOk()->assertSee('Mario Rossi')->assertSee('Cambia operatore');
        $this->get('/operatori')->assertSee("sessionStorage.getItem('operatore_postazione')", false);
        // Pagina chiusa e riaperta: il browser non ricorda l'operatore, il server lo dimentica e chiede di nuovo
        $this->get('/operatori/chi?chiusa=1')->assertOk()->assertSee('Chi sei?');
        $this->get('/operatori')->assertRedirect(route('operatori.chi'));
        $this->post('/operatori/chi', ['operatore_nome' => 'Mario Rossi'])->assertRedirect(route('operatori.index'));

        // Nuova tostatura: piano, ricetta, un solo pulsante "Inizia" che registra anche Inizio Riscaldamento
        $this->get('/operatori/nuova?piano=P1')->assertOk()->assertSee('Inizia')->assertDontSee('Solo crea');
        $this->post('/operatori', ['gs_piano_id' => 'P1', 'lotto' => 'L1', 'ricetta_id' => $ricetta->id])->assertSessionHasNoErrors();
        $t = Tostatura::firstOrFail();
        $this->assertSame('2026-11-20 06:50:00', $t->getRawOriginal('riscaldamento_il'));
        $this->assertSame(['Mario Rossi', 'Mario Rossi'], $t->eventi()->orderBy('id')->get()->map(fn ($e) => $e->dettagli['operatore_dichiarato'] ?? null)->all());
        $this->get('/operatori')->assertOk()->assertSee('L1')->assertSee('Ingresso Primo Prodotto')->assertDontSee('Ricette e limiti');

        $this->travelTo($this->utc('2026-11-20 07:00:00'));
        $this->post("/operatori/{$t->id}/ora", ['campo' => 'ora_x'])->assertSessionHasNoErrors();
        $this->travelTo($this->utc('2026-11-20 07:30:00'));
        $this->post("/operatori/{$t->id}/ora", ['campo' => 'ora_y'])->assertSessionHasNoErrors();
        $this->get("/operatori/{$t->id}")->assertOk()->assertSee('Chi conferma?')->assertSee('<option value="Mario Rossi" selected', false)->assertDontSee('Ex Operatore');
        $this->assertSame('Mario Rossi', $t->eventi()->where('azione', 'ora_y')->first()->dettagli['operatore_dichiarato']);
        $this->post("/operatori/{$t->id}/conferma", [])->assertSessionHasErrors('operatore_nome');
        $this->post("/operatori/{$t->id}/conferma", ['operatore_nome' => 'Ex Operatore'])->assertSessionHasErrors('operatore_nome');
        $this->post("/operatori/{$t->id}/conferma", ['operatore_nome' => 'Mario Rossi'])->assertSessionHasNoErrors()->assertRedirect(route('operatori.index'));
        $t->refresh();
        $this->assertSame(['confermata', 'Mario Rossi'], [$t->stato, $t->operatore_nome]);
        $this->get('/operatori')->assertOk()->assertDontSee('L1');   // non è più in corso
        $this->get("/operatori/{$t->id}")->assertRedirect(route('operatori.index'));

        // Dalla postazione la pagina di login è sempre raggiungibile: esce dalla postazione e mostra il login
        $this->get('/login')->assertRedirect(route('login'))->assertCookieExpired(Postazione::COOKIE);
        $this->assertGuest();
        $this->get('/login')->assertOk()->assertSee('Accedi');
        $this->post('/login', ['email' => $super->email, 'password' => 'password'])->assertRedirect(route('panoramica'));
        $this->get('/tostatura')->assertOk()->assertSee('Filtra');
        $this->get('/operatori')->assertRedirect(route('tostatura.index'));   // l'Admin non vede la schermata operatori
        Auth::logout();
        $this->withCookie(Postazione::COOKIE, $codice)->get('/operatori')->assertRedirect(route('operatori.chi'));   // il tablet rientra e chiede chi sei

        // Esci dalla postazione: si torna al login e il cookie del tablet viene tolto
        $this->post('/operatori/esci')->assertRedirect(route('login'))->assertCookieExpired(Postazione::COOKIE);
        $this->assertGuest();

        // La Qualità vede il nome dichiarato e approva
        $this->actingAs($qualita)->get("/tostatura/{$t->id}")->assertOk()->assertSee('Mario Rossi')->assertSee('nome scelto dall\'elenco', false);
        $this->actingAs($qualita)->post("/tostatura/{$t->id}/approva", ['decisione' => 'bloccato', 'nc_numero' => 'NC-1'])->assertSessionHasNoErrors();
        Auth::logout();

        // Sessione scaduta: il cookie della postazione la riapre; nuovo link: il vecchio smette di funzionare
        $this->flushSession();
        $this->withCookie(Postazione::COOKIE, $codice)->get('/operatori')->assertRedirect(route('operatori.chi'));
        $p = Postazione::firstOrFail();
        $this->actingAs($super)->post("/admin/postazioni/{$p->id}/rigenera")->assertSessionHas('link_postazione');
        Auth::logout();
        $this->flushSession();
        $this->get("/postazione/{$codice}")->assertForbidden();
        $this->withCookie(Postazione::COOKIE, $codice)->get('/operatori')->assertForbidden();
        $this->assertGreaterThan(0, DB::table('log_accessi')->where('evento', 'login_postazione')->count());
    }

    public function test_eliminazione_solo_admin_e_logica(): void
    {
        $admin = User::factory()->create(['ruolo' => 'admin']);
        $qualita = User::factory()->create(['ruolo' => 'qualita']);
        $op = User::factory()->create(['ruolo' => 'operatore']);
        $ricetta = RicettaTostatura::create(['codice' => '140x20', 'temperatura_c' => 140, 'permanenza_min' => 20, 'limite_critico_c' => 140]);
        $this->travelTo($this->utc('2026-11-20 06:50:00'));
        $this->piano('P1', ['L1']);
        $this->actingAs($op)->post('/tostatura', ['gs_piano_id' => 'P1', 'lotto' => 'L1', 'ricetta_id' => $ricetta->id]);
        $t = Tostatura::firstOrFail();

        $this->actingAs($admin)->get('/tostatura')->assertOk()->assertSee('Elimina');
        $this->actingAs($qualita)->get('/tostatura')->assertOk()->assertDontSee('title="Elimina la registrazione"', false);
        $this->actingAs($op)->delete("/tostatura/{$t->id}", ['motivo' => 'x'])->assertForbidden();
        $this->actingAs($qualita)->delete("/tostatura/{$t->id}", ['motivo' => 'x'])->assertForbidden();
        $this->actingAs($qualita)->get('/tostatura?stato=eliminate')->assertForbidden();
        $this->actingAs($admin)->delete("/tostatura/{$t->id}", [])->assertSessionHasErrors('motivo');

        $this->actingAs($admin)->delete("/tostatura/{$t->id}", ['motivo' => 'registrazione di prova'])->assertRedirect(route('tostatura.index'));
        $this->assertSame(0, Tostatura::count());
        $eliminata = Tostatura::withTrashed()->findOrFail($t->id);   // resta nel database
        $this->assertSame(['registrazione di prova', $admin->id], [$eliminata->eliminata_motivo, $eliminata->eliminata_da]);
        $this->assertSame('eliminata', $eliminata->eventi->last()->azione);
        $this->actingAs($admin)->get("/tostatura/{$t->id}")->assertNotFound();
        $this->actingAs($admin)->get('/tostatura')->assertOk()->assertDontSee('>L1<', false);
        $this->actingAs($admin)->get('/tostatura?stato=eliminate')->assertOk()->assertSee('registrazione di prova')->assertSee('Eliminata');

        // Le approvate non si eliminano
        $a = Tostatura::create(['macchina' => 'FORNOKING500', 'lotto' => 'L9', 'prodotto' => 'P', 'ricetta_id' => $ricetta->id, 'ricetta' => ['limite_critico_c' => 140]]);
        $a->forceFill(['stato' => 'approvata'])->save();
        $this->actingAs($admin)->delete("/tostatura/{$a->id}", ['motivo' => 'x'])->assertSessionHasErrors('stato');
        $this->assertFalse($a->fresh()->trashed());
    }

    public function test_approvatore_diverso_dall_operatore_e_rilascio_non_conforme_motivato(): void
    {
        $qualita = User::factory()->create(['ruolo' => 'qualita']);
        $altra = User::factory()->create(['ruolo' => 'qualita']);
        $ricetta = RicettaTostatura::create(['codice' => '140x20', 'temperatura_c' => 140, 'permanenza_min' => 20, 'limite_critico_c' => 140]);
        $this->travelTo($this->utc('2026-11-20 07:00:00'));
        $this->piano('P1', ['L1']);
        $this->actingAs($qualita)->post('/tostatura', ['gs_piano_id' => 'P1', 'lotto' => 'L1', 'ricetta_id' => $ricetta->id, 'avvia' => 'riscaldamento_il']);
        $t = Tostatura::firstOrFail();
        $this->actingAs($qualita)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_x'])->assertSessionHasNoErrors();
        $this->travelTo($this->utc('2026-11-20 07:10:00'));
        $this->actingAs($qualita)->post("/tostatura/{$t->id}/ora", ['campo' => 'ora_y']);
        $this->actingAs($qualita)->post("/tostatura/{$t->id}/conferma")->assertSessionHasNoErrors();

        $this->actingAs($qualita)->post("/tostatura/{$t->id}/approva", ['decisione' => 'rilasciato', 'note' => 'ok'])->assertSessionHasErrors('decisione');
        // Nessuna lettura: incompleta → per rilasciare serve una motivazione
        $this->actingAs($altra)->post("/tostatura/{$t->id}/approva", ['decisione' => 'rilasciato'])->assertSessionHasErrors('note');
        $this->actingAs($altra)->post("/tostatura/{$t->id}/riapri", ['motivo' => 'ora Y da verificare'])->assertSessionHasNoErrors();
        $this->assertSame('aperta', $t->fresh()->stato);
    }

    public function test_importazione_google_sheet_da_xlsx(): void
    {
        $libro = new Spreadsheet;
        $mov = $libro->getActiveSheet()->setTitle('Selezione e cernita');
        $mov->fromArray([
            ['LogTime', 'IDPiano', 'IDSelezione', 'Macchinario', 'TipologiaSelezione', 'OPERAZIONE', 'TipologiaProdotto', 'LOTTO_OMNI', 'LOTTO_FORNITORE', 'Data', 'Ora', 'KG_OPERAZIONE', 'Note', 'CampionePrelevato', 'EtichettaInserita', 'PesoScrittoSaccone', 'NumeroCernita', 'FotoOperazione', 'Operatore'],
            ['14/12/2026 08:49:00', '81c3cf81', 'beb23ba3', 'FORNO GRANDE', 'Selezione', 'CARICO', null, '3246-34526280', '241BLENDSELEZ#10', 46370, '08:49:46', 1110, null, null, null, null, null, null, 'Marco'],
            ['14/12/2026 08:50:00', 'aaaa', 'cccc', 'FENIX', 'Selezione', 'CARICO', null, 'X', null, 46370, '08:50:00', 10, null, null, null, null, null, null, 'Marco'],
        ]);
        $piani = $libro->createSheet()->setTitle('PianificazioneSelezione');
        $piani->fromArray([
            ['IDPianificazione', 'LogTime', 'Macchinario', 'ProdottoOmogeneoInSelezione', 'Qta', 'Finito', 'LogFine', 'Note'],
            ['81c3cf81', '14/12/2026 08:49:00', 'FORNO GRANDE', 'Usa intero x zaff 3', null, false, null, null],
        ]);
        $file = tempnam(sys_get_temp_dir(), 'gs').'.xlsx';
        (new Xlsx($libro))->save($file);

        $r = (new ImportatoreFoglio(new FileXlsx($file)))->importa(true);
        $this->assertSame(1, $r['movimenti']['importate']);   // solo i forni
        $m = DB::table('gs_movimenti')->first();
        $this->assertSame('2026-12-14 07:49:46', (string) $m->avvenuto_il);   // 08:49:46 ora italiana
        $this->assertSame('CARICO', $m->operazione);
        $this->assertSame('Usa intero x zaff 3', DB::table('gs_piani')->value('prodotto'));
        @unlink($file);

        // Il link di scelta del piano si chiama "Utilizza"; il nome prodotto con "Usa" resta com'è
        $this->travelTo($this->utc('2026-12-14 09:00:00'));
        $html = $this->actingAs(User::factory()->create(['ruolo' => 'operatore']))->get('/tostatura/nuova')->assertOk()->getContent();
        $this->assertStringContainsString('>Utilizza</a>', $html);
        $this->assertStringNotContainsString('>Usa</a>', $html);
        $this->assertStringContainsString('Usa intero x zaff 3', $html);
    }

    public function test_verifica_abbinamento_forno(): void
    {
        $this->seed(MacchineSeeder::class);
        $id = DB::table('macchine')->where('codice', 'FORNOKING500')->value('id');
        $base = now()->utc()->subDays(2)->startOfHour();
        for ($i = 0; $i < 16; $i++) {   // 4 ore: le prime 2 acceso, poi spento
            $ts = $base->copy()->addMinutes(15 * $i);
            DB::table('campioni_mes')->insert(['macchina_id' => $id, 'fobject' => 'FORNOKING500', 'fchannel' => 'HIST',
                'ftimestamp_originale' => $ts->format('Y-m-d H:i:s.v'), 'frow' => 1, 'ts_utc' => $ts->format('Y-m-d H:i:s'),
                'valori' => json_encode(['FVALUE02' => $i < 8 ? '141,2' : '30,0'])]);
        }
        foreach ([['FORNO GRANDE', 30], ['FORNO PICCOLO', 170]] as $n => [$forno, $minuti]) {
            DB::table('gs_movimenti')->insert(['id' => 'm'.$n, 'macchinario' => $forno, 'operazione' => 'CARICO',
                'avvenuto_il' => $base->copy()->addMinutes($minuti)->format('Y-m-d H:i:s')]);
        }
        $this->artisan('tostatura:verifica-forno')
            ->expectsTable(['Forno nel Google Sheet', 'Movimenti', 'Con FORNOKING500 acceso (±20 min)',
                'Con FORNOKING500 spento da 1 h prima a 1 h dopo', 'Tempo FORNOKING500 acceso con movimenti del forno (±90 min)'], [
                    ['FORNO GRANDE', 1, '100,0 %', '0,0 %', '100,0 %'], ['FORNO GRANDE 2', 0, 'n.d.', 'n.d.', '0,0 %'],
                    ['FORNO PICCOLO', 1, '0,0 %', '100,0 %', '25,0 %'],
                ])->assertExitCode(0);
    }
}
