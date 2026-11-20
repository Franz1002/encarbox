{{--
    La página privada de un vendedor (VendedorController, App\Services\EnlaceVendedor): sus paquetes de los últimos
    30 días con el número, el destinatario, el estado y la fecha, sin montos ni celulares. Abajo, su resumen por mes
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
