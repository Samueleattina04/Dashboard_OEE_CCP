<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Quale "Macchinario" del Google Sheet è il forno del MES? Per ogni forno del foglio conta quanti CARICO/SCARICO
 * avvengono mentre FORNOKING500 risulta acceso (temperatura di tostatura dal MES, campioni ogni 15 minuti).
 * Il forno giusto ha quasi tutti i movimenti a forno acceso; gli altri no.
 */
class VerificaAbbinamentoForno extends Command
{
    protected $signature = 'tostatura:verifica-forno {--giorni=180} {--soglia=100 : °C oltre cui il forno è considerato acceso}';

    protected $description = 'Verifica sui dati quale forno del Google Sheet corrisponde al forno collegato al MES';

    public function handle(): int
    {
        $codice = config('tostatura.macchina');
        $macchina = DB::table('macchine')->where('codice', $codice)->first();
        if (! $macchina) {
            $this->error("Macchina {$codice} non configurata nella dashboard.");

            return self::FAILURE;
        }
        $colonna = 'FVALUE02';   // TTOST nel canale HIST di FORNOKING500 (docs/01 §4)
        $da = now()->utc()->subDays((int) $this->option('giorni'))->format('Y-m-d H:i:s');
        $tempi = $valori = [];
        DB::table('campioni_mes')->where('macchina_id', $macchina->id)->where('ts_utc', '>=', $da)->orderBy('ts_utc')
            ->select(['ts_utc', 'valori'])->lazy(5000)->each(function ($c) use (&$tempi, &$valori, $colonna) {
                $v = json_decode($c->valori, true)[$colonna] ?? null;
                if ($v !== null && is_numeric(str_replace(',', '.', $v))) {
                    $tempi[] = strtotime($c->ts_utc.' UTC');
                    $valori[] = (float) str_replace(',', '.', $v);
                }
            });
        if (! $tempi) {
            $this->error("Nessun campione MES di {$codice} negli ultimi {$this->option('giorni')} giorni.");

            return self::FAILURE;
        }

        $righe = [];
        foreach (config('tostatura.gs_macchinari') as $gs) {
            $tot = $acceso = $senza = 0;
            DB::table('gs_movimenti')->where('macchinario', $gs)->where('avvenuto_il', '>=', $da)->orderBy('avvenuto_il')
                ->pluck('avvenuto_il')->each(function ($quando) use (&$tot, &$acceso, &$senza, $tempi, $valori) {
                    $t = strtotime($quando.' UTC');
                    $i = $this->vicino($tempi, $t);
                    if ($i === null || abs($tempi[$i] - $t) > 20 * 60) {
                        $senza++;

                        return;
                    }
                    $tot++;
                    $acceso += $valori[$i] >= (float) $this->option('soglia') ? 1 : 0;
                });
            $righe[] = [$gs, $tot + $senza, $senza, $tot, $tot ? number_format($acceso / $tot * 100, 1, ',', '').' %' : 'n.d.'];
        }
        $this->table(['Forno nel Google Sheet', 'Movimenti', 'Senza dato MES vicino', 'Confrontati', "Con {$codice} acceso"], $righe);
        $this->line('Il forno corrispondente ha quasi tutti i movimenti a forno acceso. Impostare TOSTATURA_GS_MACCHINARIO nel .env (attuale: '
            .config('tostatura.gs_macchinario_forno').').');

        return self::SUCCESS;
    }

    private function vicino(array $tempi, int $t): ?int
    {
        $lo = 0;
        $hi = count($tempi) - 1;
        while ($lo < $hi) {
            $m = intdiv($lo + $hi, 2);
            $tempi[$m] < $t ? $lo = $m + 1 : $hi = $m;
        }
        if ($lo > 0 && abs($tempi[$lo - 1] - $t) < abs($tempi[$lo] - $t)) {
            $lo--;
        }

        return $tempi === [] ? null : $lo;
    }
}
