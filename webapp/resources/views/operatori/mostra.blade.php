@extends('operatori.layout')
@section('titolo', 'Tostatura n. '.$t->id)
@push('testa')<meta http-equiv="refresh" content="300">@endpush
@section('contenuto')
<p><a href="{{ route('operatori.index') }}">← Tostature in corso</a></p>
<h1>Lotto {{ $t->lotto ?: 'da scegliere' }} <span class="muto">· n. {{ $t->id }}</span></h1>
<p class="muto" style="margin-top:0">{{ $t->prodotto }} · ricetta {{ \App\Models\RicettaTostatura::etichettaDa($t->ricetta) }}</p>

@if ($t->registrazione_interrotta_il)
    <div class="banda errore">⏹ <strong>Lettura al minuto interrotta il {{ \App\Support\Formato::oraLocale($t->getRawOriginal('registrazione_interrotta_il'), 'd/m/Y H:i') }}</strong>.
        Motivo: {{ $t->registrazione_motivo }}</div>
@endif
@if ($t->lotto === '')
    <div class="banda avviso">
        @if ($lottiPiano)
            <form method="post" action="{{ route('operatori.lotto', $t) }}" class="riga-flex" style="align-items:end">
                @csrf
                <label>Scegli il lotto caricato nel piano<select name="lotto" required>@foreach ($lottiPiano as $l)<option value="{{ $l }}">{{ $l }}</option>@endforeach</select></label>
                <button>Imposta lotto</button>
            </form>
        @else
            Lotto da scegliere: il piano non ha ancora carichi nel Google Sheet. Serve prima della conferma.
        @endif
    </div>
@endif

<section class="pannello">
    @include('tostatura._fasi', ['rotte' => 'operatori', 'operatori' => $operatori])
</section>
@endsection
