@php($F = \App\Support\Formato::class)
<div @class(['banda', 'ok' => $forno['ultima'] && $forno['eta_minuti'] <= 2 && $forno['ultima']->valida, 'avviso' => ! $forno['ultima'] || $forno['eta_minuti'] > 2 || ! $forno['ultima']->valida])>
    @if ($forno['ultima'])
        {{ $forno['macchina'] }} · temperatura camera di tostatura ({{ $forno['segnale'] }}):
        <strong>{{ $forno['ultima']->valida && $forno['ultima']->valore !== null ? $F::numero($forno['ultima']->valore, 1).' °C' : 'lettura non valida' }}</strong>
        alle {{ $F::oraLocale($forno['ultima']->minuto, 'H:i') }} del {{ $F::oraLocale($forno['ultima']->minuto, 'd/m/Y') }}
        · letture valide nell'ultima ora: <strong>{{ $forno['valide_ultima_ora'] }}/60</strong>
        @if ($forno['eta_minuti'] > 2 && $forno['ferma']?->registrazione_interrotta_il)
            <br><strong>⏹ Lettura al minuto ferma dal {{ $F::oraLocale($forno['ferma']->getRawOriginal('registrazione_interrotta_il'), 'd/m/Y H:i') }}</strong>
            (registrazione n. {{ $forno['ferma']->id }}): {{ $forno['ferma']->registrazione_motivo }} Riparte con la prossima registrazione.
        @elseif ($forno['eta_minuti'] > 2)
            <br><strong>⚠ Lettura al minuto ferma da {{ $forno['eta_minuti'] }} minuti</strong>: controllare l'Utilità di pianificazione sul server.
        @endif
        @if (! $forno['ultima']->valida)<br><strong>⚠ Il PLC non aggiorna il valore</strong> (FIOLINES.FREADDATE vecchio): le letture non valgono come registrazione CCP.@endif
    @else
        ⚠ Nessuna lettura al minuto del forno: il campionamento (<code>forno:campiona</code>) non è ancora partito.
    @endif
</div>
