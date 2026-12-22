<?php

namespace App\Http\Controllers;

use App\GoogleSheet\AggiornamentoFoglio;
use App\Models\AbbinamentoMacchinario;
use App\Models\AuditModifica;
use App\Models\RicettaTostatura;
use App\Models\Tostatura;
use App\Services\Tostatura\ControlloFoglio;
use App\Services\Tostatura\RegistroTostature;
use App\Support\Audit;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Report di tostatura per lotto – CCP2 (rif. IO-80). */
class TostaturaController extends Controller
{
    public function __construct(private readonly RegistroTostature $registro) {}

    public function index(Request $request)
    {
        $filtri = $request->validate([
            'stato' => ['nullable', Rule::in([...array_keys(Tostatura::STATI), 'eliminate'])],
            'lotto' => ['nullable', 'string', 'max:80'],
            'dal' => ['nullable', 'date'], 'al' => ['nullable', 'date'],
        ]);
        $q = Tostatura::with(['operatore', 'approvatore'])->orderByRaw("CASE stato WHEN 'aperta' THEN 0 WHEN 'confermata' THEN 1 ELSE 2 END")
            ->orderByDesc('id');
        if (($filtri['stato'] ?? null) === 'eliminate') {
            $this->richiedi($request->user()->puoEliminareTostatura());
            $q->onlyTrashed()->with('eliminataDa');
            unset($filtri['stato']);
            $filtri['eliminate'] = true;
        }
        foreach (['stato' => '=', 'lotto' => 'like'] as $campo => $op) {
            if (! empty($filtri[$campo])) {
                $q->where($campo, $op, $op === 'like' ? '%'.$filtri[$campo].'%' : $filtri[$campo]);
            }
        }
        $tz = config('dashboard.timezone_locale', 'Europe/Rome');
        if (! empty($filtri['dal'])) {
            $q->where('created_at', '>=', (new DateTimeImmutable($filtri['dal'], new DateTimeZone($tz)))->setTimezone(new DateTimeZone('UTC')));
        }
        if (! empty($filtri['al'])) {
            $q->where('created_at', '<', (new DateTimeImmutable($filtri['al'], new DateTimeZone($tz)))->modify('+1 day')->setTimezone(new DateTimeZone('UTC')));
        }
        $tostature = $q->paginate(30)->withQueryString();
        $esiti = [];
        foreach ($tostature as $t) {
            $esiti[$t->id] = $this->registro->valuta($t)['riepilogo'] ?? null;
        }

        return view('tostatura.index', [
            'tostature' => $tostature, 'esiti' => $esiti, 'filtri' => $filtri,
            'forno' => $this->statoForno(), 'gs' => DB::table('gs_sync')->get()->keyBy('scheda'),
        ]);
    }

    public function nuova(Request $request, ControlloFoglio $foglio)
    {
        $this->richiedi($request->user()->puoRegistrareTostatura());
        $piani = $foglio->pianiRecenti();
        $scelto = $request->filled('piano') ? $piani->firstWhere('id', $request->query('piano')) : null;

        return view('tostatura.nuova', [
            'piani' => $piani, 'scelto' => $scelto,
            'ricette' => RicettaTostatura::where('attiva', true)->orderBy('codice')->get(),
            'macchinario' => AbbinamentoMacchinario::gsDi(), 'forno' => $this->statoForno(),
            'aggiornatoIl' => AggiornamentoFoglio::ultimoAggiornamento(),
        ]);
    }

    /** Pulsante Aggiorna in Nuova tostatura: rilegge subito il Google Sheet. */
    public function aggiornaPiani(Request $request, AggiornamentoFoglio $aggiornamento)
    {
        $this->richiedi($request->user()->puoRegistrareTostatura());
        $esito = $aggiornamento->aggiorna();
        // Ad Admin e SuperAdmin si mostra anche il motivo tecnico dell'errore
        $messaggio = $esito['messaggio'].(isset($esito['dettaglio']) && $request->user()->puoConfigurare() ? ' Motivo: '.$esito['dettaglio'] : '');

        return redirect()->route('tostatura.nuova')->with($esito['ok'] ? 'ok' : 'avviso', $messaggio);
    }

    public function crea(Request $request)
    {
        $this->richiedi($request->user()->puoRegistrareTostatura());
        $dati = $request->validate([
            'gs_piano_id' => ['required', 'string', 'max:20'], 'lotto' => ['nullable', 'string', 'max:80'],
            'ricetta_id' => ['required', 'integer', Rule::exists('ricette_tostatura', 'id')->where('attiva', true)],
            'avvia' => ['nullable', Rule::in(['riscaldamento_il'])],
        ]);
        $t = $this->registro->crea($dati, $request->user());
        if (! empty($dati['avvia'])) {
            $this->registro->registraOra($t, $dati['avvia'], $request->user());
        }

        return redirect()->route('tostatura.mostra', $t)->with('ok', 'Registrazione creata.');
    }

    public function mostra(Request $request, Tostatura $tostatura, ControlloFoglio $foglio)
    {
        $tostatura->load(['eventi.utente', 'operatore', 'approvatore', 'ricettaTostatura']);

        return view('tostatura.mostra', [
            't' => $tostatura, 'v' => $this->registro->valuta($tostatura), 'controllo' => $foglio->controlla($tostatura),
            'ricette' => RicettaTostatura::where('attiva', true)->orWhere('id', $tostatura->ricetta_id)->orderBy('codice')->get(),
            'forno' => $this->statoForno(), 'campiOra' => RegistroTostature::CAMPI_ORA, 'fasi' => RegistroTostature::FASI,
            'lottiPiano' => $tostatura->gs_piano_id ? $foglio->lottiDelPiano($tostatura->gs_piano_id) : [],
        ]);
    }

    public function ora(Request $request, Tostatura $tostatura)
    {
        $this->richiedi($request->user()->puoRegistrareTostatura());
        $dati = $request->validate([
            'campo' => ['required', Rule::in(array_keys(RegistroTostature::CAMPI_ORA))],
            'ora' => ['nullable', 'date'], 'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        $manuale = ! empty($dati['ora'])
            ? new DateTimeImmutable($dati['ora'], new DateTimeZone(config('dashboard.timezone_locale', 'Europe/Rome'))) : null;
        $this->registro->registraOra($tostatura, $dati['campo'], $request->user(), $manuale, $dati['motivo'] ?? null);

        return back()->with('ok', RegistroTostature::CAMPI_ORA[$dati['campo']].': registrato.');
    }

    public function dati(Request $request, Tostatura $tostatura)
    {
        $this->richiedi($request->user()->puoRegistrareTostatura());
        $dati = $request->validate([
            'lotto' => ['required', 'string', 'max:80'], 'prodotto' => ['nullable', 'string', 'max:200'],
            'ricetta_id' => ['required', 'integer', Rule::exists('ricette_tostatura', 'id')], 'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        $this->registro->modificaDati($tostatura, $dati, $request->user(), $dati['motivo'] ?? null);

        return back()->with('ok', 'Dati aggiornati.');
    }

    public function conferma(Request $request, Tostatura $tostatura)
    {
        $this->richiedi($request->user()->puoRegistrareTostatura());
        $this->registro->conferma($tostatura, $request->user());

        return back()->with('ok', 'Registrazione confermata: ora la Qualità può approvarla.');
    }

    public function annullaFase(Request $request, Tostatura $tostatura)
    {
        $this->richiedi($request->user()->puoRegistrareTostatura());
        $this->registro->annullaUltimaFase($tostatura, $request->user(), $request->validate(['motivo' => ['required', 'string', 'max:500']])['motivo']);

        return back()->with('ok', 'Ultima fase annullata: registrala di nuovo con il pulsante.');
    }

    public function elimina(Request $request, Tostatura $tostatura)
    {
        $this->richiedi($request->user()->puoEliminareTostatura());
        $this->registro->elimina($tostatura, $request->user(), $request->validate(['motivo' => ['required', 'string', 'max:500']])['motivo']);
        Audit::registra('eliminazione', $tostatura, ['id' => $tostatura->id, 'lotto' => $tostatura->lotto, 'motivo' => $tostatura->eliminata_motivo]);

        return redirect()->route('tostatura.index')->with('ok', "Registrazione n. {$tostatura->id} eliminata (resta consultabile con il filtro Stato → Eliminate).");
    }

    public function riapri(Request $request, Tostatura $tostatura)
    {
        $this->richiedi($request->user()->puoApprovareTostatura());
        $this->registro->riapri($tostatura, $request->user(), $request->validate(['motivo' => ['required', 'string', 'max:500']])['motivo']);

        return back()->with('ok', 'Registrazione riaperta e restituita all\'operatore.');
    }

    public function approva(Request $request, Tostatura $tostatura)
    {
        $this->richiedi($request->user()->puoApprovareTostatura());
        $dati = $request->validate([
            'decisione' => ['required', Rule::in(['rilasciato', 'bloccato'])],
            'nc_numero' => ['nullable', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->registro->approva($tostatura, $request->user(), $dati['decisione'], $dati['nc_numero'] ?? null, $dati['note'] ?? null);

        return back()->with('ok', 'Report approvato e archiviato in PDF.');
    }

    /** PDF: quello archiviato se approvato (identico, verificato con l'impronta), altrimenti un'anteprima "BOZZA". */
    public function pdf(Request $request, Tostatura $tostatura)
    {
        $nome = sprintf('Report_tostatura_%s_%06d.pdf', preg_replace('/[^A-Za-z0-9._-]+/', '-', $tostatura->lotto), $tostatura->id);
        if ($tostatura->stato === 'approvata' && $tostatura->pdf_percorso) {
            $contenuto = Storage::disk('local')->get($tostatura->pdf_percorso);
            abort_if($contenuto === null || hash('sha256', $contenuto) !== $tostatura->pdf_sha256, 500,
                'Il PDF archiviato non corrisponde all\'impronta registrata: avvisare l\'amministratore.');
        } else {
            $contenuto = $this->registro->pdf($tostatura, true);
            $nome = 'BOZZA_'.$nome;
        }
        DB::table('log_export')->insert(['user_id' => $request->user()->id, 'vista' => 'report_tostatura', 'formato' => 'pdf',
            'filtri' => json_encode(['tostatura_id' => $tostatura->id, 'bozza' => $tostatura->stato !== 'approvata']), 'righe' => 1,
            'creato_il' => now()]);

        return response($contenuto, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$nome.'"']);
    }

    public function ricette(Request $request)
    {
        $this->richiedi($request->user()->puoApprovareTostatura());

        return view('tostatura.ricette', ['ricette' => RicettaTostatura::orderByDesc('attiva')->orderBy('codice')->get()]);
    }

    public function salvaRicetta(Request $request)
    {
        $this->richiedi($request->user()->puoApprovareTostatura());
        $dati = $request->validate([
            'id' => ['nullable', 'integer', 'exists:ricette_tostatura,id'],
            'codice' => ['required', 'string', 'max:40', Rule::unique('ricette_tostatura', 'codice')->ignore($request->input('id'))],
            'descrizione' => ['nullable', 'string', 'max:200'],
            'temperatura_c' => ['required', 'numeric', 'between:20,400'],
            'permanenza_min' => ['required', 'integer', 'between:1,600'],
            'limite_critico_c' => ['required', 'numeric', 'between:20,400'],
            'attiva' => ['nullable', 'boolean'],
        ]);
        $dati['attiva'] = $request->boolean('attiva');
        $ricetta = ! empty($dati['id']) ? RicettaTostatura::findOrFail($dati['id']) : new RicettaTostatura;
        $prima = $ricetta->exists ? $ricetta->only(['codice', 'descrizione', 'temperatura_c', 'permanenza_min', 'limite_critico_c', 'attiva']) : null;
        unset($dati['id']);
        $ricetta->fill($dati)->save();
        AuditModifica::create(['user_id' => $request->user()->id, 'tabella' => 'ricette_tostatura', 'record_id' => $ricetta->id,
            'azione' => $prima ? 'modifica' : 'creazione', 'valore_precedente' => $prima,
            'valore_nuovo' => $ricetta->only(['codice', 'descrizione', 'temperatura_c', 'permanenza_min', 'limite_critico_c', 'attiva'])]);

        return back()->with('ok', "Ricetta {$ricetta->codice} salvata. Le registrazioni già create mantengono i valori con cui sono nate.");
    }

    /** Ultima lettura al minuto del segnale CCP e salute del campionamento (ultimi 60 minuti). */
    private function statoForno(): array
    {
        $base = DB::table('forno_letture')->where('macchina', config('tostatura.macchina'))->where('segnale', config('tostatura.segnale_ccp'));
        $ultima = (clone $base)->orderByDesc('minuto')->first();
        $daOra = now()->utc()->subMinutes(60)->format('Y-m-d H:i:s');

        return [
            'macchina' => config('tostatura.macchina'), 'segnale' => config('tostatura.segnale_ccp'), 'ultima' => $ultima,
            'eta_minuti' => $ultima ? (int) floor((now()->utc()->getTimestamp() - (new DateTimeImmutable($ultima->minuto, new DateTimeZone('UTC')))->getTimestamp()) / 60) : null,
            'valide_ultima_ora' => (clone $base)->where('minuto', '>=', $daOra)->where('valida', true)->count(),
            // Lettura fermata di proposito (piano chiuso): l'ultima registrazione del forno lo indica
            'ferma' => Tostatura::where('macchina', config('tostatura.macchina'))->orderByDesc('id')->first(['id', 'registrazione_interrotta_il', 'registrazione_motivo']),
        ];
    }

    private function richiedi(bool $permesso): void
    {
        abort_unless($permesso, 403, 'Non hai i permessi per questa operazione.');
    }
}
