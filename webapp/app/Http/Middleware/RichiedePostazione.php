<?php

namespace App\Http\Middleware;

use App\Models\OperatoreForno;
use App\Models\Postazione;
use App\Services\Tostatura\RegistroTostature;
use App\Support\LogAccessi;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sezione operatori: solo per le postazioni aperte con il link. Se la sessione è scaduta, il cookie della postazione
 * (cifrato) la riapre; se il link è stato rigenerato o la postazione disattivata, l'accesso termina.
 */
class RichiedePostazione
{
    /** Chiave di sessione con il nome dell'operatore scelto sul dispositivo. */
    public const OPERATORE = 'postazione_operatore';

    public function handle(Request $request, Closure $next): Response
    {
        $utente = $request->user();
        if ($utente && ! $utente->ePostazione()) {
            return redirect()->route('tostatura.index');
        }
        if ($utente && Postazione::where('user_id', $utente->id)->where('attiva', true)
            ->where('token_hash', (string) $request->session()->get('postazione_hash'))->exists()) {
            return $this->conOperatore($request, $next);
        }
        if ($utente) {
            Auth::logout();
            $request->session()->invalidate();
        }
        $postazione = Postazione::daCodice($request->cookie(Postazione::COOKIE));
        if ($postazione === null) {
            return response()->view('operatori.non_valido', [], 403);
        }
        self::accedi($request, $postazione);

        return $this->conOperatore($request, $next);
    }

    /** Ogni azione è attribuita all'operatore scelto dall'elenco: senza scelta (o se è stato disattivato) si torna a "Chi sei?". */
    private function conOperatore(Request $request, Closure $next): Response
    {
        if ($request->routeIs('operatori.chi', 'operatori.chi.salva', 'operatori.esci')) {
            return $next($request);
        }
        $nome = (string) $request->session()->get(self::OPERATORE);
        if ($nome === '' || ! OperatoreForno::where('nome', $nome)->where('attivo', true)->exists()) {
            $request->session()->forget(self::OPERATORE);

            return redirect()->route('operatori.chi');
        }
        app(RegistroTostature::class)->perOperatore($nome);

        return $next($request);
    }

    public static function accedi(Request $request, Postazione $postazione): void
    {
        Auth::login($postazione->utente);
        $request->session()->regenerate();
        $request->session()->put('postazione_hash', $postazione->token_hash);
        $postazione->forceFill(['ultimo_accesso_il' => now()])->save();
        LogAccessi::registra($request, 'login_postazione', $postazione->user_id, 'postazione: '.$postazione->nome);
    }
}
