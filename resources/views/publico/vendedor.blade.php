{{--
    La página privada de un vendedor (VendedorController, App\Services\EnlaceVendedor). Desde el 27 de noviembre, a pedido
    de Franz, ordenada como una app: arriba su nombre y sus tres cuentas, y cuatro pestañas, una a la vista por vez
    (public/js/vendedor-pagina.js; en el celular, en una barra fija abajo):
    - «Mis paquetes»: los de los últimos 30 días y los que todavía esperan, con el número, el destinatario, el estado y
      la fecha, sin montos ni celulares; con filtros y un buscador. Abajo, «Ver meses anteriores» (21 de diciembre): con
      ?mes=2026-10, la lista es la de lo que nos dejó ese mes, con los mismos filtros.
    - «Pedidos»: los que anota antes de traerlos (App\Services\PedidosVendedor).
    - «Recojo»: el que pide desde aquí (parciales/recojo-vendedor.blade.php).
    - «Mi mes»: su resumen por mes (App\Services\ResumenDelMes), con el único monto de la página, lo que pagó él al dejarlos.
    Sin JavaScript se ven las cuatro, una debajo de la otra. Con un enlace que no existe ($vendedor null), se explica cómo
    pedir el suyo. Estilos en public/css/vendedor.css.
--}}
@extends('publico.layout')

@use('App\Services\CobroDomicilio')
@use('App\Services\EnlaceVendedor')
@use('App\Services\PaqueteDelVendedor')
@use('App\Services\ResumenDelMes')

@php
    // La página de ejemplo para grabar videos (App\Services\SimuladorVendedora): sin instalarla ni los avisos al celular
    $simulado ??= false;
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));

    if ($vendedor) {
        // La lista de «Mis paquetes»: la de siempre o, si eligió un mes anterior, la de ese mes. Las cuentas de arriba y
        // el número de la pestaña siguen siendo las de ahora ($paquetes).
        $lista = $mesElegido ? $paquetesDelMes : $paquetes;
        $resumenLista = $mesElegido ? EnlaceVendedor::resumen($lista) : $resumen;
        $pendientes = $lista->whereNotIn('estado', ['entregado', 'devuelto'])->values();
        $entregados = $lista->where('estado', 'entregado')->values();
        // Los que se le devolvieron porque su cliente canceló (App\Services\DevolucionRemitente), aparte
        $devueltos = $lista->where('estado', 'devuelto')->values();
        $grupos = array_filter([
            'por-entregar' => ['titulo' => 'Por entregar', 'paquetes' => $pendientes],
            'entregados' => ['titulo' => 'Entregados', 'paquetes' => $entregados],
            'devueltos' => ['titulo' => 'Se los devolvimos', 'paquetes' => $devueltos],
        ], fn ($grupo) => $grupo['paquetes']->isNotEmpty());
        $consulta = rawurlencode('Hola, soy ' . $vendedor->nombre . '. Consulto por mis paquetes.');
        $cuentas = [
            ['numero' => $resumen['oficina'], 'texto' => 'en la oficina'],
            ['numero' => $resumen['domicilio'], 'texto' => 'a domicilio'],
            ['numero' => $resumen['entregados'], 'texto' => $resumen['entregados'] === 1 ? 'entregado' : 'entregados'],
        ];

        if ($resumen['camino'] > 0) {
            array_unshift($cuentas, ['numero' => $resumen['camino'], 'texto' => 'en camino']);
        }

        $porAtender = fn ($p): bool => PaqueteDelVendedor::porAtender($p, $avisos[$p->getKey()] ?? null);
        // Los filtros de «Mis paquetes» (PaqueteDelVendedor::filtro), con las mismas cuentas de arriba (EnlaceVendedor::resumen)
        $filtros = [
            'todos' => ['texto' => 'Todos', 'numero' => $lista->count()],
            // Los que piden algo de ella (App\Services\PaqueteDelVendedor, 22 de diciembre)
            'atender' => ['texto' => 'Por atender', 'numero' => $lista->filter($porAtender)->count()],
            'oficina' => ['texto' => 'En la oficina', 'numero' => $resumenLista['oficina']],
            'domicilio' => ['texto' => 'A domicilio', 'numero' => $resumenLista['domicilio']],
            // Los que viajan a otra sucursal (App\Services\Traslados)
            'camino' => ['texto' => 'En camino a otra oficina', 'numero' => $resumenLista['camino']],
            'entregado' => ['texto' => 'Entregados', 'numero' => $resumenLista['entregados']],
            'devuelto' => ['texto' => 'Devueltos', 'numero' => $devueltos->count()],
        ];

        // Las pestañas. El número de «Mis paquetes» es lo que todavía no se entregó; el de «Pedidos», los anotados (el
        // guion lo pone al día al anotar o quitar uno); «Recojo» lleva un punto mientras haya uno por hacer.
        $hayRecojo = $recojo['pendiente'] !== null;
        $porEntregar = $paquetes->whereIn('estado', ['pendiente', \App\Models\Package::EN_CAMINO])->count();
        $pestanas = [
            'paquetes' => ['texto' => 'Mis paquetes', 'icono' => 'caja', 'numero' => $porEntregar, 'punto' => false,
                'ayuda' => $porEntregar > 0 ? ($porEntregar === 1 ? '1 por entregar' : $porEntregar . ' por entregar') : null],
            'pedidos' => ['texto' => 'Pedidos', 'icono' => 'lista', 'numero' => $pedidos->count(), 'punto' => false,
                'ayuda' => null],
            'recojo' => ['texto' => 'Recojo', 'icono' => 'camion', 'numero' => null, 'punto' => $hayRecojo,
                'ayuda' => $hayRecojo ? 'Tiene un recojo pedido' : null],
            'mes' => ['texto' => 'Mi mes', 'icono' => 'grafico', 'numero' => null, 'punto' => false, 'ayuda' => null],
        ];
    }

@endphp

@section('titulo', $vendedor ? 'Paquetes de ' . $vendedor->nombre . ' | Encarbox' : 'Enlace no encontrado | Encarbox')
@section('descripcion', 'Los paquetes que un vendedor dejó en Encarbox y cómo va cada uno.')

{{-- Una página privada: arriba solo el logo y WhatsApp, y abajo un pie corto (publico/layout.blade.php) --}}
@section('privada', '1')
{{-- Para grabar, con los adornos de Navidad en su fecha, como la de verdad (22 de diciembre, a pedido de Franz). Sin ellos,
     para un video que sirva todo el año: ?sin-fiesta --}}
@if ($simulado && request()->has('sin-fiesta'))
    @section('sin_fiesta', '1')
@endif
@if ($vendedor)
    @section('whatsapp_texto', 'Hola, soy ' . $vendedor->nombre . '. Consulto por mis paquetes.')
    {{-- Su logo en la pestaña y al agregarla a la pantalla de inicio del iPhone (App\Services\LogoVendedor) --}}
    @if (\App\Services\LogoVendedor::tiene($vendedor))
        @section('icono', \App\Services\LogoVendedor::url($vendedor, 'icono-192'))
        @section('icono_apple', \App\Services\LogoVendedor::url($vendedor, 'icono-180'))
    @endif
@endif

@push('cabeza')
    <meta name="robots" content="noindex, nofollow">
    <link rel="stylesheet" href="{{ $v('css/vendedor.css') }}">
@endpush

@if ($vendedor)
    @push('cabeza')
        <link rel="stylesheet" href="{{ $v('css/celular-pais.css') }}">
        {{-- Su página como una app en el celular (27 de noviembre): el manifiesto, que abre en su enlace, y su nombre debajo del ícono --}}
        <link rel="manifest" href="{{ $simulado ? route('simulador.vendedora.manifiesto') : route('vendedor.manifiesto', ['enlace' => $vendedor->enlace]) }}">
        <meta name="apple-mobile-web-app-title" content="{{ EnlaceVendedor::nombreDeLaApp($vendedor)['corto'] }}">
        <script>
            // Android avisa cuando su página se puede instalar: se guarda para el aviso de arriba (js/vendedor-instalar.js).
            // Solo en un celular: en la computadora, Chrome la ofrece a su modo
            window.addEventListener('beforeinstallprompt', function (evento) {
                if (!/Android|Mobile/i.test(navigator.userAgent)) return;
                evento.preventDefault();
                window.ebInstalarVendedor = evento;
                window.dispatchEvent(new Event('eb-instalable'));
            });
        </script>
    @endpush
    {{-- La campanita de los avisos en su celular (parciales/avisos-vendedor.blade.php): escondida hasta que el guion
         sabe que el navegador puede recibirlos. En la demo no: varias personas abren la página del mismo vendedor --}}
    @unless (\App\Support\Demo::activo() || $simulado)
        @push('cabecera_privada')
            <button type="button" class="cabecera__avisos" data-avisos-boton hidden aria-haspopup="dialog" aria-label="Avisos en este celular">
                @include('publico.parciales.icono', ['nombre' => 'campana'])
                <span class="cabecera__avisos-punto" aria-hidden="true"></span>
            </button>
        @endpush
        @push('guiones')
            <script>window.EncarboxAvisosVendedor = @json(\App\Services\Avisos\AvisosVendedor::paraLaPagina($vendedor));</script>
            <script src="{{ $v('js/vendedor-avisos.js') }}" defer></script>
        @endpush
    @endunless
    @push('guiones')
        @if ($simulado)
            <script src="{{ $v('js/simulador-vendedora.js') }}" data-base="{{ route('simulador.vendedora', [], false) }}"></script>
        @endif
        <script src="{{ $v('js/celular-pais.js') }}" defer></script>
        <script src="{{ $v('js/pedidos-vendedor.js') }}" defer></script>
        <script src="{{ $v('js/recojo-vendedor.js') }}" defer></script>
        <script src="{{ $v('js/vendedor-pagina.js') }}" defer></script>
        <script src="{{ $v('js/vendedor-paquete.js') }}" defer></script>
        <script src="{{ $v('js/vendedor-clientes.js') }}" defer></script>
        <script src="{{ $v('js/vendedor-instalar.js') }}" defer></script>
    @endpush
@endif

@section('contenido')
@if (! $vendedor)
    <section class="cabeza ven-cabeza">
        <div class="contenedor">
            <h1>Este enlace no funciona</h1>
            <p>Puede que lo hayamos cambiado, o que no se haya copiado completo. Escríbanos por WhatsApp desde el celular con el que nos deja sus paquetes y le enviamos el suyo al momento.</p>
            <div class="acciones">
                {{-- Al WhatsApp del sistema, que le contesta solo con su enlace (21 de diciembre: EnlaceVendedor::pidioSuEnlace) --}}
                <a class="boton" href="{{ EnlaceVendedor::urlPedirEnlace() }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    Pedir mi enlace
                </a>
            </div>
        </div>
    </section>
@else
    {{-- «Tenga su página a mano»: instalarla como una app, solo en el celular (escondido hasta que se puede) --}}
    @unless ($simulado)
        @include('publico.parciales.instalar-vendedor')
    @endunless
    {{-- «¿Le avisamos en este celular?» y la ventana de la campanita: los avisos de su página en su celular --}}
    @unless (\App\Support\Demo::activo() || $simulado)
        @include('publico.parciales.avisos-vendedor')
    @endunless

    {{-- Arriba, corto: quién es y sus tres cuentas --}}
    <section class="cabeza ven-cabeza">
        <div class="contenedor ven-cabeza__fila">
            <div class="ven-cabeza__quien">
                {{-- Su logo, que él mismo pone o cambia aquí (parciales/logo-vendedor.blade.php) --}}
                @include('publico.parciales.logo-vendedor')
                <div>
                    <p class="ven-cabeza__antes">Su página en Encarbox</p>
                    <h1>{{ $vendedor->nombre }}</h1>
                </div>
            </div>

            <dl class="ven-cuentas">
                @foreach ($cuentas as $cuenta)
                    <div class="ven-cuenta">
                        <dt>{{ $cuenta['texto'] }}</dt>
                        <dd>{{ $cuenta['numero'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </section>

    {{--
        Las pestañas (27 de noviembre, a pedido de Franz: la página era larga). Se ve una parte a la vez; en el celular
        van en una barra fija abajo, como una app, y en la computadora, arriba. Son enlaces a cada parte: sin JavaScript
        se ven todas, una debajo de la otra, y el enlace lleva a cada una (public/js/vendedor-pagina.js).
    --}}
    <nav class="ven-pestanas" aria-label="Secciones de su página" data-pestanas>
        <div class="contenedor">
            <div class="ven-pestanas__fila" role="tablist">
                @foreach ($pestanas as $id => $pestana)
                    <a class="ven-pestana" href="#{{ $id }}" id="pestana-{{ $id }}" role="tab" aria-controls="{{ $id }}" data-pestana="{{ $id }}"
                        @if ($pestana['ayuda']) aria-describedby="pestana-{{ $id }}-ayuda" @endif>
                        @include('publico.parciales.icono', ['nombre' => $pestana['icono']])
                        <span class="ven-pestana__texto">{{ $pestana['texto'] }}</span>
                        @if ($pestana['numero'] !== null)
                            <span class="ven-pestana__numero" @if ($id === 'pedidos') data-cuantos-pedidos @endif @if ($pestana['numero'] === 0) hidden @endif>{{ $pestana['numero'] }}</span>
                        @endif
                        @if ($pestana['punto'])
                            <span class="ven-pestana__punto" aria-hidden="true"></span>
                        @endif
                        @if ($pestana['ayuda'])
                            <span class="solo-lectores" id="pestana-{{ $id }}-ayuda">{{ $pestana['ayuda'] }}</span>
                        @endif
                    </a>
                @endforeach
            </div>
        </div>
    </nav>

    {{-- El detalle de un paquete, al tocarlo --}}
    <dialog class="ven-avisos ven-paquete-ventana" data-paquete-ventana aria-label="Detalle del paquete">
        <button type="button" class="ven-avisos__cerrar" data-paquete-cerrar aria-label="Cerrar">&times;</button>
        <div data-paquete-contenido></div>
    </dialog>

    @if ($hayClientes)
        <dialog class="ven-avisos ven-clientes" data-clientes-ventana aria-labelledby="ven-clientes-titulo">
            <div class="ven-avisos__cabeza">
                <h2 class="ven-avisos__titulo" id="ven-clientes-titulo">Mis clientes</h2>
                <button type="button" class="ven-avisos__cerrar" data-clientes-cerrar aria-label="Cerrar">&times;</button>
            </div>
            <label class="ven-buscar">
                @include('publico.parciales.icono', ['nombre' => 'buscar'])
                <span class="solo-lectores">Buscar un cliente</span>
                <input type="search" placeholder="Nombre o celular" autocomplete="off" enterkeyhint="search" data-clientes-buscar>
            </label>
            <p class="ven-avisos__nota" data-clientes-mensaje role="status" hidden></p>
            <ul class="ven-clientes__lista" data-clientes-lista></ul>
        </dialog>
    @endif

    <div class="ven-paneles" data-paneles>
        {{-- Mis paquetes: con filtros y un buscador; sin JavaScript, las dos listas enteras --}}
        <section class="seccion ven-cuerpo ven-panel" id="paquetes" role="tabpanel" aria-labelledby="pestana-paquetes" data-seccion="paquetes">
            <div class="contenedor">
                <h2 class="ven-subtitulo ven-panel__titulo">Mis paquetes</h2>

                @if ($mesElegido)
                    <div class="ven-mes-elegido">
                        <p class="ven-mes-elegido__titulo">Lo que nos dejó en {{ $mesesAnteriores[$mesElegido->format('Y-m')] }}</p>
                        <a class="ven-mes-elegido__volver" href="{{ route('vendedor', $vendedor->enlace) }}#paquetes">Volver a los recientes</a>
                    </div>
                @endif

                @if (count($mesesAnteriores) > 0)
                    <div class="ven-filtros solo-js" data-filtros>
                        @if ($lista->isNotEmpty())
                            <div class="ven-chips" role="group" aria-label="Mostrar" data-chips>
                                @foreach ($filtros as $clave => $filtro)
                                    <button type="button" class="ven-chip" data-filtro="{{ $clave }}" aria-pressed="{{ $clave === 'todos' ? 'true' : 'false' }}"
                                        @if ($clave !== 'todos' && $filtro['numero'] === 0) hidden @endif>
                                        {{ $filtro['texto'] }} <span class="ven-chip__numero">{{ $filtro['numero'] }}</span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        {{-- Busca en todos sus paquetes, de cualquier mes (22 de diciembre). Lo hace el sistema
                             (VendedorController::buscar): el celular de sus clientes no va en la página --}}
                        <label class="ven-buscar">
                            @include('publico.parciales.icono', ['nombre' => 'buscar'])
                            <span class="solo-lectores">Buscar en todos sus paquetes</span>
                            <input type="search" placeholder="Nombre, número, celular o qué es" autocomplete="off" enterkeyhint="search" maxlength="{{ PaqueteDelVendedor::LARGO_BUSQUEDA }}"
                                data-buscar="{{ route('vendedor.buscar', $vendedor->enlace) }}">
                        </label>
                    </div>
                @endif

                <div data-resultados hidden></div>

                <div data-recientes>
                @if ($lista->isEmpty())
                    <div class="ven-vacio">
                        @if ($mesElegido)
                            <p>No nos dejó paquetes ese mes.</p>
                        @else
                            <p>No nos dejó paquetes en los últimos {{ EnlaceVendedor::DIAS }} días. Cuando nos deje uno, aparece aquí.</p>
                        @endif
                    </div>
                @else
                    @foreach ($grupos as $clave => $grupo)
                        <div class="ven-grupo" data-grupo="{{ $clave }}">
                            <h3 class="ven-grupo__titulo">{{ $grupo['titulo'] }} <span>{{ $grupo['paquetes']->count() }}</span></h3>

                            <ol class="ven-lista">
                                @foreach ($grupo['paquetes'] as $paquete)
                                    @include('publico.parciales.tarjeta-paquete-vendedor')
                                @endforeach
                            </ol>
                        </div>
                    @endforeach

                    <p class="ven-sin-resultados" data-sin-resultados hidden>Ningún paquete coincide. Pruebe con otro nombre o número.</p>

                    @if ($mesElegido && $lista->count() >= EnlaceVendedor::MAXIMO_MES)
                        <p class="ven-nota">Se muestran sus {{ EnlaceVendedor::MAXIMO_MES }} paquetes más nuevos de ese mes.</p>
                    @elseif (! $mesElegido && $lista->count() >= EnlaceVendedor::MAXIMO)
                        <p class="ven-nota">Se muestran sus {{ EnlaceVendedor::MAXIMO }} paquetes más nuevos.</p>
                    @endif
                @endif

                {{--
                    Ver meses anteriores (21 de diciembre, a pedido de Franz): pasados los 30 días, lo entregado ya no está en
                    la lista. Un formulario común (GET, ?mes=2026-10), que anda también sin JavaScript; vuelve a «Mis paquetes».
                --}}
                @if (count($mesesAnteriores) > 0)
                    <form class="ven-anteriores" method="get" action="{{ route('vendedor', $vendedor->enlace) }}#paquetes">
                        <label class="ven-anteriores__etiqueta" for="ven-mes">Ver meses anteriores</label>
                        <div class="ven-anteriores__fila">
                            <select id="ven-mes" name="mes" class="ven-anteriores__select">
                                @foreach ($mesesAnteriores as $valor => $nombre)
                                    <option value="{{ $valor }}" @selected($mesElegido && $mesElegido->format('Y-m') === $valor)>{{ \Illuminate\Support\Str::ucfirst($nombre) }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="ven-anteriores__boton">Ver</button>
                        </div>
                    </form>
                @endif

                </div>

                {{-- Su reseña en Google, cuando ya le entregamos algo (parciales/resena-google.blade.php) --}}
                @if ($paquetes->contains('estado', 'entregado'))
                    @include('publico.parciales.resena-google', [
                        'id' => 'vendedor',
                        'titulo' => '¿Le gusta nuestro servicio?',
                        'texto' => 'Su reseña en Google ayuda a que más tiendas nos encuentren. Toma un minuto.',
                    ])
                @endif
            </div>
        </section>

        {{--
            Los pedidos que anota antes de traerlos (App\Services\PedidosVendedor, 27 de noviembre): uno por uno, pegando una
            lista o subiendo un Excel. Lo mueve public/js/pedidos-vendedor.js sin recargar la página; sin JavaScript, cada
            formulario igual guarda y la página vuelve con lo que pasó.
        --}}
        @php
            $enlace = $vendedor->enlace;
            $errPedidos = $errors->getBag('pedidos');
            $avisoPedidos = session('pedidos_aviso');
            $listaPedidos = $pedidos->map(fn ($p) => \App\Services\PedidosVendedor::paraLaPagina($p));
        @endphp
        <section class="seccion ven-pedidos ven-panel" id="pedidos" role="tabpanel" aria-labelledby="pestana-pedidos" data-seccion="pedidos" data-pedidos
            data-token="{{ csrf_token() }}"
            data-base="{{ route('vendedor.pedidos.agregar', ['enlace' => $enlace]) }}"
            data-maximo="{{ \App\Services\PedidosVendedor::MAXIMO }}">
            <div class="contenedor">
                <div class="ven-pedidos__cabeza">
                    <h2 class="ven-subtitulo">Pedidos por traer <span data-cuantos>{{ $listaPedidos->count() }}</span></h2>
                    <p>Anote aquí los pedidos que nos va a traer: el nombre de su cliente, su celular y qué es. Cuando los deje en la oficina ya están escritos, y se registran más rápido y sin errores.</p>
                </div>

                <div class="ven-ped-formas" role="tablist" aria-label="Cómo anotarlos">
                    <button type="button" role="tab" id="ped-tab-uno" aria-controls="ped-uno" aria-selected="true" class="ven-ped-forma" data-forma="uno">Uno por uno</button>
                    <button type="button" role="tab" id="ped-tab-lista" aria-controls="ped-lista" aria-selected="false" tabindex="-1" class="ven-ped-forma" data-forma="lista">Pegar una lista</button>
                    <button type="button" role="tab" id="ped-tab-excel" aria-controls="ped-excel" aria-selected="false" tabindex="-1" class="ven-ped-forma" data-forma="excel">Subir Excel</button>
                </div>

                <div class="ven-ped-panel">
                    {{-- Uno por uno: Enter en el último campo lo agrega y el cursor vuelve al nombre --}}
                    <form id="ped-uno" role="tabpanel" aria-labelledby="ped-tab-uno" class="ven-ped-uno" method="post"
                        action="{{ route('vendedor.pedidos.agregar', ['enlace' => $enlace]) }}" novalidate data-panel="uno">
                        @csrf
                        {{-- A quienes ya les envió (App\Services\ClientesDelVendedor): llena el nombre y el celular. Los celulares
                             no van en la página: se piden al tocarlo (public/js/vendedor-clientes.js) --}}
                        @if ($hayClientes)
                            <button type="button" class="ven-ped-clientes solo-js" data-elegir-cliente="{{ route('vendedor.pedidos.clientes', ['enlace' => $enlace]) }}" aria-haspopup="dialog">
                                @include('publico.parciales.icono', ['nombre' => 'lista'])
                                Elegir de mis clientes
                            </button>
                        @endif
                        <div class="ven-ped-campo">
                            <label for="ped-nombre">Nombre del destinatario</label>
                            <input id="ped-nombre" name="nombre" type="text" maxlength="120" autocomplete="off" autocapitalize="words" enterkeyhint="next"
                                value="{{ old('nombre') }}" placeholder="María Fernández" aria-describedby="ped-error-nombre">
                            <p class="ven-ped-error" id="ped-error-nombre" data-error="nombre">{{ $errPedidos->first('nombre') }}</p>
                        </div>
                        <div class="ven-ped-campo ven-ped-campo--celular">
                            <label for="ped-celular">Celular</label>
                            {{-- Con el país a la izquierda (public/js/celular-pais.js): Bolivia si va sin código --}}
                            <span class="eb-celular" data-celular-grupo>
                                {!! \App\Support\Telefono::botonPais(old('celular')) !!}
                                <input id="ped-celular" name="celular" type="tel" inputmode="tel" maxlength="20" autocomplete="off" enterkeyhint="next" data-celular
                                    value="{{ old('celular') }}" placeholder="8 dígitos" aria-describedby="ped-error-celular">
                            </span>
                            <p class="ven-ped-error" id="ped-error-celular" data-error="celular">{{ $errPedidos->first('celular') }}</p>
                        </div>
                        <div class="ven-ped-campo">
                            <label for="ped-que">Qué es</label>
                            <input id="ped-que" name="que_es" type="text" maxlength="120" autocomplete="off" enterkeyhint="done"
                                value="{{ old('que_es') }}" placeholder="Caja de zapatos" aria-describedby="ped-error-que">
                            <p class="ven-ped-error" id="ped-error-que" data-error="que_es">{{ $errPedidos->first('que_es') }}</p>
                        </div>
                        <button type="submit" class="boton ven-ped-agregar">Agregar</button>
                    </form>

                    {{-- Pegar una lista: lo que no se pudo anotar se queda en el cuadro, con lo que le falta --}}
                    <form id="ped-lista" role="tabpanel" aria-labelledby="ped-tab-lista" class="ven-ped-lista-form" method="post"
                        action="{{ route('vendedor.pedidos.lista', ['enlace' => $enlace]) }}" hidden data-panel="lista">
                        @csrf
                        <label for="ped-texto">Pegue su lista: un pedido por renglón, con el nombre, el celular y qué es.</label>
                        <textarea id="ped-texto" name="texto" rows="7" spellcheck="false"
                            placeholder="María Fernández, 7890 1234, Caja de zapatos&#10;Juan Pérez - 6543 2109 - Polera talla M">{{ old('texto') }}</textarea>
                        <p class="ven-ped-ayuda">Puede copiarla de Excel o de WhatsApp, como la tenga: también sirven el nombre, el celular y qué es en renglones seguidos.</p>
                        <div class="ven-ped-fila">
                            <button type="submit" class="boton">Agregar estos pedidos</button>
                            <span class="ven-ped-contador" data-contador aria-live="polite"></span>
                        </div>
                    </form>

                    {{-- Subir Excel: con la plantilla o con su propio Excel (una columna para cada dato) --}}
                    <form id="ped-excel" role="tabpanel" aria-labelledby="ped-tab-excel" class="ven-ped-excel" method="post"
                        action="{{ route('vendedor.pedidos.excel', ['enlace' => $enlace]) }}" enctype="multipart/form-data" hidden data-panel="excel">
                        @csrf
                        <ol class="ven-ped-pasos">
                            <li><a href="{{ route('vendedor.pedidos.plantilla', ['enlace' => $enlace]) }}" download>Descargue la plantilla</a>, o use su propio Excel con una columna para el nombre, otra para el celular y otra para qué es.</li>
                            <li>Anote un pedido por fila.</li>
                            <li>Súbalo aquí. Puede subir hasta {{ \App\Services\PedidosVendedor::FILAS_EXCEL }} pedidos.</li>
                        </ol>
                        <div class="ven-ped-fila">
                            <label class="ven-ped-archivo">
                                <input type="file" name="archivo" accept=".xlsx,.xls,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,text/csv" data-archivo>
                                <span data-archivo-nombre>Elegir el archivo</span>
                            </label>
                            <button type="submit" class="boton" data-subir>Subir Excel</button>
                        </div>
                    </form>

                    <p class="ven-ped-error ven-ped-error--general" data-error="general" role="alert">{{ $errPedidos->first('general') }}</p>
                    <div class="ven-ped-resultado" data-resultado aria-live="polite" @if (! $avisoPedidos) hidden @endif>{{ $avisoPedidos }}</div>
                </div>

                <ol class="ven-ped-lista" data-lista aria-label="Pedidos por traer">
                    @foreach ($listaPedidos as $pedido)
                        @include('publico.parciales.pedido-vendedor', ['pedido' => $pedido, 'enlace' => $enlace])
                    @endforeach
                </ol>
                <template data-plantilla>
                    @include('publico.parciales.pedido-vendedor', ['pedido' => null, 'enlace' => $enlace])
                </template>

                <p class="ven-ped-vacio" data-vacio @if ($listaPedidos->isNotEmpty()) hidden @endif>Todavía no anotó pedidos. Los que anote aparecen aquí.</p>

                <div class="ven-ped-pie">
                    <p>Al traerlos, dígale al personal que ya los anotó: los encuentra por su celular. Lo que no nos traiga en {{ \App\Services\PedidosVendedor::DIAS }} días se borra solo.</p>
                    <form method="post" action="{{ route('vendedor.pedidos.quitar-todos', ['enlace' => $enlace]) }}" data-quitar-todos @if ($listaPedidos->isEmpty()) hidden @endif>
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="ven-ped__boton ven-ped__boton--quitar">Quitar todos</button>
                    </form>
                </div>
            </div>
        </section>

        {{-- Pedir que pasen por sus pedidos (App\Services\PedirRecojo, 27 de noviembre) --}}
        @include('publico.parciales.recojo-vendedor', ['pedidosAnotados' => $listaPedidos->count()])

        {{-- Mi mes: lo que nos dejó este mes y el anterior, y cómo va (App\Services\ResumenDelMes) --}}
        <section class="seccion ven-meses ven-panel" id="mes" role="tabpanel" aria-labelledby="pestana-mes" data-seccion="mes">
            <div class="contenedor">
                @if ($meses !== [])
                <h2 class="ven-subtitulo">Resumen por mes</h2>
                <p class="ven-meses__nota">Los paquetes que nos dejó cada mes y cómo van ahora.</p>

                <div class="ven-meses__fila">
                    @foreach ($meses as $mes)
                        <article class="ven-mes">
                            <h3 class="ven-mes__titulo">{{ ResumenDelMes::etiqueta($mes['mes']) }}</h3>

                            @if ($mes['dejados'] === 0)
                                <p class="ven-mes__vacio">Todavía no nos dejó paquetes este mes.</p>
                            @else
                                <dl class="ven-mes__datos">
                                    <div class="ven-mes__dato">
                                        <dt>Paquetes que nos dejó</dt>
                                        <dd>{{ $mes['dejados'] }}</dd>
                                    </div>

                                    @if ($mes['entregados'] > 0)
                                        <div class="ven-mes__dato">
                                            <dt>Entregados</dt>
                                            <dd>
                                                {{ $mes['entregados'] }}
                                                <small>
                                                    @if ($mes['en_oficina'] > 0 && $mes['a_domicilio'] > 0)
                                                        {{ $mes['en_oficina'] }} en la oficina y {{ $mes['a_domicilio'] }} a domicilio
                                                    @elseif ($mes['a_domicilio'] > 0)
                                                        a domicilio
                                                    @else
                                                        en la oficina
                                                    @endif
                                                </small>
                                            </dd>
                                        </div>
                                    @endif

                                    @if ($mes['por_entregar'] > 0)
                                        <div class="ven-mes__dato">
                                            <dt>Por entregar</dt>
                                            <dd>{{ $mes['por_entregar'] }}</dd>
                                        </div>
                                    @endif

                                    @if ($mes['vencidos'] > 0)
                                        <div class="ven-mes__dato">
                                            <dt>Pasaron el plazo de custodia</dt>
                                            <dd>{{ $mes['vencidos'] }}</dd>
                                        </div>
                                    @endif

                                    @if (($mes['devueltos'] ?? 0) > 0)
                                        <div class="ven-mes__dato">
                                            <dt>Se los devolvimos</dt>
                                            <dd>{{ $mes['devueltos'] }}</dd>
                                        </div>
                                    @endif

                                    @if ($mes['pagado'] > 0)
                                        <div class="ven-mes__dato">
                                            <dt>Almacenaje que pagó al dejarlos</dt>
                                            <dd>
                                                {{ CobroDomicilio::bs($mes['pagado']) }}
                                                <small>{{ $mes['pagados'] === 1 ? '1 paquete' : $mes['pagados'] . ' paquetes' }}</small>
                                            </dd>
                                        </div>
                                    @endif
                                </dl>
                            @endif
                        </article>
                    @endforeach
                </div>
                @else
                    <h2 class="ven-subtitulo ven-panel__titulo">Mi mes</h2>
                    <p class="ven-meses__nota">Cuando nos deje paquetes, aquí verá cuántos nos dejó cada mes y cómo van.</p>
                @endif
            </div>
        </section>
    </div>

    {{-- Abajo de todo, corto: a quién escribirle y que el enlace es solo suyo --}}
    <section class="ven-dudas">
        <div class="contenedor ven-dudas__fila">
            <p><strong>¿Alguna duda?</strong> Escríbanos por WhatsApp. Este enlace es solo para usted: si cree que alguien más lo tiene, avísenos y le damos uno nuevo.</p>
            <div class="ven-dudas__acciones">
                @foreach ($s['telefonos'] as $tel)
                    <a class="boton boton--oscuro boton--chico" href="https://wa.me/591{{ $tel }}?text={{ $consulta }}" target="_blank" rel="noopener">
                        @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                        {{ $tel }}
                    </a>
                @endforeach
            </div>
        </div>
    </section>
@endif
@endsection
