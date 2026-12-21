{{-- Fasi della tostatura in sequenza. Parametri: $t, $fasi, $campiOra, $rotte ("tostatura" o "operatori"),
     $operatori (null = firma con accesso personale; elenco di nomi = postazione operatori) --}}
@php
    $ora = fn ($campo) => $t->getRawOriginal($campo) ? \App\Support\Formato::oraLocale($t->getRawOriginal($campo), 'd/m/Y H:i') : null;
@endphp
        <h2>Fasi della tostatura</h2>
        @php
            $corrente = \App\Services\Tostatura\RegistroTostature::faseCorrente($t);
            $ultimaFase = \App\Services\Tostatura\RegistroTostature::ultimaFaseRegistrata($t);
            $posCorrente = array_search($corrente, array_keys($fasi), true);
        @endphp
        <ol class="fasi">
            @foreach ($fasi as $fase => $etichetta)
                @php
                    $n = $loop->index;
                    $fatta = $fase !== 'conferma' && (bool) $t->getRawOriginal($fase);
                    $adesso = $fase === $corrente;
                    $conferma = $fase === 'conferma';
                @endphp
                <li><form method="post" action="{{ $conferma ? route($rotte.'.conferma', $t) : route($rotte.'.ora', $t) }}"
                      @if ($conferma) onsubmit="return confirm('Confermi la registrazione come operatore di tostatura? Dopo non potrai più modificarla.')" @endif>
                    @csrf
                    @unless ($conferma)<input type="hidden" name="campo" value="{{ $fase }}">@endunless
                    @if ($conferma && $adesso && $operatori !== null)
                        <label class="chi-conferma">Chi conferma? (scegli il tuo nome)
                            <select name="operatore_nome" required>
                                <option value="">scegli…</option>
                                @foreach ($operatori as $o)<option value="{{ $o }}" @selected(old('operatore_nome', $operatoreAttuale ?? null) === $o)>{{ $o }}</option>@endforeach
                            </select>
                        </label>
                    @endif
                    <button type="submit" @class(['grande', 'fase', 'fase-'.($n + 1), 'fatta' => $fatta, 'adesso' => $adesso, 'futura' => ! $fatta && ! $adesso]) @disabled(! $adesso)>
                        <strong>{{ $n + 1 }}. {{ $etichetta }}</strong>
                        <span>
                            @if ($fatta) ✓ registrato {{ $ora($fase) }}
                            @elseif ($adesso) premi adesso
                            @elseif ($n < $posCorrente) non registrato (si può inserire a mano qui sotto)
                            @else dopo la fase {{ $n }}
                            @endif
                        </span>
                    </button>
                </form></li>
            @endforeach
        </ol>
        <p class="piccolo muto">Le fasi si registrano in ordine.
            @if ($operatori === null) La conferma vale come firma dell'operatore (accesso personale, data e ora registrate).
            @else Ogni fase è registrata a nome dell'operatore scelto, con data e ora. @endif</p>
        @if ($ultimaFase)
            <details>
                <summary>Annulla l'ultima fase registrata ({{ $fasi[$ultimaFase] }})</summary>
                <form method="post" action="{{ route($rotte.'.annulla_fase', $t) }}" class="modulo"
                      onsubmit="return confirm('Annullare la fase {{ $fasi[$ultimaFase] }}? L\'orario resterà nello storico.')">
                    @csrf
                    <label>Motivo (obbligatorio)<input name="motivo" required maxlength="500" placeholder="es. pulsante premuto per errore"></label>
                    <button class="pericolo">Annulla {{ $fasi[$ultimaFase] }}</button>
                </form>
            </details>
        @endif
        <details>
            <summary>Correggi o inserisci un orario a mano</summary>
            <form method="post" action="{{ route($rotte.'.ora', $t) }}" class="modulo">
                @csrf
                <label>Orario<select name="campo">@foreach ($campiOra as $c => $e)<option value="{{ $c }}">{{ $e }}</option>@endforeach</select></label>
                <label>Data e ora<input type="datetime-local" name="ora" required></label>
                <label>Motivo (obbligatorio)<input name="motivo" required maxlength="500" placeholder="es. pulsante non premuto, ora letta dal quadro del forno"></label>
                <button class="secondario">Registra</button>
            </form>
        </details>
