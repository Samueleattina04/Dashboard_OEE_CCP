@php($etichette = ['conforme' => ['ok', '✔ Conforme'], 'non_conforme' => ['errore', '✖ Non conforme'], 'incompleta' => ['avviso', '⚠ Letture incomplete']])
@if ($esito)
    @php([$classe, $testo] = $etichette[$esito['esito']])
    <span class="esito esito-{{ $classe }}">{{ $testo }}</span>
@else
    <span class="muto">—</span>
@endif
