{{--
    La página privada de un vendedor (VendedorController, App\Services\EnlaceVendedor): sus paquetes de los últimos
    30 días con el número, el destinatario, el estado y la fecha, sin montos ni celulares. Arriba, sus pedidos por traer
    y, desde el 27 de noviembre, el recojo que pide desde aquí (parciales/recojo-vendedor.blade.php). Abajo, su resumen por mes
    (App\Services\ResumenDelMes): este mes y el anterior, con el único monto de la página, lo que pagó él al
    dejarlos. Con un enlace que no existe ($vendedor null), se explica cómo pedir el suyo. Estilos en
    public/css/vendedor.css.
--}}
@extends('publico.layout')

@use('App\Services\CobroDomicilio')
@use('App\Services\EnlaceVendedor')
@use('App\Services\ResumenDelMes')

@php
    $s = config('encarbox.sitio');
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    $pedirEnlace = rawurlencode('Hola, necesito el enlace para ver mis paquetes.');

    if ($vendedor) {
        $pendientes = $paquetes->where('estado', '!=', 'entregado')->values();
        $entregados = $paquetes->where('estado', 'entregado')->values();
        $grupos = array_filter([
            'Por entregar' => $pendientes,
            'Entregados' => $entregados,
        ], fn ($grupo) => $grupo->isNotEmpty());
        $consulta = rawurlencode('Hola, soy ' . $vendedor->nombre . '. Consulto por mis paquetes.');
        $cuentas = [
            ['numero' => $resumen['oficina'], 'texto' => 'en la oficina'],
            ['numero' => $resumen['domicilio'], 'texto' => 'a domicilio'],
            ['numero' => $resumen['entregados'], 'texto' => $resumen['entregados'] === 1 ? 'entregado' : 'entregados'],
        ];
    }

    $iconos = ['oficina' => 'caja', 'camino' => 'camion', 'entregado' => 'visto', 'aviso' => null];
@endphp

@section('titulo', $vendedor ? 'Paquetes de ' . $vendedor->nombre . ' | Encarbox' : 'Enlace no encontrado | Encarbox')
@section('descripcion', 'Los paquetes que un vendedor dejó en Encarbox y cómo va cada uno.')

@push('cabeza')
    <meta name="robots" content="noindex, nofollow">
    <link rel="stylesheet" href="{{ $v('css/vendedor.css') }}">
@endpush

@if ($vendedor)
    @push('cabeza')
        <link rel="stylesheet" href="{{ $v('css/celular-pais.css') }}">
    @endpush
    @push('guiones')
        <script src="{{ $v('js/celular-pais.js') }}" defer></script>
        <script src="{{ $v('js/pedidos-vendedor.js') }}" defer></script>
        <script src="{{ $v('js/recojo-vendedor.js') }}" defer></script>
    @endpush
@endif

@section('contenido')
@if (! $vendedor)
    <section class="cabeza ven-cabeza">
        <div class="contenedor">
            <h1>Este enlace no funciona</h1>
            <p>Puede que lo hayamos cambiado, o que no se haya copiado completo. Escríbanos por WhatsApp y le enviamos el suyo.</p>
            <div class="acciones">
                <a class="boton" href="https://wa.me/{{ $s['whatsapp'] }}?text={{ $pedirEnlace }}" target="_blank" rel="noopener">
                    @include('publico.parciales.icono', ['nombre' => 'whatsapp'])
                    Pedir mi enlace
                </a>
            </div>
        </div>
    </section>
@else
    <section class="cabeza ven-cabeza">
        <div class="contenedor">
            <h1>{{ $vendedor->nombre }}</h1>
            <p>Los paquetes que nos dejó en los últimos {{ EnlaceVendedor::DIAS }} días y cómo va cada uno. Cada vez que abre esta página, está al día.</p>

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
    <section class="seccion ven-pedidos" id="pedidos" data-pedidos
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

    <section class="seccion ven-cuerpo">
        <div class="contenedor">
            @forelse ($grupos as $titulo => $grupo)
                <h2 class="ven-subtitulo">{{ $titulo }} <span>{{ $grupo->count() }}</span></h2>

                <ol class="ven-lista">
                    @foreach ($grupo as $paquete)
                        @php [$estado, $detalle, $tono] = EnlaceVendedor::estado($paquete); @endphp
                        <li class="ven-paquete">
                            <div class="ven-paquete__quien">
                                <span class="ven-paquete__nombre">{{ $paquete->destinatario_nombre }}</span>
                                <span class="ven-paquete__codigo">{{ $paquete->codigo }}</span>
                            </div>
                            <div class="ven-paquete__estado">
                                <span class="ven-estado ven-estado--{{ $tono }}">
                                    @if ($iconos[$tono])
                                        @include('publico.parciales.icono', ['nombre' => $iconos[$tono]])
                                    @else
                                        <span class="ven-estado__signo" aria-hidden="true">!</span>
                                    @endif
                                    {{ $estado }}
                                </span>
                                <span class="ven-paquete__detalle">{{ $detalle }}</span>
                            </div>
                            <p class="ven-paquete__fecha">Recibido el {{ EnlaceVendedor::fecha($paquete->created_at) }}</p>
                        </li>
                    @endforeach
                </ol>
            @empty
                <div class="ven-vacio">
                    <h2 class="ven-subtitulo">Todavía no hay paquetes</h2>
                    <p>No nos dejó paquetes en los últimos {{ EnlaceVendedor::DIAS }} días. Cuando nos deje uno, aparece aquí.</p>
                </div>
            @endforelse

            @if ($paquetes->count() >= EnlaceVendedor::MAXIMO)
                <p class="ven-nota">Se muestran sus {{ EnlaceVendedor::MAXIMO }} paquetes más nuevos.</p>
            @endif
        </div>
    </section>

    @if ($meses !== [])
        <section class="seccion ven-meses">
            <div class="contenedor">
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
            </div>
        </section>
    @endif

    <section class="seccion seccion--papel ven-dudas">
        <div class="contenedor ven-dudas__fila">
            <div>
                <h2 class="ven-subtitulo">¿Alguna duda?</h2>
                <p>Escríbanos por WhatsApp. Este enlace es solo para usted: si cree que alguien más lo tiene, avísenos y le damos uno nuevo.</p>
            </div>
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
