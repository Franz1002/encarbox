{{--
    «Recojo de sus pedidos», en la página del vendedor (App\Services\PedirRecojo, 27 de noviembre, a pedido de Franz):
    lo pide desde aquí y queda como un recojo más, sin repartidor, hasta que la oficina elige quién va y se lo confirma
    por WhatsApp. Mientras nadie va, lo puede cambiar o cancelar; después, por WhatsApp. Son formularios comunes: la
    página vuelve aquí (#recojo) con lo que pasó. El guion (public/js/recojo-vendedor.js) solo toma la ubicación del GPS.
--}}
@use('App\Services\PedirRecojo')

@php
    $enlace = $vendedor->enlace;
    $errRecojo = $errors->getBag('recojo');
    $avisoRecojo = session('recojo_aviso');
    $pendiente = $recojo['pendiente'];
    $recogido = $recojo['recogido'];
    $gratisDesde = \App\Services\RecojoGratis::desde();
    $whatsapp = config('encarbox.sitio.whatsapp');
    $franja = $pendiente ? PedirRecojo::franja($pendiente->franja) : null;
    // De quien va, solo su primer nombre (como en el seguimiento de un paquete)
    $quien = $pendiente?->repartidor?->name ? strtok(trim($pendiente->repartidor->name), ' ') : null;
    $cambiarPorWhatsapp = $pendiente
        ? rawurlencode('Hola, soy ' . $vendedor->nombre . '. Quisiera cambiar mi recojo del ' . PedirRecojo::dia($pendiente) . '.')
        : null;
    // Volvió con algo que corregir: el formulario abierto, con lo que había escrito
    $abierto = $errRecojo->hasAny(['fecha', 'franja', 'paquetes', 'ubicacion', 'enlace_mapa', 'direccion', 'nota']);
@endphp

<section class="seccion ven-recojo ven-panel" id="recojo" role="tabpanel" aria-labelledby="pestana-recojo" data-seccion="recojo">
    <div class="contenedor">
        <h2 class="ven-subtitulo">Recojo de sus pedidos</h2>

        @if ($avisoRecojo)
            <p class="ven-rec-resultado" role="status">{{ $avisoRecojo }}</p>
        @endif
        @if ($errRecojo->has('general'))
            <p class="ven-rec-error ven-rec-error--general" role="alert">{{ $errRecojo->first('general') }}</p>
        @endif

        @if ($pendiente)
            <div class="ven-rec-estado @if ($pendiente->repartidor_id !== null) ven-rec-estado--confirmado @endif">
                @include('publico.parciales.icono', ['nombre' => 'camion'])
                <div>
                    @if ($pendiente->repartidor_id === null)
                        <p class="ven-rec-estado__titulo">Pidió un recojo para el {{ PedirRecojo::dia($pendiente) }}{{ $franja ? ', ' . $franja : '' }}</p>
                        <p>{{ PedirRecojo::cuantos($pendiente->paquetes) }}. Le escribiremos por WhatsApp para confirmarlo.</p>
                    @else
                        <p class="ven-rec-estado__titulo">Pasamos a recoger sus pedidos el {{ PedirRecojo::dia($pendiente) }}{{ $franja ? ', ' . $franja : '' }}</p>
                        <p>
                            {{ $quien ? 'Los recoge ' . $quien . '.' : '' }}
                            ¿Necesita cambiarlo?
                            <a href="https://wa.me/{{ $whatsapp }}?text={{ $cambiarPorWhatsapp }}" target="_blank" rel="noopener">Escríbanos por WhatsApp</a>.
                        </p>
                    @endif
                </div>
            </div>

            @if ($recojo['cambiar'])
                <div class="ven-rec-acciones">
                    <details class="ven-rec-desplegable" @if ($abierto) open @endif>
                        <summary class="boton boton--oscuro">Cambiar el día o los datos</summary>
                        @include('publico.parciales.recojo-formulario', ['modo' => 'cambiar'])
                    </details>

                    {{-- Antes de cancelar, un «¿Seguro?»: sin JavaScript, con un desplegable --}}
                    <details class="ven-rec-desplegable ven-rec-cancelar">
                        <summary class="ven-rec-enlace">Cancelar el recojo</summary>
                        <form method="post" action="{{ route('vendedor.recojo.cancelar', ['enlace' => $enlace]) }}" class="ven-rec-seguro">
                            @csrf
                            <p>¿Seguro? No pasaremos a recoger sus pedidos el {{ PedirRecojo::dia($pendiente) }}.</p>
                            <button type="submit" class="boton ven-rec-boton-peligro">Sí, cancelar el recojo</button>
                        </form>
                    </details>
                </div>
            @endif
        @else
            @if ($recogido)
                <p class="ven-rec-recogido">
                    @include('publico.parciales.icono', ['nombre' => 'visto'])
                    Recogimos sus pedidos el {{ $recogido->recogido_at->locale('es')->isoFormat('dddd D [de] MMMM') }} a las {{ $recogido->recogido_at->format('H:i') }}. ¡Gracias!
                </p>
            @endif

            <p class="ven-rec-intro">
                Pasamos por su casa o su tienda a recoger los pedidos que nos va a dejar. Es sin costo desde {{ $gratisDesde }} pedidos;
                con menos, le escribimos para coordinarlo.
                @if ($aclara = \App\Services\RecojoGratis::aclaracion())
                    <strong>{{ $aclara }}</strong>
                @endif
            </p>

            <details class="ven-rec-desplegable ven-rec-pedir" @if ($abierto) open @endif>
                <summary class="boton">Pedir un recojo</summary>
                @include('publico.parciales.recojo-formulario', ['modo' => 'pedir'])
            </details>
        @endif
    </div>
</section>
