@php($v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo)))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Sorteo navideño · Encarbox</title>
    <link rel="icon" href="{{ asset('img/pwa/icono-192.png') }}">
    <link rel="stylesheet" href="{{ $v('css/sorteo.css') }}">
</head>
{{-- La pantalla que se comparte en el live (App\Http\Controllers\SorteoController). La arma public/js/sorteo.js --}}
<body data-estado="{{ route('sorteo.estado') }}" data-sortear="{{ route('sorteo.sortear') }}" data-avisar="{{ url('sorteo/avisar') }}">
    <div class="luces"></div>
    <p class="prueba" id="prueba" hidden>PRUEBA · nombres inventados, no gana nadie</p>
    <main>
        <section class="ruleta">
            <canvas id="ruleta" width="1400" height="1400"></canvas>
            <img class="centro" src="{{ asset('img/sitio/isotipo-grande.webp') }}" alt="">
            <span class="flecha"></span>
        </section>
        <section class="lado">
            <p class="marca">ENCARBOX</p>
            <h1>¡Gran sorteo <b>navideño!</b></h1>
            <p class="como" id="como">Escribe <b>ENCARBOX</b> por WhatsApp al <b>{{ $numero }}</b></p>
            <p class="cuantos"><b id="cuantos">0</b> <span id="palabra">clientes participando</span></p>
            <p class="pasa" id="pasa">&nbsp;</p>
            <div class="botones">
                <button type="button" id="vaso">Sortear vaso</button>
                <button type="button" id="canaston" class="grande">Sortear canastón</button>
            </div>
            <h2>Ganadores</h2>
            <ol id="ganadores"></ol>
        </section>
    </main>
    <footer>
        <button type="button" id="completa">Pantalla completa</button>
        <button type="button" id="probar">Probar la ruleta</button>
        <span>Participan los clientes de Encarbox. Todos los de la ruleta tienen la misma probabilidad.</span>
    </footer>
    <div class="gano" id="gano" hidden>
        <canvas id="papelitos"></canvas>
        <div>
            <p id="gano-premio"></p>
            <h3 id="gano-nombre"></h3>
            <p id="gano-celular"></p>
            <button type="button" id="seguir">Seguir</button>
        </div>
    </div>
    <script src="{{ $v('js/sorteo.js') }}"></script>
</body>
</html>
