@php
    $F = \App\Support\Formato::class;
    $V = \App\Domain\ValutazioneTostatura::class;
    $r = $v['riepilogo'] ?? null;
    $lim = $t->limite();
    $fLim = number_format($V::fahrenheit($lim), 1, '.', '');
    $cLim = rtrim(rtrim(number_format($lim, 1, '.', ''), '0'), '.');
    $ora = fn ($campo) => $t->getRawOriginal($campo) ? $F::oraLocale($t->getRawOriginal($campo), 'd/m/Y H:i') : '';
    $gradi = fn (?float $c) => $c === null ? '—' : $V::testo($c, $lim, '.').' ('.number_format($V::fahrenheit($c), 1, '.', '').')';
    // Tabella su due colonne come il fac-simile: 31 righe per colonna nella prima pagina, 62 nelle successive
    $righe = $v['righe'] ?? [];
    $blocchi = [];
    $per = 31;
    while ($righe) {
        $parte = array_splice($righe, 0, $per * 2);
        $meta = (int) ceil(count($parte) / 2);
        $blocchi[] = [array_slice($parte, 0, $meta), array_slice($parte, $meta)];
        $per = 62;
    }
    $firma = fn ($utente, $quando) => $utente ? [$utente->name, 'elettronica (accesso personale)', $F::oraLocale($quando, 'd/m/Y H:i')] : ['', '', ''];
    [$opNome, $opFirma, $opData] = $firma($t->stato !== 'aperta' ? $t->operatore : null, $t->getRawOriginal('confermata_il'));
    if ($t->stato !== 'aperta' && $t->operatore_nome) {
        [$opNome, $opFirma] = [$t->operatore_nome, 'nome scelto dall\'elenco su postazione operatori'];
    }
    [$apNome, $apFirma, $apData] = $firma($t->stato === 'approvata' ? $t->approvatore : null, $t->getRawOriginal('approvata_il'));
@endphp
<!doctype html>
<html lang="it"><head><meta charset="utf-8"><title>Report di tostatura per lotto – {{ $t->lotto }}</title>
<style>
    @page { margin: 11mm 13mm 14mm 13mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 8.2pt; color: #000; }
    .azienda { font-size: 9.5pt; margin: 0; }
    h1 { font-size: 13pt; margin: 1px 0 2px; }
    .rosso { color: #c00000; font-size: 8.6pt; margin: 0 0 6px; }
    table { border-collapse: collapse; width: 100%; }
    .dati td { border: 1px solid #8c8c8c; padding: 2px 5px; vertical-align: middle; }
    .dati td.e { background: #e7e6e6; font-weight: bold; width: 42%; }
    h2 { font-size: 8.6pt; margin: 7px 0 3px; }
    .reg { table-layout: fixed; font-size: 7.2pt; }
    .reg th { background: #d9d9d9; border: 1px solid #8c8c8c; padding: 1px 2px; text-align: center; }
    .reg td { border: 1px solid #8c8c8c; padding: 0 2px; line-height: 1.08; text-align: center; }
    .reg td.g { background: #e7e6e6; }
    .reg td.b { font-weight: bold; }
    .reg td.s { background: #f4c7c3; font-weight: bold; }
    .reg td.m { background: #fff2cc; }
    .reg .sep { border-left: 2px solid #000; }
    .firme { margin-top: 7px; page-break-inside: avoid; }
    .firme td { border: 1px solid #8c8c8c; padding: 5px 6px; vertical-align: middle; }
    .firme td.e { background: #e7e6e6; font-weight: bold; width: 24%; }
    .piccolo { font-size: 7pt; color: #333; }
    .bozza { position: fixed; top: 38%; left: 4%; font-size: 64pt; color: rgba(200,0,0,.13); transform: rotate(-30deg); font-weight: bold; }
    .pie { position: fixed; bottom: -9mm; left: 0; right: 0; font-size: 6.8pt; color: #555; }
    .nuova-pagina { page-break-before: always; }
</style></head>
<body>
@if ($bozza)<div class="bozza">BOZZA – NON APPROVATO</div>@endif
<div class="pie">Registrazione n. {{ $t->id }} · {{ $t->macchina }} · letture al minuto da NetPro (FIOLINES, segnale {{ config('tostatura.segnale_ccp') }}) registrate dalla Dashboard OEE e CCP ·
    stampato il {{ $F::oraLocale(now()->utc(), 'd/m/Y H:i') }}@unless ($bozza) · documento approvato e archiviato @endunless</div>

<p class="azienda">Antichi Sapori dell'Etna S.r.l. – V.le J. Kennedy lotto 12/13 – 95034 Bronte (CT)</p>
<h1>REPORT DI TOSTATURA PER LOTTO – CCP2 (rif. IO-80)</h1>
@if ($bozza)<p class="rosso">BOZZA – registrazione non ancora approvata dalla Qualità. Generato dalla Dashboard OEE e CCP.</p>@else<p class="rosso" style="color:#000">Generato dalla Dashboard OEE e CCP con le letture al minuto del sistema di controllo del forno.</p>@endif

<table class="dati">
    <tr><td class="e">Forno (ID / matricola)</td><td>{{ $t->macchina }} – {{ config('tostatura.forno_descrizione') }} – matr. {{ config('tostatura.forno_matricola') ?: '________' }}</td></tr>
    <tr><td class="e">Lotto</td><td>{{ $t->lotto }}</td></tr>
    <tr><td class="e">Prodotto</td><td>{{ $t->prodotto }}</td></tr>
    <tr><td class="e">Ricetta impostata</td><td>{{ str_replace(',', '.', \App\Models\RicettaTostatura::etichettaDa($t->ricetta)) }}</td></tr>
    <tr><td class="e">Inizio riscaldamento</td><td>{{ $ora('riscaldamento_il') ?: 'non registrato' }}</td></tr>
    <tr><td class="e">Ora X – inizio tostatura (ingresso primo prodotto)</td><td>{{ $ora('ora_x') }}</td></tr>
    <tr><td class="e">Ora Y – fine tostatura (uscita ultimo prodotto)</td><td>{{ $ora('ora_y') ?: 'in corso' }}</td></tr>
    <tr><td class="e">Durata X → Y</td><td>{{ $r ? $r['durata_minuti'].' min' : '' }}</td></tr>
    <tr><td class="e">Sonda registrata</td><td>Sonda camera di tostatura (T° toasting) – 1 lettura/minuto</td></tr>
    <tr><td class="e">Limite critico</td><td>≥{{ $cLim }} °C ({{ rtrim(rtrim($fLim, '0'), '.') }} °F) per tutto l'intervallo X → Y (riscaldamento e svuotamento esclusi dalla valutazione)</td></tr>
    <tr><td class="e">T° minima registrata tra X e Y</td><td>{{ $r && $r['t_min'] !== null ? $V::testo($r['t_min'], $lim, '.').' °C ('.number_format($V::fahrenheit($r['t_min']), 1, '.', '').' °F)' : '—' }}</td></tr>
    <tr><td class="e">N. letture &lt; {{ $cLim }} °C ({{ rtrim(rtrim($fLim, '0'), '.') }} °F) tra X e Y</td><td>{{ $r['letture_sotto_limite'] ?? '' }}</td></tr>
    @if ($r && $r['letture_mancanti'] > 0)
    <tr><td class="e">Minuti senza lettura valida tra X e Y</td><td><strong>{{ $r['letture_mancanti'] }}</strong> su {{ $r['letture_attese'] }}</td></tr>
    @endif
</table>

@foreach ($blocchi as $i => [$sx, $dx])
    @if ($i > 0)<div class="nuova-pagina"></div>@endif
    <h2>Registrazioni – temperatura camera di tostatura (in grigio: riscaldamento e svuotamento, fuori dall'intervallo X → Y)@if ($i > 0) – segue @endif</h2>
    <table class="reg">
        <thead><tr><th style="width:17%">Data e ora</th><th style="width:15%">Fase</th><th style="width:18%">T° toasting °C (°F)</th>
            <th class="sep" style="width:17%">Data e ora</th><th style="width:15%">Fase</th><th style="width:18%">T° toasting °C (°F)</th></tr></thead>
        <tbody>
        @for ($k = 0; $k < count($sx); $k++)
            <tr>
            @foreach ([$sx[$k] ?? null, $dx[$k] ?? null] as $c => $x)
                @if ($x)
                    @php
                        $cls = trim((! $x['nell_intervallo'] ? 'g ' : '').($x['segna'] ? 'b ' : ''));
                        $clsT = $x['sotto_limite'] ? 's' : (($x['nell_intervallo'] && $x['mancante']) ? 'm' : $cls);
                    @endphp
                    <td class="{{ $cls }} {{ $c ? 'sep' : '' }}">{{ $F::oraLocale($x['minuto'].':00', 'd/m/Y H:i') }}</td>
                    <td class="{{ $cls }}">{{ $x['fase'] }}</td>
                    <td class="{{ $clsT }} {{ $x['segna'] ? 'b' : '' }}">{{ $x['valore'] === null ? ($x['nell_intervallo'] ? 'lettura mancante' : '—') : $gradi($x['valore']) }}</td>
                @else
                    <td class="{{ $c ? 'sep' : '' }}"></td><td></td><td></td>
                @endif
            @endforeach
            </tr>
        @endfor
        </tbody>
    </table>
@endforeach

<table class="firme">
    <tr><td class="e">Operatore tostatura</td><td>Nome {{ $opNome ?: '____________________' }}</td><td>Firma {{ $opFirma ?: '____________________' }}</td><td style="width:18%">Data {{ $opData ?: '___/___/______' }}</td></tr>
    <tr><td class="e">Approvazione Responsabile (CQ-FG)</td><td>Nome {{ $apNome ?: '____________________' }}</td><td>Firma {{ $apFirma ?: '____________________' }}</td><td>Data {{ $apData ?: '___/___/______' }}</td></tr>
    <tr><td class="e">Decisione</td><td colspan="3">
        {{ $t->decisione === 'rilasciato' ? '☒' : '☐' }} Lotto RILASCIATO &nbsp;&nbsp;&nbsp;
        {{ $t->decisione === 'bloccato' ? '☒' : '☐' }} Lotto BLOCCATO (IO-80 §5, rif. NC n. {{ $t->nc_numero ?: '______' }})
    </td></tr>
    @if ($t->note)<tr><td class="e">Note</td><td colspan="3">{{ $t->note }}</td></tr>@endif
</table>
</body></html>
