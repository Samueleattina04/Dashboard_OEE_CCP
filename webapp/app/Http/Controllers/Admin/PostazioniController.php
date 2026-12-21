<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\OperatoreForno;
use App\Models\Postazione;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Admin e SuperAdmin: link delle postazioni operatori ed elenco dei nomi degli operatori del forno. */
class PostazioniController extends Controller
{
    public function index()
    {
        return view('admin.postazioni', [
            'postazioni' => Postazione::orderBy('nome')->get(),
            'operatori' => OperatoreForno::orderBy('nome')->get(),
        ]);
    }

    public function crea(Request $request)
    {
        $nome = trim($request->validate(['nome' => ['required', 'string', 'max:80']])['nome']);
        [$p, $codice] = Postazione::crea($nome, Auth::id());
        Audit::registra('creazione', $p);

        return back()->with('ok', "Postazione \"{$p->nome}\" creata.")->with('link_postazione', route('postazione.entra', $codice));
    }

    public function rigenera(Postazione $postazione)
    {
        $codice = $postazione->rigenera();
        Audit::registra('modifica', $postazione, ['link' => 'precedente']);

        return back()->with('ok', "Nuovo link per \"{$postazione->nome}\": il link precedente non funziona più.")
            ->with('link_postazione', route('postazione.entra', $codice));
    }

    public function attiva(Request $request, Postazione $postazione)
    {
        $attiva = (bool) $request->validate(['attiva' => ['required', 'boolean']])['attiva'];
        $prima = $postazione->only(['attiva']);
        $postazione->update(['attiva' => $attiva]);
        Audit::registra('modifica', $postazione, $prima);

        return back()->with('ok', "Postazione \"{$postazione->nome}\" ".($attiva ? 'riattivata.' : 'disattivata: il link non funziona più.'));
    }

    public function aggiungiOperatore(Request $request)
    {
        $dati = $request->validate(['nome' => ['required', 'string', 'max:120', Rule::unique('operatori_forno', 'nome')]]);
        $o = OperatoreForno::create(['nome' => trim($dati['nome']), 'attivo' => true]);
        Audit::registra('creazione', $o);

        return back()->with('ok', "{$o->nome} aggiunto all'elenco degli operatori.");
    }

    public function attivoOperatore(Request $request, OperatoreForno $operatore)
    {
        $attivo = (bool) $request->validate(['attivo' => ['required', 'boolean']])['attivo'];
        $prima = $operatore->only(['attivo']);
        $operatore->update(['attivo' => $attivo]);
        Audit::registra('modifica', $operatore, $prima);

        return back()->with('ok', "{$operatore->nome} ".($attivo ? 'riattivato.' : 'tolto dall\'elenco (le registrazioni passate restano).'));
    }
}
