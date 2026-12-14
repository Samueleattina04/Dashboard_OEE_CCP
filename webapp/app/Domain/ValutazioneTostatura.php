<?php

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Valutazione del CCP2 per una registrazione di tostatura (rif. IO-80).
 * Limite critico: T camera di tostatura >= limite per TUTTO l'intervallo X → Y, una lettura al minuto.
 * Riscaldamento (prima di X) e svuotamento (dopo Y) sono mostrati in grigio e non valutati.
 * Un minuto senza lettura valida tra X e Y non è conforme né non conforme: rende la registrazione "incompleta".
 * I valori sono confrontati come registrati (nessun arrotondamento); un valore pari al limite è conforme.
 */
final class ValutazioneTostatura
{
    public const CONFORME = 'conforme';

    public const NON_CONFORME = 'non_conforme';

    public const INCOMPLETA = 'incompleta';

    /**
     * @param  array<string, array{valore: ?float, valida: bool}>  $letture  chiave = minuto UTC "Y-m-d H:i"
     * @return array{righe: list<array>, riepilogo: array}
     */
    public static function calcola(array $letture, DateTimeImmutable $x, DateTimeImmutable $y, ?DateTimeImmutable $riscaldamento,
        float $limite, int $minutiPrima = 10, int $minutiDopo = 5): array
    {
        $utc = new DateTimeZone('UTC');
        $xm = self::minuto($x->setTimezone($utc));
        $ym = self::minuto($y->setTimezone($utc));
        $inizio = $xm->modify("-{$minutiPrima} minutes");
        if ($riscaldamento !== null) {
            $r = self::minuto($riscaldamento->setTimezone($utc));
            if ($r > $inizio && $r <= $xm) {
                $inizio = $r;
            }
        }
        $fine = $ym->modify("+{$minutiDopo} minutes");

        $righe = [];
        $valide = $mancanti = $sotto = 0;
        $tMin = $tMax = null;
        for ($m = $inizio; $m <= $fine; $m = $m->modify('+1 minute')) {
            $chiave = $m->format('Y-m-d H:i');
            $l = $letture[$chiave] ?? null;
            $valore = ($l && $l['valida'] && $l['valore'] !== null) ? (float) $l['valore'] : null;
            $dentro = $m >= $xm && $m <= $ym;
            $fase = match (true) {
                $m < $xm => 'Riscaldamento',
                $m == $xm => 'Tostatura – X',
                $m == $ym => 'Tostatura – Y',
                $m < $ym => 'Tostatura',
                default => 'Svuotamento',
            };
            $sottoLimite = $dentro && $valore !== null && $valore < $limite;
            if ($dentro) {
                if ($valore === null) {
                    $mancanti++;
                } else {
                    $valide++;
                    $tMin = $tMin === null ? $valore : min($tMin, $valore);
                    $tMax = $tMax === null ? $valore : max($tMax, $valore);
                }
                $sotto += $sottoLimite ? 1 : 0;
            }
            $righe[] = [
                'minuto' => $chiave,
                'fase' => $fase,
                'valore' => $valore,
                'fahrenheit' => $valore === null ? null : self::fahrenheit($valore),
                'nell_intervallo' => $dentro,
                'sotto_limite' => $sottoLimite,
                'mancante' => $valore === null,
                'segna' => in_array($fase, ['Tostatura – X', 'Tostatura – Y'], true),
            ];
        }

        $esito = match (true) {
            $sotto > 0 => self::NON_CONFORME,
            $mancanti > 0 || $valide === 0 => self::INCOMPLETA,
            default => self::CONFORME,
        };

        return [
            'righe' => $righe,
            'riepilogo' => [
                'durata_minuti' => (int) round(($y->getTimestamp() - $x->getTimestamp()) / 60),
                'letture_attese' => intdiv($ym->getTimestamp() - $xm->getTimestamp(), 60) + 1,
                'letture_valide' => $valide,
                'letture_mancanti' => $mancanti,
                'letture_sotto_limite' => $sotto,
                't_min' => $tMin,
                't_max' => $tMax,
                'limite' => $limite,
                'esito' => $esito,
            ],
        ];
    }

    public static function fahrenheit(float $c): float
    {
        return round($c * 9 / 5 + 32, 1);
    }

    /**
     * Valore da stampare con una cifra decimale; se un valore sotto il limite arrotondato sembrerebbe pari al limite
     * (es. 139,96 → "140,0") si stampano due decimali, per non mostrare come conforme un valore che non lo è.
     */
    public static function testo(?float $valore, float $limite, string $separatore = ','): string
    {
        if ($valore === null) {
            return '—';
        }
        $decimali = ($valore < $limite && round($valore, 1) >= $limite) ? 2 : 1;

        return number_format($valore, $decimali, $separatore, '');
    }

    private static function minuto(DateTimeImmutable $d): DateTimeImmutable
    {
        return $d->setTime((int) $d->format('H'), (int) $d->format('i'), 0);
    }
}
