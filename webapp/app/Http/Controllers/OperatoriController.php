<?php

namespace App\Http\Controllers;

use App\GoogleSheet\AggiornamentoFoglio;
use App\Http\Middleware\RichiedePostazione;
use App\Models\AbbinamentoMacchinario;
use App\Models\OperatoreForno;
use App\Models\Postazione;
use App\Models\RicettaTostatura;
use App\Models\Tostatura;
use App\Services\Tostatura\ControlloFoglio;
use App\Services\Tostatura\RegistroTostature;
use App\Support\LogAccessi;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Postazione operatori (link senza username e password): solo tostature in corso, nuova tostatura e fasi.
 * Le regole sono quelle di RegistroTostature, identiche alla sezione Tostatura CCP2.
 */
class OperatoriController extends Controller
{
    public function __construct(private readonly RegistroTostature $registro) {}

    /** Apertura del link della postazione. */
    public function entra(Request $request, string $codice)
    {
        // Chi è già collegato con il proprio account (es. Admin/SuperAdmin) resta com'è: il link è per il tablet
        if ($request->user() && ! $request->user()->ePostazione()) {
            return redirect()->route('tostatura.index')->with('ok', 'Sei collegato come '.$request->user()->name
                .': il link della postazione va aperto sul tablet degli operatori (per provarlo qui usa una finestra in incognito).');
        }
        $postazione = Postazione::daCodice($codice);
        if ($postazione === null) {
            LogAccessi::registra($request, 'postazione_negata', null, null);

            return response()->view('operatori.non_valido', [], 403);
        }
        RichiedePostazione::accedi($request, $postazione);

        return redirect()->route('operatori.index')
            ->withCookie(cookie(Postazione::COOKIE, $codice, 60 * 24 * 365, null, null, null, true, false, 'lax'));
    }

    /** Esce dalla postazione su questo dispositivo (per rientrare serve di nuovo il link). */
    public function esci(Request $request)
    {
        LogAccessi::registra($request, 'logout', $request->user()?->id, $request->user()?->name);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withoutCookie(Postazione::COOKIE);
    }

    /** "Chi sei?": l'operatore sceglie il proprio nome dall'elenco; resta valido su questo dispositivo fino a "Cambia". */
    public function chi(Request $request)
    {
        // Pagina riaperta dopo la chiusura (il browser non ricorda più l'operatore): si sceglie di nuovo
        if ($request->boolean('chiusa')) {
            $request->session()->forget(RichiedePostazione::OPERATORE);
        }

        return view('operatori.chi', [
            'operatori' => OperatoreForno::where('attivo', true)->orderBy('nome')->pluck('nome')->all(),
            'attuale' => $request->boolean('chiusa') ? null : $request->session()->get(RichiedePostazione::OPERATORE),
        ]);
    }

    public function salvaChi(Request $request, AggiornamentoFoglio $aggiornamento)
    {
        $nome = $request->validate(['operatore_nome' => ['required', 'string',
            Rule::exists('operatori_forno', 'nome')->where('attivo', true)]],
            ['operatore_nome.exists' => 'Scegli un nome dall\'elenco.'])['operatore_nome'];
        $request->session()->put(RichiedePostazione::OPERATORE, $nome);
        LogAccessi::registra($request, 'operatore_postazione', $request->user()->id, $request->user()->name.' · operatore: '.$nome);

        // All'ingresso dell'operatore si rileggono i piani dal Google Sheet
        $foglio = $aggiornamento->aggiorna();
        $redirect = redirect()->route('operatori.index')->with('ok', "Ciao {$nome}: le registrazioni saranno a tuo nome.");

        return $foglio['ok'] ? $redirect : $redirect->with('avviso', $foglio['messaggio']);
    }

    /** Pulsante Aggiorna in Nuova tostatura: rilegge subito il Google Sheet. */
    public function aggiornaPiani(AggiornamentoFoglio $aggiornamento)
    {
        $esito = $aggiornamento->aggiorna();

        return redirect()->route('operatori.nuova')->with($esito['ok'] ? 'ok' : 'avviso', $esito['messaggio']);
    }

    public function index()
    {
        $tostature = Tostatura::where('macchina', config('tostatura.macchina'))->where('stato', 'aperta')->orderByDesc('id')->get();

        return view('operatori.index', ['tostature' => $tostature]);
    }

    public function nuova(Request $request, ControlloFoglio $foglio)
    {
        $piani = $foglio->pianiRecenti();

        return view('operatori.nuova', [
            'piani' => $piani,
            'scelto' => $request->filled('piano') ? $piani->firstWhere('id', $request->query('piano')) : null,
            'ricette' => RicettaTostatura::where('attiva', true)->orderBy('codice')->get(),
            'macchinario' => AbbinamentoMacchinario::gsDi(),
            'aggiornatoIl' => AggiornamentoFoglio::ultimoAggiornamento(),
        ]);
    }

    /** Un solo pulsante: crea la registrazione e registra subito Inizio Riscaldamento. */
    public function crea(Request $request)
    {
        $dati = $request->validate([
            'gs_piano_id' => ['required', 'string', 'max:20'], 'lotto' => ['nullable', 'string', 'max:80'],
            'ricetta_id' => ['required', 'integer', Rule::exists('ricette_tostatura', 'id')->where('attiva', true)],
        ]);
        $t = DB::transaction(function () use ($dati, $request) {
            $t = $this->registro->crea($dati, $request->user());
            $this->registro->registraOra($t, 'riscaldamento_il', $request->user());

            return $t;
        });

        return redirect()->route('operatori.mostra', $t)->with('ok', 'Tostatura iniziata: Inizio Riscaldamento registrato.');
    }

    public function mostra(Tostatura $tostatura, ControlloFoglio $foglio)
    {
        if (! $tostatura->modificabile()) {
            return redirect()->route('operatori.index')->with('ok', "La tostatura n. {$tostatura->id} non è più in corso.");
        }

        return view('operatori.mostra', [
            't' => $tostatura, 'fasi' => RegistroTostature::FASI, 'campiOra' => RegistroTostature::CAMPI_ORA,
            'operatori' => OperatoreForno::where('attivo', true)->orderBy('nome')->pluck('nome')->all(),
            'operatoreAttuale' => session(RichiedePostazione::OPERATORE),
            'lottiPiano' => $tostatura->gs_piano_id ? $foglio->lottiDelPiano($tostatura->gs_piano_id) : [],
        ]);
    }

    public function ora(Request $request, Tostatura $tostatura)
    {
        $dati = $request->validate([
            'campo' => ['required', Rule::in(array_keys(RegistroTostature::CAMPI_ORA))],
            'ora' => ['nullable', 'date'], 'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        $manuale = ! empty($dati['ora'])
            ? new DateTimeImmutable($dati['ora'], new DateTimeZone(config('dashboard.timezone_locale', 'Europe/Rome'))) : null;
        $this->registro->registraOra($tostatura, $dati['campo'], $request->user(), $manuale, $dati['motivo'] ?? null);

        return back()->with('ok', RegistroTostature::FASI[$dati['campo']].': registrato.');
    }

    public function annullaFase(Request $request, Tostatura $tostatura)
    {
        $this->registro->annullaUltimaFase($tostatura, $request->user(), $request->validate(['motivo' => ['required', 'string', 'max:500']])['motivo']);

        return back()->with('ok', 'Ultima fase annullata: registrala di nuovo con il pulsante.');
    }

    /** Scelta del lotto tra quelli caricati nel piano (quando alla creazione non c'erano ancora carichi). */
    public function lotto(Request $request, Tostatura $tostatura)
    {
        $dati = $request->validate(['lotto' => ['required', 'string', 'max:80'], 'motivo' => ['nullable', 'string', 'max:500']]);
        $this->registro->modificaDati($tostatura, ['lotto' => $dati['lotto'], 'ricetta_id' => $tostatura->ricetta_id], $request->user(), $dati['motivo'] ?? null);

        return back()->with('ok', 'Lotto impostato.');
    }

    public function conferma(Request $request, Tostatura $tostatura)
    {
        $nome = $request->validate(['operatore_nome' => ['required', 'string', 'max:120']])['operatore_nome'];
        $this->registro->conferma($tostatura, $request->user(), $nome);

        return redirect()->route('operatori.index')->with('ok', "Tostatura n. {$tostatura->id} confermata da {$nome}: passa alla Qualità.");
    }
}
