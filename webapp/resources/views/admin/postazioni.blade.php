@extends('layout')
@section('titolo', 'Postazione operatori')
@section('contenuto')
@php($F = \App\Support\Formato::class)
<h1>Postazione operatori</h1>
<p class="muto">Gli operatori del forno entrano con un link, senza username e password, e vedono solo le tostature in corso.
    Alla conferma scelgono il proprio nome dall'elenco qui sotto: il nome è <strong>dichiarato</strong>, non verificato.</p>

@if (session('link_postazione'))
    <div class="banda avviso">
        <strong>Link della postazione</strong> (mostrato solo ora: copialo e aprilo sul tablet del reparto, poi salvalo nei preferiti).<br>
        <input value="{{ session('link_postazione') }}" readonly style="width:100%;font-family:monospace;margin-top:.4rem" onclick="this.select()">
        <span class="piccolo">Chi ha il link può registrare tostature: non inviarlo fuori dal reparto. Se va perso o finisce in mani sbagliate, premi "Nuovo link".</span>
    </div>
@endif

<section class="pannello">
    <h2>Postazioni</h2>
    <table>
        <thead><tr><th>Nome</th><th>Stato</th><th>Ultimo accesso</th><th></th></tr></thead>
        <tbody>
        @forelse ($postazioni as $p)
            <tr><td>{{ $p->nome }}</td><td>{{ $p->attiva ? 'attiva' : 'disattivata' }}</td>
                <td>{{ $p->ultimo_accesso_il ? $F::oraLocale($p->getRawOriginal('ultimo_accesso_il'), 'd/m/Y H:i') : '—' }}</td>
                <td class="riga-flex">
                    <form method="post" action="{{ route('admin.postazioni.rigenera', $p) }}" onsubmit="return confirm('Creare un nuovo link? Quello attuale smetterà di funzionare sui tablet.')">@csrf<button class="secondario">Nuovo link</button></form>
                    <form method="post" action="{{ route('admin.postazioni.attiva', $p) }}">@csrf<input type="hidden" name="attiva" value="{{ $p->attiva ? 0 : 1 }}">
                        <button @class(['pericolo' => $p->attiva, 'secondario' => ! $p->attiva])>{{ $p->attiva ? 'Disattiva' : 'Riattiva' }}</button></form>
                </td></tr>
        @empty
            <tr><td colspan="4" class="muto">Nessuna postazione.</td></tr>
        @endforelse
        </tbody>
    </table>
    <form method="post" action="{{ route('admin.postazioni.crea') }}" class="riga-flex" style="margin-top:.75rem;align-items:end">
        @csrf
        <label>Nome della postazione<input name="nome" required maxlength="80" placeholder="es. Tablet forno"></label>
        <button>Crea postazione e link</button>
    </form>
</section>

<section class="pannello">
    <h2>Operatori del forno (elenco per la conferma)</h2>
    <table>
        <thead><tr><th>Nome</th><th>Stato</th><th></th></tr></thead>
        <tbody>
        @forelse ($operatori as $o)
            <tr><td>{{ $o->nome }}</td><td>{{ $o->attivo ? 'in elenco' : 'tolto' }}</td>
                <td><form method="post" action="{{ route('admin.operatori_forno.attivo', $o) }}">@csrf<input type="hidden" name="attivo" value="{{ $o->attivo ? 0 : 1 }}">
                    <button class="secondario">{{ $o->attivo ? 'Togli dall\'elenco' : 'Rimetti in elenco' }}</button></form></td></tr>
        @empty
            <tr><td colspan="3" class="muto">Nessun operatore: aggiungili, altrimenti dalla postazione non si può confermare.</td></tr>
        @endforelse
        </tbody>
    </table>
    <form method="post" action="{{ route('admin.operatori_forno.aggiungi') }}" class="riga-flex" style="margin-top:.75rem;align-items:end">
        @csrf
        <label>Nome e cognome<input name="nome" required maxlength="120"></label>
        <button class="secondario">Aggiungi</button>
    </form>
</section>
@endsection
