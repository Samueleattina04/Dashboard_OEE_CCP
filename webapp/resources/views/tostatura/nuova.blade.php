@extends('layout')
@section('titolo', 'Nuova tostatura')
@section('contenuto')
@php($F = \App\Support\Formato::class)
<p><a href="{{ route('tostatura.index') }}">← Tostature</a></p>
<h1>Nuova registrazione di tostatura</h1>
@include('tostatura._forno')

@if ($ricette->isEmpty())
    <div class="banda avviso">Non ci sono ricette attive. La Qualità deve prima inserire le ricette con il limite critico
        @if (auth()->user()->puoApprovareTostatura()) (<a href="{{ route('tostatura.ricette') }}">Ricette e limiti</a>)@endif.</div>
@endif

<div class="griglia" style="grid-template-columns:minmax(300px,1fr) minmax(300px,1.3fr)">
<section class="pannello">
    <h2>Dati del lotto</h2>
    @if ($scelto)
    <form method="post" action="{{ route('tostatura.crea') }}" class="modulo">
        @csrf
        <input type="hidden" name="gs_piano_id" value="{{ $scelto->id }}">
        <p>Piano <strong>{{ $scelto->id }}</strong> del {{ $F::oraLocale($scelto->creato_il, 'd/m/Y H:i') }}</p>
        <label>Prodotto (dal piano)<input value="{{ $scelto->prodotto }}" readonly></label>
        @if ($scelto->lotti)
            <label>Lotto (tra quelli caricati nel piano)
                <select name="lotto" required>
                    @foreach ($scelto->lotti as $l)<option value="{{ $l }}" @selected(old('lotto') === $l)>{{ $l }}</option>@endforeach
                </select>
            </label>
        @else
            <p class="banda avviso">Il piano non ha ancora carichi: il lotto si sceglie dalla registrazione, dopo il primo carico (serve prima della conferma).</p>
        @endif
        <label>Ricetta impostata
            <select name="ricetta_id" required>
                <option value="">scegli…</option>
                @foreach ($ricette as $r)<option value="{{ $r->id }}" @selected(old('ricetta_id') == $r->id)>{{ $r->etichetta() }} · limite ≥ {{ $F::numero($r->limite_critico_c, 1) }} °C</option>@endforeach
            </select>
        </label>
        <p class="piccolo muto">Gli orari si registrano con i pulsanti: l'ora è quella del server, non va scritta a mano.</p>
        <div class="riga-flex">
            <button name="avvia" value="riscaldamento_il">Crea e registra Inizio Riscaldamento</button>
            <button class="secondario">Solo crea</button>
        </div>
    </form>
    @else
        <p class="banda avviso">Scegli il piano con <strong>Utilizza</strong> nella tabella "Piani recenti nel Google Sheet": lotto e prodotto
            si prendono solo da lì.@if (request()->filled('piano')) Il piano richiesto non è tra quelli disponibili (finito o di un altro macchinario?).@endif</p>
    @endif
    @error('gs_piano_id')<p class="banda errore">{{ $message }}</p>@enderror
</section>

<section class="pannello">
    <div class="intestazione-piani">
        <h2>Piani recenti nel Google Sheet ({{ $macchinario }})</h2>
        <form method="post" action="{{ route('tostatura.aggiorna_piani') }}" class="in-linea" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Aggiorno…'">
            @csrf<button class="secondario">⟳ Aggiorna</button>
        </form>
    </div>
    <p class="piccolo muto" style="margin-top:0">Piani letti dal Google Sheet {{ \App\GoogleSheet\AggiornamentoFoglio::quando($aggiornatoIl) }}.</p>
    <p class="piccolo muto">Solo i piani <strong>non finiti</strong> del {{ $macchinario }} degli ultimi 4 giorni (abbinamento al MES in Configurazione).</p>
    <div class="scorri">
    <table>
        <thead><tr><th>Creato</th><th>Prodotto</th><th>Lotti</th><th>Primo carico</th><th class="num">kg caricati</th><th></th></tr></thead>
        <tbody>
        @forelse ($piani as $p)
            <tr @class(['selezionata' => ($scelto->id ?? null) === $p->id])>
                <td>{{ $F::oraLocale($p->creato_il, 'd/m H:i') }}</td>
                <td>{{ $p->prodotto }}</td>
                <td class="piccolo">{{ implode(', ', $p->lotti) }}</td>
                <td>{{ $p->primo_carico ? $F::oraLocale($p->primo_carico, 'd/m H:i') : '—' }}</td>
                <td class="num">{{ $p->kg_caricati ? number_format($p->kg_caricati, 0, ',', '.') : '' }}</td>
                <td><a href="{{ route('tostatura.nuova', ['piano' => $p->id]) }}">Utilizza</a></td>
            </tr>
        @empty
            <tr><td colspan="6" class="muto">Nessun piano non finito negli ultimi giorni (Google Sheet non ancora importato?).</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</section>
</div>
@endsection
