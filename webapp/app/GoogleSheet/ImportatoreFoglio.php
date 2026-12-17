<?php

namespace App\GoogleSheet;

use App\Models\AbbinamentoMacchinario;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use RuntimeException;
use Throwable;

/**
 * Importa dal Google Sheet "Madero Tracking Omni" (sola lettura) i piani e i movimenti dei FORNI.
 * Le colonne sono cercate per nome nell'intestazione (riga 1). Le ultime righe già importate vengono rilette
 * a ogni giro, perché gli operatori possono correggerle.
 */
class ImportatoreFoglio
{
    private DateTimeZone $locale;

    public function __construct(private readonly SorgenteFoglio $sorgente)
    {
        $this->locale = new DateTimeZone(config('dashboard.timezone_locale', 'Europe/Rome'));
    }

    /** @return array<string, array{lette:int, importate:int, ultima_riga:int}> */
    public function importa(bool $daCapo = false): array
    {
        $g = config('tostatura.google');
        // Forni elencati in config più i macchinari abbinati al MES in Configurazione
        $forni = array_values(array_unique(array_merge(config('tostatura.gs_macchinari', []),
            AbbinamentoMacchinario::pluck('gs_macchinario')->all())));

        return [
            'piani' => $this->scheda($g['scheda_piani'], ['IDPianificazione', 'Macchinario'], 'gs_piani', $daCapo,
                function (array $r) use ($forni) {
                    if (! in_array($r['Macchinario'], $forni, true) || $r['IDPianificazione'] === '') {
                        return null;
                    }

                    return [
                        'id' => $r['IDPianificazione'],
                        'macchinario' => $r['Macchinario'],
                        'prodotto' => self::taglia($r['ProdottoOmogeneoInSelezione'] ?? null, 200),
                        'creato_il' => $this->utc($this->istante($r['LogTime'] ?? null)),
                        'finito' => self::booleano($r['Finito'] ?? null),
                        'finito_il' => $this->utc($this->istante($r['LogFine'] ?? null)),
                        'note' => self::taglia($r['Note'] ?? null, 500),
                    ];
                }),
            'movimenti' => $this->scheda($g['scheda_movimenti'], ['IDSelezione', 'Macchinario', 'OPERAZIONE'], 'gs_movimenti', $daCapo,
                function (array $r, int $riga) use ($forni) {
                    if (! in_array($r['Macchinario'], $forni, true) || $r['IDSelezione'] === '') {
                        return null;
                    }
                    $quando = $this->istante($r['Data'] ?? null, $r['Ora'] ?? null) ?? $this->istante($r['LogTime'] ?? null);

                    return [
                        'id' => $r['IDSelezione'],
                        'id_piano' => self::taglia($r['IDPiano'] ?? null, 20),
                        'macchinario' => $r['Macchinario'],
                        'tipologia' => self::taglia($r['TipologiaSelezione'] ?? null, 60),
                        'operazione' => strtoupper((string) self::taglia($r['OPERAZIONE'] ?? null, 20)),
                        'lotto' => self::taglia($r['LOTTO_OMNI'] ?? null, 80),
                        'lotto_fornitore' => self::taglia($r['LOTTO_FORNITORE'] ?? null, 120),
                        'avvenuto_il' => $this->utc($quando),
                        'kg' => is_numeric($r['KG_OPERAZIONE'] ?? null) ? (float) $r['KG_OPERAZIONE'] : null,
                        'operatore' => self::taglia($r['Operatore'] ?? null, 80),
                        'note' => self::taglia($r['Note'] ?? null, 500),
                        'riga' => $riga,
                    ];
                }),
        ];
    }

    /** @return array{lette:int, importate:int, ultima_riga:int} */
    private function scheda(string $scheda, array $obbligatorie, string $tabella, bool $daCapo, callable $mappa): array
    {
        $adesso = now()->utc()->format('Y-m-d H:i:s');
        DB::table('gs_sync')->updateOrInsert(['scheda' => $scheda], ['ultimo_tentativo' => $adesso]);
        try {
            $intestazione = array_map(fn ($c) => trim((string) $c), $this->sorgente->righe($scheda, 1, 1, 'ZZ')[0] ?? []);
            $indici = [];
            foreach ($intestazione as $i => $nome) {
                if ($nome !== '' && ! isset($indici[$nome])) {
                    $indici[$nome] = $i;
                }
            }
            foreach ($obbligatorie as $c) {
                if (! isset($indici[$c])) {
                    throw new RuntimeException("Scheda \"{$scheda}\": colonna \"{$c}\" non trovata nell'intestazione.");
                }
            }
            $ultimaColonna = Coordinate::stringFromColumnIndex(max($indici) + 1);

            $stato = DB::table('gs_sync')->where('scheda', $scheda)->first();
            $blocco = (int) config('tostatura.google.righe_per_blocco', 10000);
            $da = $daCapo ? 2 : max(2, (int) ($stato->ultima_riga ?? 0) - (int) config('tostatura.google.righe_rilette', 3000));
            $lette = $importate = 0;
            $ultima = $da - 1;

            while (true) {
                $a = $da + $blocco - 1;
                $righe = $this->sorgente->righe($scheda, $da, $a, $ultimaColonna);
                $record = [];
                foreach ($righe as $k => $valori) {
                    $numero = $da + $k;
                    if (! array_filter($valori, fn ($v) => $v !== null && $v !== '')) {
                        continue;
                    }
                    $ultima = $numero;
                    $lette++;
                    $r = [];
                    foreach ($indici as $nome => $i) {
                        $v = $valori[$i] ?? null;
                        $r[$nome] = is_string($v) ? trim($v) : $v;
                    }
                    foreach ($obbligatorie as $c) {
                        $r[$c] = trim((string) ($r[$c] ?? ''));
                    }
                    if ($x = $mappa($r, $numero)) {
                        $record[$x['id']] = $x + ['importato_il' => $adesso];
                    }
                }
                foreach (array_chunk(array_values($record), 500) as $parte) {
                    DB::table($tabella)->upsert($parte, ['id']);
                    $importate += count($parte);
                }
                if (count($righe) < $blocco) {
                    break;
                }
                $da = $a + 1;
            }

            DB::table('gs_sync')->where('scheda', $scheda)->update([
                'ultima_riga' => max($ultima, $daCapo ? 0 : (int) ($stato->ultima_riga ?? 0)),
                'ultimo_successo' => $adesso, 'errore' => null,
            ]);

            return ['lette' => $lette, 'importate' => $importate, 'ultima_riga' => $ultima];
        } catch (Throwable $e) {
            DB::table('gs_sync')->where('scheda', $scheda)->update(['errore' => substr($e->getMessage(), 0, 1000)]);
            throw $e;
        }
    }

    /** Data (seriale o testo gg/mm/aaaa [hh:mm[:ss]] o DateTime) più ora facoltativa, in ora locale. */
    public function istante(mixed $data, mixed $ora = null): ?DateTimeImmutable
    {
        $giorno = $this->valoreTempo($data);
        if ($giorno === null) {
            return null;
        }
        if ($ora !== null && $ora !== '') {
            $o = $this->valoreTempo($ora, true);
            if ($o !== null) {
                $giorno = $giorno->setTime((int) $o->format('H'), (int) $o->format('i'), (int) $o->format('s'));
            }
        }

        return $giorno;
    }

    private function valoreTempo(mixed $v, bool $soloOra = false): ?DateTimeImmutable
    {
        if ($v instanceof \DateTimeInterface) {
            return new DateTimeImmutable($v->format('Y-m-d H:i:s'), $this->locale);
        }
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) {
            // Numero seriale (giorni dal 30/12/1899, frazione = ora del giorno)
            $secondi = (int) round(((float) $v - ($soloOra ? floor((float) $v) : 0)) * 86400);
            $base = $soloOra ? new DateTimeImmutable('1970-01-01 00:00:00', $this->locale) : new DateTimeImmutable('1899-12-30 00:00:00', $this->locale);

            return $soloOra ? $base->setTime(intdiv($secondi, 3600) % 24, intdiv($secondi, 60) % 60, $secondi % 60)
                : $base->modify('+'.intdiv($secondi, 86400).' days')->setTime(intdiv($secondi % 86400, 3600), intdiv($secondi % 3600, 60), $secondi % 60);
        }
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        $v = trim($v);
        if ($soloOra && preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $v, $m)) {
            return (new DateTimeImmutable('1970-01-01', $this->locale))->setTime((int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
        }
        foreach (['d/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y', 'Y-m-d H:i:s', 'Y-m-d'] as $f) {
            $d = DateTimeImmutable::createFromFormat('!'.$f, $v, $this->locale);
            if ($d !== false) {
                return $d;
            }
        }

        return null;
    }

    private function utc(?DateTimeImmutable $d): ?string
    {
        return $d?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function booleano(mixed $v): bool
    {
        return $v === true || in_array(strtoupper(trim((string) $v)), ['TRUE', 'VERO', 'Y', 'SI', 'SÌ', '1'], true);
    }

    private static function taglia(mixed $v, int $max): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}
