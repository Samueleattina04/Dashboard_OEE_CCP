@extends('operatori.layout')
@section('titolo', 'Tostature in corso')
@push('testa')<meta http-equiv="refresh" content="60">@endpush
@section('contenuto')
@php($F = \App\Support\Formato::class)
<div class="riga-flex" style="justify-content:space-between;align-items:center;margin-bottom:.5rem">
    <h1>Tostature in corso</h1>
    <a class="bottone grande-link" href="{{ route('operatori.nuova') }}">+ Nuova tostatura</a>
</div>
<section class="pannello">
<div class="scorri">
<table>
    <thead><tr><th>N.</th><th>Lotto</th><th>Prodotto</th><th>Ricetta</th><th>Inizio riscaldamento</th><th>Fase da registrare</th><th></th></tr></thead>
    <tbody>
    @forelse ($tostature as $t)
        @php($fase = \App\Services\Tostatura\RegistroTostature::faseCorrente($t))
        <tr>
            <td>{{ $t->id }}</td>
            <td><a href="{{ route('operatori.mostra', $t) }}"><strong>{{ $t->lotto ?: 'da scegliere' }}</strong></a></td>
            <td>{{ $t->prodotto }}</td>
            <td>{{ $t->ricetta['codice'] ?? '' }}</td>
            <td>{{ $F::oraLocale($t->getRawOriginal('riscaldamento_il'), 'd/m H:i') ?: '—' }}</td>
            <td>@if ($fase)<span @class(['etichetta-fase', 'fase-'.(array_search($fase, array_keys(\App\Services\Tostatura\RegistroTostature::FASI), true) + 1)])>{{ \App\Services\Tostatura\RegistroTostature::FASI[$fase] }}</span>@endif</td>
            <td><a class="bottone" href="{{ route('operatori.mostra', $t) }}">Apri</a></td>
        </tr>
    @empty
        <tr><td colspan="7" class="muto">Nessuna tostatura in corso.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
</section>
@endsection
