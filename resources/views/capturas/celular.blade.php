{{-- Registrar con la cámara del celular (CapturaEtiquetasController::celular, App\Services\CapturaEtiquetas): la página
     que abre el QR de Registrar paquete en la PC. Se fotografía cada etiqueta; el sistema lee el nombre y el celular y el
     paquete aparece en la lista de la PC, para corregirlo ahí. Sin el menú del panel: la cámara ocupa la pantalla. La
     mueve public/js/captura-celular.js; lo de cada foto se escribe con textContent, nunca como HTML. --}}
@php($v = fn (string $archivo) => asset($archivo) . '?v=' . (@filemtime(public_path($archivo)) ?: 1))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0b0f14">
    <title>Capturar etiquetas · Encarbox</title>
    <link rel="icon" href="{{ asset('img/pwa/icono-192.png') }}">
    <link rel="stylesheet" href="{{ $v('css/captura-celular.css') }}">
</head>
<body>
@if ($conexion === null)
    <main class="cc cc--sin">
        <div class="cc-sin">
            <img src="{{ asset('img/pwa/icono-192.png') }}" alt="" width="56" height="56">
            <h1>Este QR ya no sirve</h1>
            <p>Ya se registró ese recibo, se tocó «Terminar» o pasaron más de {{ \App\Services\CapturaEtiquetas::HORAS_CONEXION }} horas. En la PC, en Registrar paquete, toca «Capturar con el celular» y escanea el QR nuevo.</p>
            <a class="cc-boton" href="{{ url('/admin') }}">Ir al sistema</a>
        </div>
    </main>
@else
    <main class="cc"
          data-subir="{{ route('filament.admin.registro.camara.subir', ['token' => $token]) }}"
          data-deshacer="{{ route('filament.admin.registro.camara.deshacer', ['token' => $token, 'captura' => 0]) }}"
          data-inicio="{{ url('/admin') }}">
        <header class="cc-cabeza">
            <div class="cc-cabeza__texto">
                <h1>Capturar etiquetas</h1>
                <p>{{ $pc !== null ? "Para el registro de {$pc} en la PC" : 'Para el registro abierto en la PC' }}</p>
            </div>
            <span class="cc-cuenta" aria-live="polite">0 fotos</span>
        </header>

        @if ($demo)
            <p class="cc-nota">Demo: lo leído es de ejemplo, no sale de la foto.</p>
        @elseif (! $lee)
            <p class="cc-nota">La lectura automática no está activada: las fotos llegan a la PC y ahí se escriben los datos mirándolas.</p>
        @endif

        <section class="cc-camara" aria-label="Cámara">
            <video class="cc-video" playsinline muted autoplay></video>
            <div class="cc-marco" aria-hidden="true"><span></span></div>
            <p class="cc-guia">Encuadra la etiqueta: que se lean el nombre y el celular</p>
            <div class="cc-destello" aria-hidden="true"></div>
            <div class="cc-error" hidden>
                <strong class="cc-error__titulo"></strong>
                <p class="cc-error__detalle"></p>
                <button type="button" class="cc-boton cc-reintentar">Volver a intentar</button>
            </div>
        </section>

        <div class="cc-controles">
            <label class="cc-lateral cc-galeria">
                <input type="file" accept="image/*" multiple>
                <span aria-hidden="true">🖼️</span>
                <span>Galería</span>
            </label>
            <button type="button" class="cc-disparo" aria-label="Tomar la foto"><span></span></button>
            <button type="button" class="cc-lateral cc-linterna" aria-pressed="false" hidden>
                <span aria-hidden="true">🔦</span>
                <span>Linterna</span>
            </button>
            <span class="cc-lateral cc-hueco" aria-hidden="true"></span>
        </div>

        <p class="cc-aviso" role="status" hidden></p>

        <ol class="cc-lista" aria-label="Fotos que se mandaron" aria-live="polite"></ol>

        <template class="cc-modelo">
            <li class="cc-item" data-estado="leyendo">
                <img class="cc-item__foto" alt="">
                <div class="cc-item__datos">
                    <strong class="cc-item__nombre">Leyendo…</strong>
                    <span class="cc-item__celular"></span>
                    <span class="cc-item__nota"></span>
                </div>
                <button type="button" class="cc-item__boton" hidden>Deshacer</button>
            </li>
        </template>
    </main>
    <script src="{{ $v('js/captura-celular.js') }}" defer></script>
@endif
</body>
</html>
