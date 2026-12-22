@extends('operatori.layout')
@section('titolo', 'Nuova tostatura')
@section('contenuto')
@php($F = \App\Support\Formato::class)
<p><a href="{{ route('operatori.index') }}">← Tostature in corso</a></p>
<h1>Nuova tostatura</h1>

@if (! $scelto)
    {{-- Passo 1: scelta del piano --}}
    <section class="pannello pannello-schede">
        <div class="intestazione-piani">
            <h2><span class="passo">1</span> Scegli il piano <span class="muto piccolo">({{ $macchinario }}, Google Sheet)</span></h2>
            <form method="post" action="{{ route('operatori.aggiorna_piani') }}" class="in-linea" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Aggiorno…'">
                @csrf<button class="secondario">⟳ Aggiorna</button>
            </form>
        </div>
        <p class="piccolo muto" style="margin-top:0">Piani letti dal Google Sheet {{ \App\GoogleSheet\AggiornamentoFoglio::quando($aggiornatoIl) }}.</p>
        @if ($piani->isEmpty())
            <p class="muto">Nessun piano non finito negli ultimi giorni.</p>
        @else
        <table class="a-schede">
            <thead><tr><th>Prodotto</th><th>Creato</th><th>Lotti</th><th class="num">kg caricati</th><th></th></tr></thead>
            <tbody>
            @foreach ($piani as $p)
                <tr>
                    <td class="titolo-scheda">{{ $p->prodotto }}</td>
                    <td data-etichetta="Creato">{{ $F::oraLocale($p->creato_il, 'd/m H:i') }}</td>
                    <td data-etichetta="Lotti">{{ $p->lotti ? implode(', ', $p->lotti) : 'nessun carico' }}</td>
                    <td data-etichetta="kg caricati" class="num">{{ $p->kg_caricati ? number_format($p->kg_caricati, 0, ',', '.') : '—' }}</td>
                    <td class="azione"><a class="bottone" href="{{ route('operatori.nuova', ['piano' => $p->id]) }}">Utilizza</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </section>
@else
    {{-- Passi 2 e 3: lotto e ricetta, poi un solo pulsante --}}
    <section class="pannello stretto">
        <h2><span class="passo">1</span> Piano</h2>
        <p class="riepilogo-piano"><strong>{{ $scelto->prodotto }}</strong><br>
            <span class="muto">creato il {{ $F::oraLocale($scelto->creato_il, 'd/m/Y H:i') }}</span></p>
        <a class="bottone secondario" href="{{ route('operatori.nuova') }}">Cambia piano</a>
    </section>
    <section class="pannello stretto">
        <form method="post" action="{{ route('operatori.crea') }}" class="modulo">
            @csrf
            <input type="hidden" name="gs_piano_id" value="{{ $scelto->id }}">
            <h2><span class="passo">2</span> Lotto e ricetta</h2>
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
            <h2><span class="passo">3</span> Inizia</h2>
            <button class="grande fase fase-1 adesso"><strong>Inizia</strong><span>crea e registra Inizio Riscaldamento</span></button>
        </form>
    </section>
@endif
@endsection
