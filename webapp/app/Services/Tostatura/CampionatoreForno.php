<?php

namespace App\Services\Tostatura;

use App\Domain\ValoreMes;
use App\Mes\SorgenteNetProLive;
use App\Models\Tostatura;
use App\Support\Formato;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lettura al minuto delle temperature del forno (CCP2) da FIOLINES, in sola lettura.
 * NetPro conserva solo l'ultimo valore di ogni segnale: questa tabella è l'unico storico al minuto.
 * Una lettura è "valida" solo se il PLC l'ha aggiornata di recente (FREADDATE): un valore fermo non vale come misura.
 */
class CampionatoreForno
{
    public function __construct(
        private readonly SorgenteNetProLive $sorgente,
        private readonly ControlloFoglio $foglio,
        private readonly RegistroTostature $registro,
    ) {}

    /** @return array{salvate:int, valide:int, gia_presenti:int, ferma:?string} */
    public function campiona(?DateTimeImmutable $adesso = null): array
    {
        $adesso ??= now()->utc()->toDateTimeImmutable();
        $adesso = $adesso->setTimezone(new DateTimeZone('UTC'));
        $minuto = $adesso->setTime((int) $adesso->format('H'), (int) $adesso->format('i'), 0);
        $macchina = (string) config('tostatura.macchina');

        // Prima di registrare: se il piano dell'ultima registrazione è chiuso nel Google Sheet, la lettura si ferma
        $ferma = $this->registrazioneFerma($macchina, $minuto);
        if ($ferma !== null) {
            Log::channel('forno')->info("{$macchina} minuto {$minuto->format('Y-m-d H:i')} UTC non registrato: {$ferma}");

            return ['salvate' => 0, 'valide' => 0, 'gia_presenti' => 0, 'ferma' => $ferma];
        }
        $segnali = config('tostatura.segnali_minuto', []);
        $soglia = (int) config('tostatura.lettura_valida_secondi', 120);

        $salvate = $valide = $presenti = 0;
        foreach ($this->sorgente->segnaliCorrenti() as $s) {
            if ((string) ($s['FOBJECT'] ?? '') !== $macchina) {
                continue;
            }
            $fioline = (string) $s['FIOLINE'];
            $segnale = str_contains($fioline, '.') ? substr($fioline, strpos($fioline, '.') + 1) : $fioline;
            if (! in_array($segnale, $segnali, true)) {
                continue;
            }
            $registrato = isset($s['FVALUE']) ? trim((string) $s['FVALUE']) : null;
            $letto = isset($s['FREADDATE']) ? self::lettoPlcUtc((string) $s['FREADDATE'], $adesso) : null;
            $valida = $letto !== null && ValoreMes::decimale($registrato) !== null
                && abs($adesso->getTimestamp() - $letto->getTimestamp()) <= $soglia;

            $n = DB::table('forno_letture')->insertOrIgnore([
                'macchina' => $macchina,
                'segnale' => $segnale,
                'minuto' => $minuto->format('Y-m-d H:i:s'),
                'campionato_il' => $adesso->format('Y-m-d H:i:s.v'),
                'valore_registrato' => $registrato,
                'valore' => ValoreMes::decimale($registrato),
                'letto_plc_il' => $s['FREADDATE'] ?? null,
                'valida' => $valida,
            ]);
            $n ? $salvate++ : $presenti++;
            $valide += ($n && $valida) ? 1 : 0;
        }

        return ['salvate' => $salvate, 'valide' => $valide, 'gia_presenti' => $presenti, 'ferma' => null];
    }

    /**
     * Motivo per cui la lettura è ferma, o null se si registra. Conta l'ultima registrazione del forno:
     * senza piano collegato (registrazioni precedenti) si registra come prima; una volta fermata resta ferma
     * finché non si crea una nuova registrazione con un piano aperto.
     */
    private function registrazioneFerma(string $macchina, DateTimeImmutable $minuto): ?string
    {
        $t = Tostatura::where('macchina', $macchina)->orderByDesc('id')->first();
        if ($t === null || ! $t->gs_piano_id) {
            return null;
        }
        if ($t->registrazione_interrotta_il) {
            return "registrazione n. {$t->id} ferma dal ".Formato::oraLocale($t->getRawOriginal('registrazione_interrotta_il'), 'd/m/Y H:i')
                ." - {$t->registrazione_motivo}";
        }
        $motivo = $this->foglio->chiusuraPiano($t->gs_piano_id);
        if ($motivo === null) {
            return null;
        }
        $this->registro->interrompiRegistrazione($t, $minuto, $motivo);
        Log::channel('forno')->warning("{$macchina}: lettura al minuto interrotta per la registrazione n. {$t->id}. {$motivo}");

        return "registrazione n. {$t->id} interrotta ora - {$motivo}";
    }

    /** FREADDATE è ora locale senza offset: nell'ora ripetuta di ottobre si sceglie l'occorrenza più vicina ad adesso. */
    public static function lettoPlcUtc(string $locale, DateTimeImmutable $adesso): ?DateTimeImmutable
    {
        $tz = new DateTimeZone(config('dashboard.timezone_locale', 'Europe/Rome'));
        $formato = str_contains($locale, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
        $dt = DateTimeImmutable::createFromFormat($formato, $locale, $tz);
        if ($dt === false) {
            return null;
        }
        $migliore = null;
        foreach ([0, -3600, 3600] as $spostamento) {
            $c = $dt->modify("{$spostamento} seconds");
            if ($c->setTimezone($tz)->format('Y-m-d H:i:s') !== $dt->format('Y-m-d H:i:s')) {
                continue;
            }
            if ($migliore === null || abs($c->getTimestamp() - $adesso->getTimestamp()) < abs($migliore->getTimestamp() - $adesso->getTimestamp())) {
                $migliore = $c;
            }
        }

        return $migliore?->setTimezone(new DateTimeZone('UTC'));
    }
}
