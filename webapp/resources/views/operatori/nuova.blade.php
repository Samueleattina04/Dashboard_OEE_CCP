@extends('operatori.layout')
@section('titolo', 'Nuova tostatura')
@section('contenuto')
@php($F = \App\Support\Formato::class)
<p><a href="{{ route('operatori.index') }}">← Tostature in corso</a></p>
<h1>Nuova tostatura</h1>

<div class="griglia" style="grid-template-columns:minmax(300px,1fr) minmax(300px,1.3fr)">
<section class="pannello">
    <h2>1. Piano · 2. Ricetta · 3. Inizia</h2>
    @if ($scelto)
    <form method="post" action="{{ route('operatori.crea') }}" class="modulo">
        @csrf
        <input type="hidden" name="gs_piano_id" value="{{ $scelto->id }}">
        <label>Prodotto (dal piano)<input value="{{ $scelto->prodotto }}" readonly></label>
        @if ($scelto->lotti)
            <label>Lotto
                <select name="lotto" required>
                    @foreach ($scelto->lotti as $l)<option value="{{ $l }}" @selected(old('lotto') === $l)>{{ $l }}</option>@endforeach
                </select>
            </label>
        @else
            <p class="banda avviso">Il piano non ha ancora carichi: il lotto si sceglie dopo, prima della conferma.</p>
        @endif
        <label>Ricetta
            <select name="ricetta_id" required>
                <option value="">scegli…</option>
                @foreach ($ricette as $r)<option value="{{ $r->id }}" @selected(old('ricetta_id') == $r->id)>{{ $r->etichetta() }}</option>@endforeach
            </select>
        </label>
        <button class="grande fase fase-1 adesso"><strong>Inizia</strong><span>crea e registra Inizio Riscaldamento</span></button>
    </form>
    @else
        <p class="banda avviso">Scegli il piano con <strong>Utilizza</strong> nella tabella qui accanto.</p>
    @endif
</section>

<section class="pannello">
    <h2>Piani nel Google Sheet ({{ $macchinario }})</h2>
    <div class="scorri">
    <table>
        <thead><tr><th>Creato</th><th>Prodotto</th><th>Lotti</th><th class="num">kg caricati</th><th></th></tr></thead>
        <tbody>
        @forelse ($piani as $p)
            <tr @class(['selezionata' => ($scelto->id ?? null) === $p->id])>
                <td>{{ $F::oraLocale($p->creato_il, 'd/m H:i') }}</td>
                <td>{{ $p->prodotto }}</td>
                <td class="piccolo">{{ implode(', ', $p->lotti) }}</td>
                <td class="num">{{ $p->kg_caricati ? number_format($p->kg_caricati, 0, ',', '.') : '' }}</td>
                <td><a class="bottone secondario" href="{{ route('operatori.nuova', ['piano' => $p->id]) }}">Utilizza</a></td>
            </tr>
        @empty
            <tr><td colspan="5" class="muto">Nessun piano non finito negli ultimi giorni.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</section>
</div>
@endsection
