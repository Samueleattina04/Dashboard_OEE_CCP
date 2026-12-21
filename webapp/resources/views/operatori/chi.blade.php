@extends('operatori.layout')
@section('titolo', 'Chi sei?')
@section('contenuto')
<section class="pannello stretto" style="margin:0 auto">
    <h1 style="margin-top:0">Chi sei?</h1>
    @if (empty($operatori))
        <p class="banda avviso" style="margin:0">Non ci sono operatori nell'elenco. Chiedi al SuperAdmin di aggiungerli in
            <em>Postazione operatori → Operatori del forno</em>.</p>
    @else
        <p class="muto">Tocca il tuo nome: tutte le fasi che registri su questo dispositivo saranno a tuo nome, con data e ora.
            A fine turno usa <em>Cambia operatore</em>.</p>
        <form method="post" action="{{ route('operatori.chi.salva') }}" class="scelta-operatore">
            @csrf
            @foreach ($operatori as $o)
                <button type="submit" name="operatore_nome" value="{{ $o }}" @class(['grande', 'secondario' => $o !== $attuale])>{{ $o }}</button>
            @endforeach
        </form>
    @endif
</section>
@endsection
