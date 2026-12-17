<?php

namespace App\Services\Tostatura;

use App\Models\AbbinamentoMacchinario;
use App\Models\Tostatura;
use App\Support\Formato;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Confronto con il Google Sheet: piani aperti del forno (per precompilare lotto e prodotto) e movimenti CARICO/SCARICO
 * attorno a una registrazione, con verifiche incrociate. Solo informazioni: la decisione resta alla Qualità.
 */
class ControlloFoglio
{
    /**
     * Piani recenti NON finiti del forno (macchinario abbinato al MES), con i lotti caricati:
     * sono l'unica fonte di lotto e prodotto per una nuova registrazione.
     */
    public function pianiRecenti(int $giorni = 4): Collection
    {
        $macchinario = AbbinamentoMacchinario::gsDi();
        $da = now()->utc()->subDays($giorni)->format('Y-m-d H:i:s');
        $piani = DB::table('gs_piani')->where('macchinario', $macchinario)->where('finito', false)->where('creato_il', '>=', $da)
            ->orderByDesc('creato_il')->limit(20)->get();
        $movimenti = DB::table('gs_movimenti')->whereIn('id_piano', $piani->pluck('id'))->orderBy('avvenuto_il')->get()->groupBy('id_piano');

        return $piani->map(function ($p) use ($movimenti) {
            $m = $movimenti[$p->id] ?? collect();
            $carichi = $m->where('operazione', 'CARICO');

            return (object) [
                'id' => $p->id, 'prodotto' => $p->prodotto, 'creato_il' => $p->creato_il, 'finito' => (bool) $p->finito,
                'lotti' => $carichi->pluck('lotto')->filter()->unique()->values()->all(),
                'primo_carico' => $carichi->first()->avvenuto_il ?? null,
                'kg_caricati' => $carichi->sum('kg'),
            ];
        });
    }

    /** @return list<string> lotti caricati nel piano (LOTTO_OMNI dei CARICO), nell'ordine di carico */
    public function lottiDelPiano(string $idPiano): array
    {
        return DB::table('gs_movimenti')->where('id_piano', $idPiano)->where('operazione', 'CARICO')->whereNotNull('lotto')
            ->where('lotto', '!=', '')->orderBy('avvenuto_il')->pluck('lotto')->unique()->values()->all();
    }

    /**
     * Il piano è chiuso se TUTTE le condizioni sono vere: Finito nel Google Sheet, ultimo movimento SCARICO,
     * saldo (kg CARICO - kg SCARICO) entro la tolleranza. Restituisce il motivo (testo) se chiuso, altrimenti null.
     */
    public function chiusuraPiano(string $idPiano): ?string
    {
        $piano = DB::table('gs_piani')->where('id', $idPiano)->first();
        if (! $piano || ! $piano->finito) {
            return null;
        }
        $ultimo = DB::table('gs_movimenti')->where('id_piano', $idPiano)->orderByDesc('avvenuto_il')->orderByDesc('riga')->first();
        if (! $ultimo || $ultimo->operazione !== 'SCARICO') {
            return null;
        }
        $kg = DB::table('gs_movimenti')->where('id_piano', $idPiano)
            ->selectRaw("SUM(CASE WHEN operazione = 'CARICO' THEN kg ELSE 0 END) AS caricati, SUM(CASE WHEN operazione = 'SCARICO' THEN kg ELSE 0 END) AS scaricati")
            ->first();
        $saldo = (float) $kg->caricati - (float) $kg->scaricati;
        $tolleranza = (float) config('tostatura.saldo_tolleranza_kg', 50);
        if (abs($saldo) > $tolleranza) {
            return null;
        }

        return "Piano {$idPiano} chiuso nel Google Sheet: Finito"
            .($piano->finito_il ? ' il '.Formato::oraLocale($piano->finito_il, 'd/m/Y H:i') : '')
            .', ultimo movimento SCARICO del '.Formato::oraLocale($ultimo->avvenuto_il, 'd/m/Y H:i')
            .', saldo '.number_format($saldo, 1, ',', '.').' kg (tolleranza ±'.number_format($tolleranza, 0, ',', '.').' kg).';
    }

    /** @return array{movimenti: Collection, verifiche: list<array{livello:string, testo:string}>} */
    public function controlla(Tostatura $t): array
    {
        $x = $t->istante('ora_x');
        $y = $t->istante('ora_y');
        $macchinario = AbbinamentoMacchinario::gsDi($t->macchina);
        $centro = $x ?? new DateTimeImmutable($t->getRawOriginal('created_at') ?: 'now', new DateTimeZone('UTC'));
        $da = $centro->modify('-6 hours');
        $a = ($y ?? $centro)->modify('+6 hours');

        $movimenti = DB::table('gs_movimenti')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('macchinario', $macchinario)
                ->whereBetween('avvenuto_il', [$da->format('Y-m-d H:i:s'), $a->format('Y-m-d H:i:s')]))
                ->orWhere(fn ($q) => $q->whereNotNull('id_piano')->where('id_piano', $t->gs_piano_id)))
            ->orderBy('avvenuto_il')->get();

        $verifiche = [];
        if ($movimenti->isEmpty()) {
            $verifiche[] = ['livello' => 'avviso', 'testo' => "Nessun movimento di \"{$macchinario}\" nel Google Sheet attorno a questa tostatura (importazione aggiornata?)."];

            return ['movimenti' => $movimenti, 'verifiche' => $verifiche];
        }
        $delLotto = $movimenti->filter(fn ($m) => $m->lotto !== null && strcasecmp(trim($m->lotto), trim($t->lotto)) === 0);
        if ($delLotto->isEmpty()) {
            $altri = $movimenti->pluck('lotto')->filter()->unique()->implode(', ');
            $verifiche[] = ['livello' => 'avviso', 'testo' => "Il lotto registrato ({$t->lotto}) non compare nei movimenti del forno nel Google Sheet. Lotti presenti: {$altri}."];
        } else {
            $carichi = $delLotto->where('operazione', 'CARICO');
            $scarichi = $delLotto->where('operazione', 'SCARICO');
            $verifiche[] = ['livello' => 'ok', 'testo' => sprintf('Lotto presente nel Google Sheet: %d carichi (%s kg) e %d scarichi (%s kg).',
                $carichi->count(), number_format($carichi->sum('kg'), 0, ',', '.'), $scarichi->count(), number_format($scarichi->sum('kg'), 0, ',', '.'))];
            if ($x && $carichi->isNotEmpty()) {
                $primo = new DateTimeImmutable($carichi->first()->avvenuto_il, new DateTimeZone('UTC'));
                $diff = (int) round(($x->getTimestamp() - $primo->getTimestamp()) / 60);
                $verifiche[] = ['livello' => $diff < -15 ? 'avviso' : 'info', 'testo' => $diff >= 0
                    ? "Primo carico del lotto {$diff} min prima dell'ora X."
                    : 'Primo carico del lotto '.abs($diff).' min DOPO l\'ora X: verificare l\'ora X.'];
            }
            if ($y && $scarichi->isNotEmpty()) {
                $ultimo = new DateTimeImmutable($scarichi->last()->avvenuto_il, new DateTimeZone('UTC'));
                $diff = (int) round(($ultimo->getTimestamp() - $y->getTimestamp()) / 60);
                $verifiche[] = ['livello' => $diff < -15 ? 'avviso' : 'info', 'testo' => $diff >= 0
                    ? "Ultimo scarico del lotto {$diff} min dopo l'ora Y."
                    : 'Ultimo scarico del lotto '.abs($diff).' min PRIMA dell\'ora Y: verificare l\'ora Y.'];
            }
        }
        if ($t->gs_piano_id && ($p = DB::table('gs_piani')->find($t->gs_piano_id)) && $p->prodotto
            && mb_strtolower(trim($p->prodotto)) !== mb_strtolower(trim($t->prodotto))) {
            $verifiche[] = ['livello' => 'info', 'testo' => "Prodotto nel piano del Google Sheet: \"{$p->prodotto}\"."];
        }

        return ['movimenti' => $movimenti, 'verifiche' => $verifiche];
    }
}
