<?php

namespace App\Console\Commands;

use App\Models\AbbinamentoMacchinario;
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

        $soglia = (float) $this->option('soglia');
        $righe = [];
        foreach (config('tostatura.gs_macchinari') as $gs) {
            $movimenti = DB::table('gs_movimenti')->where('macchinario', $gs)->where('avvenuto_il', '>=', $da)
                ->orderBy('avvenuto_il')->pluck('avvenuto_il')->map(fn ($q) => strtotime($q.' UTC'))->all();
            $tot = $acceso = $spento = $senza = 0;
            foreach ($movimenti as $t) {
                $i = $this->vicino($tempi, $t);
                if ($i === null || abs($tempi[$i] - $t) > 20 * 60) {
                    $senza++;

                    continue;
                }
                $tot++;
                $acceso += $valori[$i] >= $soglia ? 1 : 0;
                // Forno del MES spento per tutta l'ora prima e l'ora dopo il movimento (almeno 6 campioni)
                $j = $this->vicino($tempi, $t - 3600);
                $n = 0;
                $tuttiSpenti = true;
                for (; $j < count($tempi) && $tempi[$j] <= $t + 3600; $j++) {
                    if ($tempi[$j] < $t - 3600) {
                        continue;
                    }
                    $n++;
                    $tuttiSpenti = $tuttiSpenti && $valori[$j] < $soglia;
                }
                $spento += ($n >= 6 && $tuttiSpenti) ? 1 : 0;
            }
            // Campioni con il forno del MES acceso: quanti hanno un movimento di questo forno entro 90 minuti
            $accesi = $coperti = 0;
            foreach ($tempi as $k => $t) {
                if ($valori[$k] < $soglia) {
                    continue;
                }
                $accesi++;
                $m = $movimenti ? $this->vicino($movimenti, $t) : null;
                $coperti += ($m !== null && abs($movimenti[$m] - $t) <= 90 * 60) ? 1 : 0;
            }
            $pc = fn ($a, $b) => $b ? number_format($a / $b * 100, 1, ',', '').' %' : 'n.d.';
            $righe[] = [$gs, $tot + $senza, $pc($acceso, $tot), $pc($spento, $tot), $pc($coperti, $accesi)];
        }
        $this->table(['Forno nel Google Sheet', 'Movimenti', "Con {$codice} acceso (±20 min)",
            "Con {$codice} spento da 1 h prima a 1 h dopo", "Tempo {$codice} acceso con movimenti del forno (±90 min)"], $righe);
        $this->line('Il forno corrispondente ha la terza colonna vicina a 0 % e l\'ultima alta. Impostare l\'abbinamento in Configurazione → Macchinari MES e Google Sheet (attuale: '
            .AbbinamentoMacchinario::gsDi($codice).').');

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
