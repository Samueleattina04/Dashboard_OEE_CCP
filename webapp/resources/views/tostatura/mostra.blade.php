@extends('layout')
@section('titolo', 'Tostatura '.($t->lotto ?: 'n. '.$t->id))
@section('contenuto')
@php
    $F = \App\Support\Formato::class;
    $V = \App\Domain\ValutazioneTostatura::class;
    $r = $v['riepilogo'] ?? null;
    $u = auth()->user();
    $ora = fn ($campo) => $t->getRawOriginal($campo) ? $F::oraLocale($t->getRawOriginal($campo), 'd/m/Y H:i') : null;
    $nomiAzioni = ['creata' => 'Registrazione creata', 'riscaldamento_il' => 'Inizio riscaldamento', 'ora_x' => 'Ora X', 'ora_y' => 'Ora Y',
        'dati_modificati' => 'Dati modificati', 'confermata' => 'Confermata dall\'operatore', 'riaperta' => 'Riaperta', 'approvata' => 'Approvata',
        'fase_annullata' => 'Fase annullata', 'registrazione_interrotta' => 'Registrazione al minuto interrotta'];
@endphp
<p><a href="{{ route('tostatura.index') }}">← Tostature</a></p>
<div class="riga-flex" style="justify-content:space-between;align-items:center">
    <h1>Lotto {{ $t->lotto ?: 'da scegliere' }} <span class="muto">· registrazione n. {{ $t->id }}</span></h1>
    <div class="riga-flex" style="align-items:center">
        <span class="etichetta-stato">{{ \App\Models\Tostatura::STATI[$t->stato] }}</span>
        @if ($t->ora_x)<a class="bottone secondario" href="{{ route('tostatura.pdf', $t) }}" target="_blank">{{ $t->stato === 'approvata' ? 'PDF archiviato' : 'Anteprima PDF' }}</a>@endif
    </div>
</div>
@if ($t->modificabile()) @include('tostatura._forno') @endif
@if ($t->registrazione_interrotta_il)
    <div class="banda errore">⏹ <strong>Lettura al minuto interrotta il {{ $ora('registrazione_interrotta_il') }}</strong>
        (nessuna temperatura registrata da quel minuto).<br>Motivo: {{ $t->registrazione_motivo }}</div>
@endif
@if ($t->modificabile() && $t->lotto === '' && $u->puoRegistrareTostatura())
    <div class="banda avviso">
        @if ($lottiPiano)
            <form method="post" action="{{ route('tostatura.dati', $t) }}" class="riga-flex" style="align-items:end">
                @csrf<input type="hidden" name="ricetta_id" value="{{ $t->ricetta_id }}">
                <label>Scegli il lotto caricato nel piano<select name="lotto" required>@foreach ($lottiPiano as $l)<option value="{{ $l }}">{{ $l }}</option>@endforeach</select></label>
                <button>Imposta lotto</button>
            </form>
        @else
            Lotto da scegliere: il piano {{ $t->gs_piano_id }} non ha ancora carichi nel Google Sheet (importato ogni {{ config('tostatura.google.minuti') }} minuti). Serve prima della conferma.
        @endif
    </div>
@endif
@if ($t->modificabile() && $t->ora_x && ! $t->ora_y && $r && $r['durata_minuti'] > 12 * 60)
    <div class="banda avviso">⚠ Tostatura in corso da <strong>{{ intdiv($r['durata_minuti'], 60) }} ore</strong>: l'ora Y non è stata registrata?
        Se il forno è stato svuotato, inserisci l'ora Y a mano con il motivo. Se il lavoro è ripreso dopo una fermata, chiudi questa registrazione e aprine una nuova per lo stesso lotto.</div>
@endif

<div class="griglia" style="grid-template-columns:minmax(300px,1.2fr) minmax(280px,1fr)">
<section class="pannello">
    <table class="scheda-dati">
        <tr><th>Forno</th><td>{{ $t->macchina }}</td></tr>
        <tr><th>Lotto</th><td>{{ $t->lotto ?: 'da scegliere' }}</td></tr>
        @if ($t->gs_piano_id)<tr><th>Piano Google Sheet</th><td>{{ $t->gs_piano_id }}</td></tr>@endif
        <tr><th>Prodotto</th><td>{{ $t->prodotto }}</td></tr>
        <tr><th>Ricetta impostata</th><td>{{ \App\Models\RicettaTostatura::etichettaDa($t->ricetta) }}</td></tr>
        <tr><th>Inizio riscaldamento</th><td>{{ $ora('riscaldamento_il') ?? 'non registrato' }}</td></tr>
        <tr><th>Ora X – inizio tostatura (ingresso primo prodotto)</th><td><strong>{{ $ora('ora_x') ?? '—' }}</strong></td></tr>
        <tr><th>Ora Y – fine tostatura (uscita ultimo prodotto)</th><td><strong>{{ $ora('ora_y') ?? ($t->ora_x ? 'in corso' : '—') }}</strong></td></tr>
        <tr><th>Durata X → Y</th><td>{{ $r ? $r['durata_minuti'].' min' : '—' }}@if ($r && ! $t->ora_y) <span class="muto">(fino ad adesso)</span>@endif</td></tr>
        <tr><th>Limite critico</th><td>≥ {{ $F::numero($t->limite(), 1) }} °C ({{ $F::numero($V::fahrenheit($t->limite()), 1) }} °F) per tutto l'intervallo X → Y</td></tr>
        <tr><th>T° minima registrata tra X e Y</th><td>{{ $r && $r['t_min'] !== null ? $V::testo($r['t_min'], $r['limite']).' °C ('.number_format($V::fahrenheit($r['t_min']), 1, ',', '').' °F)' : '—' }}</td></tr>
        <tr><th>N. letture &lt; {{ $F::numero($t->limite(), 1) }} °C tra X e Y</th><td>{{ $r['letture_sotto_limite'] ?? '—' }}</td></tr>
        <tr><th>Minuti senza lettura valida tra X e Y</th><td>{{ $r ? $r['letture_mancanti'].' su '.$r['letture_attese'] : '—' }}</td></tr>
        <tr><th>Esito CCP</th><td>@include('tostatura._esito', ['esito' => $r])</td></tr>
        @if ($t->stato === 'approvata')
            <tr><th>Decisione</th><td><strong>Lotto {{ $t->decisione === 'rilasciato' ? 'RILASCIATO' : 'BLOCCATO' }}</strong>@if ($t->nc_numero) · NC n. {{ $t->nc_numero }}@endif</td></tr>
            <tr><th>Impronta PDF (SHA-256)</th><td class="piccolo"><code>{{ $t->pdf_sha256 }}</code></td></tr>
        @endif
        @if ($t->note)<tr><th>Note</th><td>{{ $t->note }}</td></tr>@endif
    </table>
</section>

<section class="pannello">
    @if ($t->modificabile() && $u->puoRegistrareTostatura())
        <h2>Fasi della tostatura</h2>
        @php
            $corrente = \App\Services\Tostatura\RegistroTostature::faseCorrente($t);
            $ultimaFase = \App\Services\Tostatura\RegistroTostature::ultimaFaseRegistrata($t);
            $posCorrente = array_search($corrente, array_keys($fasi), true);
        @endphp
        <ol class="fasi">
            @foreach ($fasi as $fase => $etichetta)
                @php
                    $n = $loop->index;
                    $fatta = $fase !== 'conferma' && (bool) $t->getRawOriginal($fase);
                    $adesso = $fase === $corrente;
                    $conferma = $fase === 'conferma';
                @endphp
                <li><form method="post" action="{{ $conferma ? route('tostatura.conferma', $t) : route('tostatura.ora', $t) }}"
                      @if ($conferma) onsubmit="return confirm('Confermi la registrazione come operatore di tostatura? Dopo non potrai più modificarla.')" @endif>
                    @csrf
                    @unless ($conferma)<input type="hidden" name="campo" value="{{ $fase }}">@endunless
                    <button type="submit" @class(['grande', 'fase', 'fase-'.($n + 1), 'fatta' => $fatta, 'adesso' => $adesso, 'futura' => ! $fatta && ! $adesso]) @disabled(! $adesso)>
                        <strong>{{ $n + 1 }}. {{ $etichetta }}</strong>
                        <span>
                            @if ($fatta) ✓ registrato {{ $ora($fase) }}
                            @elseif ($adesso) premi adesso
                            @elseif ($n < $posCorrente) non registrato (si può inserire a mano qui sotto)
                            @else dopo la fase {{ $n }}
                            @endif
                        </span>
                    </button>
                </form></li>
            @endforeach
        </ol>
        <p class="piccolo muto">Le fasi si registrano in ordine. La conferma vale come firma dell'operatore (accesso personale, data e ora registrate).</p>
        @if ($ultimaFase)
            <details>
                <summary>Annulla l'ultima fase registrata ({{ $fasi[$ultimaFase] }})</summary>
                <form method="post" action="{{ route('tostatura.annulla_fase', $t) }}" class="modulo"
                      onsubmit="return confirm('Annullare la fase {{ $fasi[$ultimaFase] }}? L\'orario resterà nello storico.')">
                    @csrf
                    <label>Motivo (obbligatorio)<input name="motivo" required maxlength="500" placeholder="es. pulsante premuto per errore"></label>
                    <button class="pericolo">Annulla {{ $fasi[$ultimaFase] }}</button>
                </form>
            </details>
        @endif
        <details>
            <summary>Correggi o inserisci un orario a mano</summary>
            <form method="post" action="{{ route('tostatura.ora', $t) }}" class="modulo">
                @csrf
                <label>Orario<select name="campo">@foreach ($campiOra as $c => $e)<option value="{{ $c }}">{{ $e }}</option>@endforeach</select></label>
                <label>Data e ora<input type="datetime-local" name="ora" required></label>
                <label>Motivo (obbligatorio)<input name="motivo" required maxlength="500" placeholder="es. pulsante non premuto, ora letta dal quadro del forno"></label>
                <button class="secondario">Registra</button>
            </form>
        </details>
        <details>
            <summary>Modifica lotto, prodotto o ricetta</summary>
            <form method="post" action="{{ route('tostatura.dati', $t) }}" class="modulo">
                @csrf
                @if ($t->gs_piano_id)
                    <label>Lotto (tra quelli caricati nel piano)<select name="lotto" required>
                        @foreach (array_unique(array_filter([$t->lotto, ...$lottiPiano])) as $l)<option value="{{ $l }}" @selected($l === $t->lotto)>{{ $l }}</option>@endforeach
                    </select></label>
                    <label>Prodotto (dal piano)<input value="{{ $t->prodotto }}" readonly></label>
                @else
                    <label>Lotto<input name="lotto" value="{{ $t->lotto }}" required maxlength="80"></label>
                    <label>Prodotto<input name="prodotto" value="{{ $t->prodotto }}" required maxlength="200"></label>
                @endif
                <label>Ricetta<select name="ricetta_id">@foreach ($ricette as $ri)<option value="{{ $ri->id }}" @selected($ri->id === $t->ricetta_id)>{{ $ri->etichetta() }}</option>@endforeach</select></label>
                <label>Motivo (obbligatorio)<input name="motivo" required maxlength="500"></label>
                <button class="secondario">Salva</button>
            </form>
        </details>
    @elseif ($t->stato === 'confermata')
        <h2>Approvazione Responsabile (CQ-FG)</h2>
        <p class="piccolo">Confermata da <strong>{{ $t->operatore?->name }}</strong> il {{ $F::oraLocale($t->getRawOriginal('confermata_il'), 'd/m/Y H:i') }}.</p>
        @if ($u->puoApprovareTostatura())
            <form method="post" action="{{ route('tostatura.approva', $t) }}" class="modulo"
                  onsubmit="return confirm('Confermi la decisione? Il report verrà archiviato in PDF e non sarà più modificabile.')">
                @csrf
                <fieldset class="scelta">
                    <label><input type="radio" name="decisione" value="rilasciato" required> Lotto RILASCIATO</label>
                    <label><input type="radio" name="decisione" value="bloccato"> Lotto BLOCCATO (IO-80 §5)</label>
                </fieldset>
                <label>N. non conformità (obbligatorio se bloccato)<input name="nc_numero" maxlength="40"></label>
                <label>Note @if (($r['esito'] ?? null) !== 'conforme')<span class="avviso-testo">(obbligatorie per rilasciare: CCP non conforme o letture incomplete)</span>@endif
                    <textarea name="note" rows="2" maxlength="1000"></textarea></label>
                <button>Approva e archivia</button>
            </form>
            <details>
                <summary>Restituisci all'operatore</summary>
                <form method="post" action="{{ route('tostatura.riapri', $t) }}" class="modulo">@csrf
                    <label>Motivo<input name="motivo" required maxlength="500"></label>
                    <button class="secondario">Riapri</button>
                </form>
            </details>
        @else
            <p class="muto">In attesa dell'approvazione della Qualità.</p>
        @endif
    @elseif ($t->stato === 'approvata')
        <h2>Firme</h2>
        <p>Operatore tostatura: <strong>{{ $t->operatore?->name }}</strong>, {{ $F::oraLocale($t->getRawOriginal('confermata_il'), 'd/m/Y H:i') }}</p>
        <p>Approvazione Responsabile (CQ-FG): <strong>{{ $t->approvatore?->name }}</strong>, {{ $F::oraLocale($t->getRawOriginal('approvata_il'), 'd/m/Y H:i') }}</p>
        <p class="piccolo muto">Report approvato: registrazione e PDF non sono più modificabili.</p>
    @endif
</section>
</div>

<section class="pannello">
    <h2>Controllo con il Google Sheet</h2>
    <ul class="verifiche">
        @foreach ($controllo['verifiche'] as $c)<li class="verifica-{{ $c['livello'] }}">{{ $c['testo'] }}</li>@endforeach
    </ul>
    @if ($controllo['movimenti']->isNotEmpty())
    <details>
        <summary>Movimenti del forno nel Google Sheet ({{ $controllo['movimenti']->count() }})</summary>
        <div class="scorri"><table>
            <thead><tr><th>Ora</th><th>Forno</th><th>Operazione</th><th>Lotto</th><th class="num">kg</th><th>Operatore</th></tr></thead>
            <tbody>@foreach ($controllo['movimenti'] as $m)
                <tr @class(['selezionata' => strcasecmp((string) $m->lotto, $t->lotto) === 0])><td>{{ $F::oraLocale($m->avvenuto_il, 'd/m H:i') }}</td><td>{{ $m->macchinario }}</td><td>{{ $m->operazione }}</td>
                    <td>{{ $m->lotto }}</td><td class="num">{{ $m->kg !== null ? number_format($m->kg, 0, ',', '.') : '' }}</td><td>{{ $m->operatore }}</td></tr>
            @endforeach</tbody>
        </table></div>
    </details>
    @endif
</section>

@if ($v)
<section class="pannello">
    <h2>Registrazioni – temperatura camera di tostatura</h2>
    <p class="piccolo muto">In grigio: riscaldamento e svuotamento, fuori dall'intervallo X → Y. Una lettura al minuto; "—" = nessuna lettura valida in quel minuto.</p>
    @if (count($v['righe']) > 90)
    <details>
        <summary>Mostra le {{ count($v['righe']) }} letture al minuto</summary>
    @endif
    <div class="scorri"><table class="letture">
        <thead><tr><th>Data e ora</th><th>Fase</th><th class="num">T° toasting °C (°F)</th></tr></thead>
        <tbody>
        @foreach ($v['righe'] as $riga)
            <tr @class(['fuori' => ! $riga['nell_intervallo'], 'segna' => $riga['segna'], 'sotto' => $riga['sotto_limite'], 'manca' => $riga['nell_intervallo'] && $riga['mancante']])>
                <td>{{ $F::oraLocale($riga['minuto'].':00', 'd/m/Y H:i') }}</td>
                <td>{{ $riga['fase'] }}</td>
                <td class="num">@if ($riga['valore'] !== null){{ $V::testo($riga['valore'], $t->limite()) }} ({{ number_format($riga['fahrenheit'], 1, ',', '') }})@else — @if ($riga['nell_intervallo'])<span class="avviso-testo">lettura mancante</span>@endif @endif</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @if (count($v['righe']) > 90)
    </details>
    @endif
</section>
@endif

<section class="pannello">
    <h2>Storico della registrazione</h2>
    <table>
        <thead><tr><th>Quando</th><th>Chi</th><th>Azione</th><th>Dettagli</th><th>Motivo</th></tr></thead>
        <tbody>@foreach ($t->eventi as $e)
            <tr><td>{{ $F::oraLocale($e->getRawOriginal('creato_il'), 'd/m/Y H:i:s') }}</td><td>{{ $e->user_id ? $e->utente?->name : 'sistema (automatico)' }}</td><td>{{ $nomiAzioni[$e->azione] ?? $e->azione }}</td>
                <td class="piccolo">
                    @if (isset($e->dettagli['valore']))
                        {{ $F::oraLocale($e->dettagli['valore'], 'd/m/Y H:i') }} ({{ $e->dettagli['modo'] === 'manuale' ? 'inserito a mano' : 'pulsante' }})@if ($e->dettagli['precedente']) · prima: {{ $F::oraLocale($e->dettagli['precedente'], 'd/m/Y H:i') }}@endif
                    @elseif (isset($e->dettagli['prima']))
                        @foreach ($e->dettagli['dopo'] as $k => $x)@if ($e->dettagli['prima'][$k] !== $x){{ $k }}: {{ $e->dettagli['prima'][$k] }} → {{ $x }}; @endif @endforeach
                    @elseif ($e->azione === 'approvata')
                        Lotto {{ $e->dettagli['decisione'] }} · esito {{ $e->dettagli['esito'] }}@if ($e->dettagli['nc_numero']) · NC {{ $e->dettagli['nc_numero'] }}@endif
                    @elseif ($e->azione === 'fase_annullata')
                        {{ $fasi[$e->dettagli['campo']] ?? $e->dettagli['campo'] }} · era {{ $F::oraLocale($e->dettagli['precedente'], 'd/m/Y H:i') }}
                    @elseif ($e->azione === 'registrazione_interrotta')
                        dal minuto {{ $F::oraLocale($e->dettagli['minuto'], 'd/m/Y H:i') }}
                    @elseif ($e->azione === 'creata')
                        {{ $e->dettagli['lotto'] }} · {{ $e->dettagli['ricetta'] }}@if ($e->dettagli['gs_piano_id']) · piano GS {{ $e->dettagli['gs_piano_id'] }}@endif
                    @elseif (isset($e->dettagli['esito']))
                        esito {{ $e->dettagli['esito'] }}
                    @endif
                </td>
                <td class="piccolo">{{ $e->motivo }}</td></tr>
        @endforeach</tbody>
    </table>
</section>
@endsection
