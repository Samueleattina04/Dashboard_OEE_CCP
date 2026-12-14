@extends('layout')
@section('titolo', 'Ricette di tostatura')
@section('contenuto')
@php($F = \App\Support\Formato::class)
<p><a href="{{ route('tostatura.index') }}">← Tostature</a></p>
<h1>Ricette di tostatura e limiti critici</h1>
<p class="muto">Gestite dalla Qualità. Il limite critico è il valore minimo della temperatura camera di tostatura tra X e Y (un valore pari al limite è conforme).
    Ogni registrazione conserva i valori della ricetta con cui è stata creata: una modifica qui non cambia i report già fatti. Le modifiche sono nello storico modifiche.</p>

<section class="pannello">
    <div class="scorri"><table>
        <thead><tr><th>Codice</th><th>Descrizione</th><th class="num">T camera (°C)</th><th class="num">Permanenza (min)</th><th class="num">Limite critico (°C)</th><th>Attiva</th><th></th></tr></thead>
        <tbody>
        @foreach ($ricette as $r)
            <tr>
                <td><input form="ricetta-{{ $r->id }}" name="codice" value="{{ $r->codice }}" required maxlength="40" size="8"></td>
                <td><input form="ricetta-{{ $r->id }}" name="descrizione" value="{{ $r->descrizione }}" maxlength="200"></td>
                <td class="num"><input form="ricetta-{{ $r->id }}" type="number" step="0.1" name="temperatura_c" value="{{ $r->temperatura_c }}" required style="width:6rem"></td>
                <td class="num"><input form="ricetta-{{ $r->id }}" type="number" name="permanenza_min" value="{{ $r->permanenza_min }}" required style="width:5rem"></td>
                <td class="num"><input form="ricetta-{{ $r->id }}" type="number" step="0.1" name="limite_critico_c" value="{{ $r->limite_critico_c }}" required style="width:6rem"></td>
                <td><input form="ricetta-{{ $r->id }}" type="checkbox" name="attiva" value="1" @checked($r->attiva) aria-label="Attiva"></td>
                <td><form id="ricetta-{{ $r->id }}" method="post" action="{{ route('tostatura.ricette.salva') }}">@csrf<input type="hidden" name="id" value="{{ $r->id }}"><button class="secondario">Salva</button></form></td>
            </tr>
        @endforeach
        <tr>
            <td><input form="ricetta-nuova" name="codice" required maxlength="40" size="8" placeholder="140x20"></td>
            <td><input form="ricetta-nuova" name="descrizione" maxlength="200" placeholder="descrizione (facoltativa)"></td>
            <td class="num"><input form="ricetta-nuova" type="number" step="0.1" name="temperatura_c" required style="width:6rem" placeholder="140"></td>
            <td class="num"><input form="ricetta-nuova" type="number" name="permanenza_min" required style="width:5rem" placeholder="20"></td>
            <td class="num"><input form="ricetta-nuova" type="number" step="0.1" name="limite_critico_c" required style="width:6rem" placeholder="140"></td>
            <td><input form="ricetta-nuova" type="checkbox" name="attiva" value="1" checked aria-label="Attiva"></td>
            <td><form id="ricetta-nuova" method="post" action="{{ route('tostatura.ricette.salva') }}">@csrf<button>Aggiungi</button></form></td>
        </tr>
        </tbody>
    </table></div>
</section>
@endsection
