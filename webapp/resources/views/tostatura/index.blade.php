@extends('layout')
@section('titolo', 'Tostatura CCP2')
@push('testa')<meta http-equiv="refresh" content="120">@endpush
@section('contenuto')
@php($F = \App\Support\Formato::class)
<div class="riga-flex" style="justify-content:space-between;align-items:center;margin-bottom:.5rem">
    <div>
        <h1>Report di tostatura per lotto – CCP2</h1>
        <p class="muto" style="margin:0">Rif. IO-80. Limite critico: temperatura camera di tostatura ≥ limite della ricetta per tutto l'intervallo X → Y, una lettura al minuto.</p>
    </div>
    <div class="riga-flex">
        @if (auth()->user()->puoApprovareTostatura())<a class="bottone secondario" href="{{ route('tostatura.ricette') }}">Ricette e limiti</a>@endif
        @if (auth()->user()->puoRegistrareTostatura())<a class="bottone" href="{{ route('tostatura.nuova') }}">+ Nuova tostatura</a>@endif
    </div>
</div>
@include('tostatura._forno')

<form class="filtri" method="get">
    <label>Stato<select name="stato"><option value="">tutti</option>@foreach (\App\Models\Tostatura::STATI as $k => $e)<option value="{{ $k }}" @selected(($filtri['stato'] ?? '') === $k)>{{ $e }}</option>@endforeach</select></label>
    <label>Lotto<input name="lotto" value="{{ $filtri['lotto'] ?? '' }}" placeholder="numero lotto"></label>
    <label>Dal<input type="date" name="dal" value="{{ $filtri['dal'] ?? '' }}"></label>
    <label>Al<input type="date" name="al" value="{{ $filtri['al'] ?? '' }}"></label>
    <button class="secondario">Filtra</button>
</form>

<section class="pannello">
<div class="scorri">
<table>
    <thead><tr><th>N.</th><th>Lotto</th><th>Prodotto</th><th>Ricetta</th><th>Ora X</th><th>Ora Y</th><th class="num">Durata</th><th class="num">T min</th><th>Esito CCP</th><th>Stato</th><th>Decisione</th><th></th></tr></thead>
    <tbody>
    @forelse ($tostature as $t)
        @php($e = $esiti[$t->id])
        <tr>
            <td>{{ $t->id }}</td>
            <td><a href="{{ route('tostatura.mostra', $t) }}"><strong>{{ $t->lotto }}</strong></a></td>
            <td>{{ $t->prodotto }}</td>
            <td>{{ $t->ricetta['codice'] ?? '' }}</td>
            <td>{{ $F::oraLocale($t->getRawOriginal('ora_x'), 'd/m H:i') ?: '—' }}</td>
            <td>{{ $F::oraLocale($t->getRawOriginal('ora_y'), 'd/m H:i') ?: '—' }}</td>
            <td class="num">{{ $t->ora_y && $e ? $e['durata_minuti'].' min' : '' }}</td>
            <td class="num">{{ $e && $e['t_min'] !== null ? \App\Domain\ValutazioneTostatura::testo($e['t_min'], $e['limite']).' °C' : '' }}</td>
            <td>@include('tostatura._esito', ['esito' => $t->ora_y ? $e : null])</td>
            <td>{{ \App\Models\Tostatura::STATI[$t->stato] }}</td>
            <td>{{ $t->decisione ? ($t->decisione === 'rilasciato' ? 'Rilasciato' : 'Bloccato') : '' }}</td>
            <td>@if ($t->ora_x)<a href="{{ route('tostatura.pdf', $t) }}" target="_blank">PDF</a>@endif</td>
        </tr>
    @empty
        <tr><td colspan="12" class="muto">Nessuna registrazione.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
{{ $tostature->links() }}
</section>

<p class="piccolo muto">
    Google Sheet (movimenti dei forni):
    @forelse ($gs as $s)
        {{ $s->scheda }} aggiornato {{ $s->ultimo_successo ? $F::oraLocale($s->ultimo_successo) : 'mai' }}@if ($s->errore) — <span class="avviso-testo">{{ \Illuminate\Support\Str::limit($s->errore, 160) }}</span>@endif @if (! $loop->last) · @endif
    @empty
        non ancora importato.
    @endforelse
</p>
@endsection
