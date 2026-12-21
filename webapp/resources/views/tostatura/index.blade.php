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
    <label>Stato<select name="stato"><option value="">tutti</option>@foreach (\App\Models\Tostatura::STATI as $k => $e)<option value="{{ $k }}" @selected(($filtri['stato'] ?? '') === $k)>{{ $e }}</option>@endforeach
        @if (auth()->user()->puoEliminareTostatura())<option value="eliminate" @selected(! empty($filtri['eliminate']))>Eliminate</option>@endif</select></label>
    <label>Lotto<input name="lotto" value="{{ $filtri['lotto'] ?? '' }}" placeholder="numero lotto"></label>
    <label>Dal<input type="date" name="dal" value="{{ $filtri['dal'] ?? '' }}"></label>
    <label>Al<input type="date" name="al" value="{{ $filtri['al'] ?? '' }}"></label>
    <button class="secondario">Filtra</button>
</form>

<section class="pannello">
<div class="scorri">
@php($puoEliminare = auth()->user()->puoEliminareTostatura())
<table class="elenco-tostature">
    <thead><tr><th class="num">N.</th><th>Lotto</th><th>Prodotto</th><th>Ricetta</th><th>Ora X</th><th>Ora Y</th><th class="num">Durata</th><th class="num">T min</th><th>Esito CCP</th><th>Stato</th><th>Decisione</th><th class="azione-col"></th>@if ($puoEliminare)<th class="azione-col"></th>@endif</tr></thead>
    <tbody>
    @forelse ($tostature as $t)
        @php($e = $esiti[$t->id])
        <tr>
            <td class="num">{{ $t->id }}</td>
            <td>@if ($t->trashed())<strong>{{ $t->lotto ?: '—' }}</strong>@else<a href="{{ route('tostatura.mostra', $t) }}"><strong>{{ $t->lotto ?: 'da scegliere' }}</strong></a>@endif</td>
            <td>{{ $t->prodotto }}</td>
            <td>{{ $t->ricetta['codice'] ?? '' }}</td>
            <td>{{ $F::oraLocale($t->getRawOriginal('ora_x'), 'd/m H:i') ?: '—' }}</td>
            <td>{{ $F::oraLocale($t->getRawOriginal('ora_y'), 'd/m H:i') ?: '—' }}</td>
            <td class="num">{{ $t->ora_y && $e ? $e['durata_minuti'].' min' : '' }}</td>
            <td class="num">{{ $e && $e['t_min'] !== null ? \App\Domain\ValutazioneTostatura::testo($e['t_min'], $e['limite']).' °C' : '' }}</td>
            <td>@include('tostatura._esito', ['esito' => $t->ora_y ? $e : null])</td>
            <td>@if ($t->trashed())<span class="avviso-testo">Eliminata</span>
                    <div class="piccolo muto">{{ $F::oraLocale($t->getRawOriginal('deleted_at'), 'd/m/Y H:i') }} · {{ $t->eliminataDa?->name }}<br>{{ $t->eliminata_motivo }}</div>
                @else{{ \App\Models\Tostatura::STATI[$t->stato] }}@endif</td>
            <td>{{ $t->decisione ? ($t->decisione === 'rilasciato' ? 'Rilasciato' : 'Bloccato') : '' }}</td>
            <td class="azione-col">@if ($t->ora_x && ! $t->trashed())<a href="{{ route('tostatura.pdf', $t) }}" target="_blank">PDF</a>@endif</td>
            @if ($puoEliminare)
            <td class="azione-col">
                @if (! $t->trashed() && $t->stato !== 'approvata')
                    <form method="post" action="{{ route('tostatura.elimina', $t) }}" class="in-linea"
                          onsubmit="var m = prompt('Eliminare la registrazione n. {{ $t->id }} (lotto {{ $t->lotto }})?\nScrivi il motivo (obbligatorio):'); if (!m || !m.trim()) return false; this.motivo.value = m; return true;">
                        @csrf @method('DELETE')<input type="hidden" name="motivo">
                        <button class="link-pericolo" title="Elimina la registrazione">Elimina</button>
                    </form>
                @endif
            </td>
            @endif
        </tr>
    @empty
        <tr><td colspan="{{ $puoEliminare ? 13 : 12 }}" class="muto">Nessuna registrazione.</td></tr>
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
