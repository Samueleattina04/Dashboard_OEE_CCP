@extends('operatori.layout')
@section('titolo', 'Tostature in corso')
@push('testa')<meta http-equiv="refresh" content="60">@endpush
@section('contenuto')
@php
    $F = \App\Support\Formato::class;
    $R = \App\Services\Tostatura\RegistroTostature::class;
    $ordine = array_keys($R::FASI);
@endphp
<div class="intestazione-postazione">
    <h1>Tostature in corso</h1>
    <a class="bottone grande-link" href="{{ route('operatori.nuova') }}">+ Nuova tostatura</a>
</div>
@if ($tostature->isEmpty())
    <section class="pannello"><p class="muto" style="margin:0">Nessuna tostatura in corso.</p></section>
@else
<section class="pannello pannello-schede">
<table class="a-schede">
    <thead><tr><th>N.</th><th>Lotto</th><th>Prodotto</th><th>Ricetta</th><th>Inizio riscaldamento</th><th>Fase da registrare</th><th></th></tr></thead>
    <tbody>
    @foreach ($tostature as $t)
        @php($fase = $R::faseCorrente($t))
        <tr>
            <td class="solo-tabella">{{ $t->id }}</td>
            <td class="titolo-scheda"><a href="{{ route('operatori.mostra', $t) }}">Lotto {{ $t->lotto ?: 'da scegliere' }}</a> <span class="muto solo-scheda">· n. {{ $t->id }}</span></td>
            <td data-etichetta="Prodotto">{{ $t->prodotto }}</td>
            <td data-etichetta="Ricetta">{{ $t->ricetta['codice'] ?? '' }}</td>
            <td data-etichetta="Riscaldamento dal">{{ $F::oraLocale($t->getRawOriginal('riscaldamento_il'), 'd/m H:i') ?: '—' }}</td>
            <td>@if ($fase)<span @class(['etichetta-fase', 'fase-'.(array_search($fase, $ordine, true) + 1)])>{{ $R::FASI[$fase] }}</span>@endif</td>
            <td class="azione"><a class="bottone" href="{{ route('operatori.mostra', $t) }}">Apri</a></td>
        </tr>
    @endforeach
    </tbody>
</table>
</section>
@endif
@endsection
