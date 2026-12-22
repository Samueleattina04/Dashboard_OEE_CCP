<?php

namespace Tests\Feature;

use App\GoogleSheet\SorgenteFoglio;
use App\Models\OperatoreForno;
use App\Models\Postazione;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** Google Sheet finto in memoria: conta le richieste e può fallire. */
class FoglioFinto implements SorgenteFoglio
{
    public int $richieste = 0;

    public bool $rotto = false;

    /** @var array<string, list<list<mixed>>> */
    public array $schede = [
        'PianificazioneSelezione' => [['IDPianificazione', 'Macchinario', 'ProdottoOmogeneoInSelezione', 'LogTime', 'Finito']],
        'Selezione e cernita' => [['IDSelezione', 'Macchinario', 'OPERAZIONE', 'IDPiano', 'LOTTO_OMNI', 'KG_OPERAZIONE']],
    ];

    public function righe(string $scheda, int $da, int $a, string $ultimaColonna): array
    {
        $this->richieste++;
        if ($this->rotto) {
            throw new RuntimeException('API non raggiungibili');
        }

        return array_slice($this->schede[$scheda], $da - 1, $a - $da + 1);
    }

    public function aggiungiPiano(string $id, string $prodotto): void
    {
        $this->schede['PianificazioneSelezione'][] = [$id, 'FORNO GRANDE', $prodotto, now()->setTimezone('Europe/Rome')->format('d/m/Y H:i'), 'FALSE'];
    }
}

class AggiornamentoFoglioTest extends TestCase
{
    use RefreshDatabase;

    public function test_piani_letti_all_ingresso_dell_operatore_e_con_aggiorna(): void
    {
        config(['tostatura.google.foglio_id' => 'foglio-prova', 'tostatura.google.credenziali' => '/non/usato.json']);
        $finto = new FoglioFinto;
        $finto->aggiungiPiano('P9', 'Pistacchio ingresso');
        $this->app->instance(SorgenteFoglio::class, $finto);
        OperatoreForno::create(['nome' => 'Mario Rossi', 'attivo' => true]);
        [, $codice] = Postazione::crea('Tablet forno', null);

        // Ingresso dell'operatore: il foglio viene letto
        $this->get("/postazione/{$codice}")->assertRedirect(route('operatori.index'));
        $this->assertSame(0, $finto->richieste);
        $this->post('/operatori/chi', ['operatore_nome' => 'Mario Rossi'])->assertRedirect(route('operatori.index'))->assertSessionMissing('avviso');
        $this->assertGreaterThan(0, $finto->richieste);
        $this->assertTrue(DB::table('gs_piani')->where('id', 'P9')->exists());

        // Pulsante Aggiorna subito dopo: niente nuova lettura (al massimo una al minuto)
        $finto->aggiungiPiano('P10', 'Pistacchio pulsante');
        $prima = $finto->richieste;
        $this->get('/operatori/nuova')->assertOk()->assertSee('Aggiorna')->assertSee('Piani letti dal Google Sheet alle')->assertDontSee('Pistacchio pulsante');
        $this->post('/operatori/aggiorna-piani')->assertRedirect(route('operatori.nuova'))->assertSessionHas('ok', fn ($m) => str_contains($m, 'già aggiornati'));
        $this->assertSame($prima, $finto->richieste);

        // Due minuti dopo il pulsante rilegge il foglio
        $this->travel(2)->minutes();
        $this->post('/operatori/aggiorna-piani')->assertSessionHas('ok', 'Piani aggiornati dal Google Sheet adesso.');
        $this->get('/operatori/nuova')->assertOk()->assertSee('Pistacchio pulsante');

        // API non raggiungibili: avviso, si continua con i dati già letti
        $this->travel(2)->minutes();
        $finto->rotto = true;
        $this->post('/operatori/aggiorna-piani')->assertSessionHas('avviso', fn ($m) => str_contains($m, 'non riuscita') && ! str_contains($m, 'Motivo'));
        $this->get('/operatori/nuova')->assertOk()->assertSee('Pistacchio pulsante');
        $this->assertNotNull(DB::table('gs_sync')->whereNotNull('errore')->first());
        Auth::logout();

        // Stesso pulsante nella Nuova tostatura di Admin; la Direzione non registra tostature
        $finto->rotto = false;
        $this->travel(2)->minutes();
        $admin = User::factory()->create(['ruolo' => 'admin']);
        $this->actingAs($admin)->get('/tostatura/nuova')->assertOk()->assertSee('Aggiorna');
        $this->actingAs($admin)->post('/tostatura/aggiorna-piani')->assertRedirect(route('tostatura.nuova'))->assertSessionHas('ok');
        $finto->rotto = true;
        $this->travel(2)->minutes();
        $this->actingAs($admin)->post('/tostatura/aggiorna-piani')->assertSessionHas('avviso', fn ($m) => str_contains($m, 'Motivo: API non raggiungibili'));
        $finto->rotto = false;
        $direzione = User::factory()->create(['ruolo' => 'direzione']);
        $this->actingAs($direzione)->post('/tostatura/aggiorna-piani')->assertForbidden();
    }

    public function test_nessuna_lettura_automatica_se_minuti_zero(): void
    {
        config(['tostatura.google.foglio_id' => 'foglio-prova', 'tostatura.google.credenziali' => '/non/usato.json', 'tostatura.google.minuti' => 0]);
        $eventi = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'gsheet:importa'));
        $this->assertCount(1, $eventi);
        $this->assertFalse($eventi->first()->filtersPass($this->app));
    }
}
