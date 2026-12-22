<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#256abf">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Tostatura">
    <meta name="format-detection" content="telephone=no">
    <title>@yield('titolo', 'Tostatura') — Postazione operatori</title>
    <script>
        (function () { try { var t = localStorage.getItem('tema'); if (t === 'light' || t === 'dark') document.documentElement.dataset.theme = t; } catch (e) {} })();
    </script>
    @php($operatoreScelto = session(\App\Http\Middleware\RichiedePostazione::OPERATORE))
    @if ($operatoreScelto && ! request()->routeIs('operatori.chi'))
    <script>
        // L'operatore vale solo finché la pagina resta aperta: chiusa la scheda (o il browser) si torna a "Chi sei?"
        (function () {
            var ok = true;
            try { ok = sessionStorage.getItem('operatore_postazione') === @json($operatoreScelto); } catch (e) {}
            if (!ok) location.replace(@json(route('operatori.chi', ['chiusa' => 1])));
        })();
    </script>
    @endif
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    @stack('testa')
</head>
<body class="postazione">
<header class="testata">
    <a class="marchio" href="{{ route('operatori.index') }}">Tostatura CCP2</a>
    <div class="utente">
        @if (session(\App\Http\Middleware\RichiedePostazione::OPERATORE))
            <span class="operatore-attuale">👤 <strong>{{ session(\App\Http\Middleware\RichiedePostazione::OPERATORE) }}</strong></span>
            <a class="bottone secondario piccolo-esci" href="{{ route('operatori.chi') }}" title="Cambia operatore">Cambia</a>
        @else
            <span>{{ auth()->user()?->name }}</span>
        @endif
        <form method="post" action="{{ route('operatori.esci') }}" class="in-linea"
              onsubmit="return confirm('Uscire dalla postazione su questo dispositivo? Per rientrare servirà di nuovo il link.')">
            @csrf<button class="secondario piccolo-esci">Esci</button></form>
    </div>
</header>
<main class="contenuto">
    @if (session('ok'))<div class="banda ok">{{ session('ok') }}</div>@endif
    @if (session('avviso'))<div class="banda avviso">{{ session('avviso') }}</div>@endif
    @if ($errors->any())
        <div class="banda errore"><ul class="errori" style="margin:0;padding-left:1.2rem">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif
    @yield('contenuto')
</main>
</body>
</html>
