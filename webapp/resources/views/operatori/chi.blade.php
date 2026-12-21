@extends('operatori.layout')
@section('titolo', 'Chi sei?')
@section('contenuto')
<section class="pannello stretto" style="margin:0 auto">
    <h1 style="margin-top:0">Chi sei?</h1>
    @if (empty($operatori))
        <p class="banda avviso" style="margin:0">Non ci sono operatori nell'elenco. Chiedi a un Admin di aggiungerli in
            <em>Postazione operatori → Operatori del forno</em>.</p>
    @else
        <p class="muto">Scegli il tuo nome: tutte le fasi che registri su questo dispositivo saranno a tuo nome, con data e ora.
            A fine turno usa <em>Cambia</em> in alto.</p>
        <form method="post" action="{{ route('operatori.chi.salva') }}" class="modulo scelta-operatore"
              onsubmit="try { sessionStorage.setItem('operatore_postazione', this.operatore_nome.value); } catch (e) {}">
            @csrf
            <label>Operatore
                <select name="operatore_nome" required>
                    <option value="">scegli il tuo nome…</option>
                    @foreach ($operatori as $o)<option value="{{ $o }}" @selected(old('operatore_nome', $attuale) === $o)>{{ $o }}</option>@endforeach
                </select>
            </label>
            <button type="submit" class="grande">Entra</button>
        </form>
    @endif
</section>
@endsection
