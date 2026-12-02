{{-- Registrar con la cámara del celular (CapturaEtiquetasController::celular, App\Services\CapturaEtiquetas): la página
     que abre el QR de Registrar paquete, o «Ayudar a registrar». Cada paquete se manda con una foto de su etiqueta (el
     sistema lee el nombre y el celular) o escrito a mano («Escribir»), y aparece en la lista de la PC, para corregirlo
     ahí. Varios celulares pueden mandar al mismo registro (Registrar entre varios): arriba se ve cuánto va en total y
     cuánto mandó cada uno. Sin el menú del panel: la cámara ocupa la pantalla. La mueve public/js/captura-celular.js; lo
     de cada paquete se escribe con textContent, nunca como HTML. --}}
@php($v = fn (string $archivo) => asset($archivo) . '?v=' . (@filemtime(public_path($archivo)) ?: 1))
<!DOCTYPE html>
<html lang="es" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0b0f14">
    <title>Registrar con el celular · Encarbox</title>
    <link rel="icon" href="{{ asset('img/pwa/icono-192.png') }}">
    <link rel="stylesheet" href="{{ $v('css/celular-pais.css') }}">
    <link rel="stylesheet" href="{{ $v('css/captura-celular.css') }}">
</head>
<body>
@if ($conexion === null)
    <main class="cc cc--sin">
        <div class="cc-sin">
            <img src="{{ asset('img/pwa/icono-192.png') }}" alt="" width="56" height="56">
            <h1>Este registro ya terminó</h1>
            <p>Ya se registró ese recibo, se tocó «Terminar» o pasaron más de {{ \App\Services\CapturaEtiquetas::HORAS_CONEXION }} horas. En la PC, en Registrar paquete, toca «Capturar con celulares»; aquí entra desde «Ayudar a registrar» o con el QR nuevo.</p>
            <a class="cc-boton" href="{{ route('filament.admin.pages.ayudar-a-registrar') }}">Ayudar a registrar</a>
        </div>
    </main>
@else
    <main class="cc"
          data-subir="{{ route('filament.admin.registro.camara.subir', ['token' => $token]) }}"
          data-escribir="{{ route('filament.admin.registro.camara.escribir', ['token' => $token]) }}"
          data-estado="{{ route('filament.admin.registro.camara.estado', ['token' => $token]) }}"
          data-deshacer="{{ route('filament.admin.registro.camara.deshacer', ['token' => $token, 'captura' => 0]) }}"
          data-tamano="{{ $tamanos['normal'] }}"
          data-inicio="{{ url('/admin') }}">
        <header class="cc-cabeza">
            <div class="cc-cabeza__texto">
                <h1>Registrar con el celular</h1>
                <p>{{ $tuyo ? 'Para tu registro en la PC' : ($pc !== null ? "Para el registro de {$pc} en la PC" : 'Para el registro abierto en la PC') }}</p>
            </div>
            <span class="cc-cuenta" aria-live="polite">0 tuyos</span>
        </header>

        {{-- Cuánto va en todo el recibo y cuánto mandó cada uno: lo pregunta la página cada 5 segundos --}}
        <p class="cc-resumen" aria-live="polite" hidden>
            <strong class="cc-resumen__total"></strong>
            <span class="cc-resumen__personas"></span>
        </p>

        @if ($demo)
            <p class="cc-nota">Demo: lo leído de una foto es de ejemplo, no sale de la foto.</p>
        @elseif (! $lee)
            <p class="cc-nota">La lectura automática no está activada: las fotos llegan a la PC y ahí se escriben los datos mirándolas. O toca «Escribir».</p>
        @endif

        <section class="cc-camara" aria-label="Cámara">
            <video class="cc-video" playsinline muted autoplay></video>
            <div class="cc-marco" aria-hidden="true"><span></span></div>
            <p class="cc-guia">Encuadra la etiqueta: que se lean el nombre y el celular</p>
            <div class="cc-destello" aria-hidden="true"></div>
            <button type="button" class="cc-linterna" aria-pressed="false" aria-label="Linterna" hidden>
                <span aria-hidden="true">🔦</span>
            </button>
            <div class="cc-error" hidden>
                <strong class="cc-error__titulo"></strong>
                <p class="cc-error__detalle"></p>
                <button type="button" class="cc-boton cc-reintentar">Volver a intentar</button>
            </div>
        </section>

        {{-- El tamaño de lo que se manda (la tarifa del paquete): vale para las fotos y para lo escrito --}}
        <div class="cc-tamano">
            <span class="cc-tamano__titulo" id="cc-tamano-titulo">Tamaño</span>
            <div class="cc-tamano__opciones" role="radiogroup" aria-labelledby="cc-tamano-titulo">
                @foreach ($tamanos['opciones'] as $opcion)
                    <button type="button" role="radio" class="cc-tamano__opcion" data-bs="{{ $opcion['bs'] }}" data-detalle="{{ $opcion['detalle'] }}"
                            aria-checked="{{ abs($opcion['bs'] - $tamanos['normal']) < 0.001 ? 'true' : 'false' }}">{{ $opcion['texto'] }}</button>
                @endforeach
            </div>
            <p class="cc-tamano__detalle"></p>
        </div>

        <div class="cc-controles">
            <label class="cc-lateral cc-galeria">
                <input type="file" accept="image/*" multiple>
                <span aria-hidden="true">🖼️</span>
                <span>Galería</span>
            </label>
            <button type="button" class="cc-disparo" aria-label="Tomar la foto"><span></span></button>
            <button type="button" class="cc-lateral cc-abrir-escribir">
                <span aria-hidden="true">✍️</span>
                <span>Escribir</span>
            </button>
        </div>

        <p class="cc-aviso" role="status" hidden></p>

        <ol class="cc-lista" aria-label="Lo que mandaste" aria-live="polite"></ol>

        <template class="cc-modelo">
            <li class="cc-item" data-estado="leyendo">
                <img class="cc-item__foto" alt="">
                <span class="cc-item__mano" aria-hidden="true" hidden>✍️</span>
                <div class="cc-item__datos">
                    <strong class="cc-item__nombre">Leyendo…</strong>
                    <span class="cc-item__celular"></span>
                    <span class="cc-item__detalle"></span>
                    <span class="cc-item__nota"></span>
                </div>
                <button type="button" class="cc-item__boton" hidden>Deshacer</button>
            </li>
        </template>

        {{-- «Escribir»: un paquete a mano, sin foto. Se queda abierto para escribir uno detrás de otro --}}
        <section class="cc-escribir" role="dialog" aria-modal="true" aria-labelledby="cc-escribir-titulo" hidden>
            <form class="cc-escribir__caja" novalidate autocomplete="off">
                <header class="cc-escribir__cabeza">
                    <h2 id="cc-escribir-titulo">Escribir un paquete</h2>
                    <button type="button" class="cc-escribir__cerrar" data-cerrar aria-label="Cerrar">✕</button>
                </header>

                <label class="cc-campo">
                    <span>Nombre del destinatario</span>
                    <input name="nombre" type="text" maxlength="{{ \App\Services\CapturaEtiquetas::LARGO_NOMBRE }}" autocapitalize="words" enterkeyhint="next" required>
                    <small class="cc-campo__error" data-error="nombre" hidden></small>
                </label>

                <div class="cc-campo">
                    <label for="cc-celular">Celular</label>
                    <span class="eb-celular" data-celular-grupo>
                        {!! \App\Support\Telefono::botonPais(null) !!}
                        <input id="cc-celular" name="celular" type="tel" inputmode="tel" maxlength="30" placeholder="8 dígitos" enterkeyhint="next" required data-celular>
                    </span>
                    <small class="cc-campo__error" data-error="celular" hidden></small>
                </div>

                <label class="cc-campo">
                    <span>Qué es <em>(si no lo sabes, déjalo vacío: va «Varios»)</em></span>
                    <input name="descripcion" type="text" maxlength="{{ \App\Services\CapturaEtiquetas::LARGO_DESCRIPCION }}" placeholder="Varios" autocapitalize="sentences" enterkeyhint="send">
                    <small class="cc-campo__error" data-error="descripcion" hidden></small>
                </label>

                <div class="cc-tamano cc-tamano--form">
                    <span class="cc-tamano__titulo" id="cc-tamano-titulo-2">Tamaño</span>
                    <div class="cc-tamano__opciones" role="radiogroup" aria-labelledby="cc-tamano-titulo-2">
                        @foreach ($tamanos['opciones'] as $opcion)
                            <button type="button" role="radio" class="cc-tamano__opcion" data-bs="{{ $opcion['bs'] }}" data-detalle="{{ $opcion['detalle'] }}"
                                    aria-checked="{{ abs($opcion['bs'] - $tamanos['normal']) < 0.001 ? 'true' : 'false' }}">{{ $opcion['texto'] }}</button>
                        @endforeach
                    </div>
                    <p class="cc-tamano__detalle"></p>
                </div>

                <p class="cc-escribir__hecho" role="status" hidden></p>

                <div class="cc-escribir__botones">
                    <button type="submit" class="cc-boton cc-escribir__agregar">Agregar</button>
                    <button type="button" class="cc-boton cc-boton--suave" data-cerrar>Listo</button>
                </div>
            </form>
        </section>
    </main>
    <script src="{{ $v('js/celular-pais.js') }}" defer></script>
    <script src="{{ $v('js/captura-celular.js') }}" defer></script>
@endif
</body>
</html>
