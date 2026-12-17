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
    <form method="post" action="{{ route('tostatura.crea') }}" class="modulo">
        @csrf
        <input type="hidden" name="gs_piano_id" value="{{ old('gs_piano_id', $scelto->id ?? '') }}">
        <label>Lotto<input name="lotto" required maxlength="80" value="{{ old('lotto', $scelto->lotti[0] ?? '') }}" list="lotti-gs" autocomplete="off"></label>
        <datalist id="lotti-gs">@foreach ($piani->pluck('lotti')->flatten()->unique() as $l)<option value="{{ $l }}">@endforeach</datalist>
        <label>Prodotto<input name="prodotto" required maxlength="200" value="{{ old('prodotto', $scelto->prodotto ?? '') }}"></label>
        <label>Ricetta impostata
            <select name="ricetta_id" required>
                <option value="">scegli…</option>
                @foreach ($ricette as $r)<option value="{{ $r->id }}" @selected(old('ricetta_id') == $r->id)>{{ $r->etichetta() }} · limite ≥ {{ $F::numero($r->limite_critico_c, 1) }} °C</option>@endforeach
            </select>
        </label>
        <p class="piccolo muto">Gli orari si registrano con i pulsanti: l'ora è quella del server, non va scritta a mano.</p>
        <div class="riga-flex">
            <button name="avvia" value="riscaldamento_il">Crea e segna inizio riscaldamento</button>
            <button name="avvia" value="ora_x" class="secondario">Crea e segna ora X (primo prodotto entra)</button>
            <button class="secondario">Solo crea</button>
        </div>
    </form>
</section>

<section class="pannello">
    <h2>Piani recenti nel Google Sheet ({{ $macchinario }})</h2>
    <p class="piccolo muto">Scegli il piano per precompilare lotto e prodotto (restano modificabili).</p>
    <div class="scorri">
    <table>
        <thead><tr><th>Creato</th><th>Prodotto</th><th>Lotti</th><th>Primo carico</th><th class="num">kg caricati</th><th></th></tr></thead>
        <tbody>
        @forelse ($piani as $p)
            <tr @class(['selezionata' => ($scelto->id ?? null) === $p->id])>
                <td>{{ $F::oraLocale($p->creato_il, 'd/m H:i') }}</td>
                <td>{{ $p->prodotto }} @if ($p->finito)<span class="muto piccolo">(finito)</span>@endif</td>
                <td class="piccolo">{{ implode(', ', $p->lotti) }}</td>
                <td>{{ $p->primo_carico ? $F::oraLocale($p->primo_carico, 'd/m H:i') : '—' }}</td>
                <td class="num">{{ $p->kg_caricati ? number_format($p->kg_caricati, 0, ',', '.') : '' }}</td>
                <td><a href="{{ route('tostatura.nuova', ['piano' => $p->id]) }}">Utilizza</a></td>
            </tr>
        @empty
            <tr><td colspan="6" class="muto">Nessun piano negli ultimi giorni (Google Sheet non ancora importato?).</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</section>
</div>
@endsection
