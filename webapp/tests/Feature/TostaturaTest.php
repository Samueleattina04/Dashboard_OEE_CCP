<?php

namespace Tests\Feature;

use App\Domain\ValutazioneTostatura;
use App\GoogleSheet\FileXlsx;
use App\GoogleSheet\ImportatoreFoglio;
use App\Mes\SorgenteNetProLive;
use App\Models\RicettaTostatura;
use App\Models\Tostatura;
use App\Models\User;
use App\Services\Tostatura\RegistroTostature;
use Database\Seeders\MacchineSeeder;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->actingAs($operatore)->post('/tostatura', ['lotto' => '3246-34526280', 'prodotto' => 'Pistacchio California intero',
            'ricetta_id' => $ricetta->id, 'avvia' => 'riscaldamento_il'])->assertRedirect();
        $t = Tostatura::firstOrFail();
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
        $this->actingAs($op)->post('/tostatura', ['lotto' => 'L1', 'prodotto' => 'P', 'ricetta_id' => $ricetta->id])->assertSessionHasNoErrors();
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

    public function test_approvatore_diverso_dall_operatore_e_rilascio_non_conforme_motivato(): void
    {
        $qualita = User::factory()->create(['ruolo' => 'qualita']);
        $altra = User::factory()->create(['ruolo' => 'qualita']);
        $ricetta = RicettaTostatura::create(['codice' => '140x20', 'temperatura_c' => 140, 'permanenza_min' => 20, 'limite_critico_c' => 140]);
        $this->travelTo($this->utc('2026-11-20 07:00:00'));
        $this->actingAs($qualita)->post('/tostatura', ['lotto' => 'L1', 'prodotto' => 'P', 'ricetta_id' => $ricetta->id, 'avvia' => 'riscaldamento_il']);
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
