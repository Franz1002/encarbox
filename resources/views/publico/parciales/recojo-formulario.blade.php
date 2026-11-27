{{--
    El formulario de «Pedir un recojo» o de «Cambiar el día o los datos» (parciales/recojo-vendedor.blade.php). Los días
    los da App\Services\PedirRecojo::dias(): desde mañana, de lunes a sábado, hasta 7 días adelante. Dónde: la ubicación
    del GPS (public/js/recojo-vendedor.js la pone en lat y lng), el enlace de Google Maps o la dirección escrita.
--}}
@use('App\Services\PedirRecojo')

@php
    $pendiente = $recojo['pendiente'];
    $valor = fn (string $campo, mixed $antes) => old($campo, $antes);
    $fecha = (string) $valor('fecha', $modo === 'cambiar' ? $pendiente?->fecha?->toDateString() : array_key_first($diasRecojo));
    $franjaElegida = (string) $valor('franja', $modo === 'cambiar' ? (string) $pendiente?->franja : '');
    // Viene con sus pedidos anotados, si tiene: casi siempre son esos
    $paquetes = $valor('paquetes', $modo === 'cambiar' ? $pendiente?->paquetes : ($pedidosAnotados > 0 ? $pedidosAnotados : ''));
    $id = 'rec-' . $modo;
    $error = fn (string $campo): string => (string) $errRecojo->first($campo);
@endphp

<form class="ven-rec-form" method="post" action="{{ route('vendedor.recojo.pedir', ['enlace' => $vendedor->enlace]) }}" novalidate data-recojo-form>
    @csrf

    <fieldset class="ven-rec-grupo">
        <legend>¿Qué día pasamos?</legend>
        <div class="ven-rec-opciones">
            @foreach ($diasRecojo as $dia => $texto)
                <label class="ven-rec-opcion">
                    <input type="radio" name="fecha" value="{{ $dia }}" @checked($fecha === $dia)>
                    <span>{{ $texto }}</span>
                </label>
            @endforeach
        </div>
        <p class="ven-rec-ayuda">Desde mañana, de lunes a sábado.</p>
        <p class="ven-rec-error" role="alert">{{ $error('fecha') }}</p>
    </fieldset>

    <fieldset class="ven-rec-grupo">
        <legend>¿A qué hora?</legend>
        <div class="ven-rec-opciones">
            @foreach (PedirRecojo::FRANJAS as $clave => $texto)
                <label class="ven-rec-opcion">
                    <input type="radio" name="franja" value="{{ $clave }}" @checked($franjaElegida === (string) $clave)>
                    <span>{{ $texto }}</span>
                </label>
            @endforeach
        </div>
        <p class="ven-rec-error" role="alert">{{ $error('franja') }}</p>
    </fieldset>

    <div class="ven-rec-campo">
        <label for="{{ $id }}-paquetes">¿Cuántos paquetes son?</label>
        <input id="{{ $id }}-paquetes" name="paquetes" type="number" inputmode="numeric" min="1" max="{{ PedirRecojo::MAX_PAQUETES }}"
            value="{{ $paquetes }}" placeholder="12" @if ($error('paquetes') !== '') aria-invalid="true" @endif aria-describedby="{{ $id }}-paquetes-ayuda">
        <p class="ven-rec-ayuda" id="{{ $id }}-paquetes-ayuda">
            @if ($pedidosAnotados > 0)
                Tiene {{ $pedidosAnotados === 1 ? '1 pedido anotado' : $pedidosAnotados . ' pedidos anotados' }} en esta página.
            @endif
            Sin costo desde {{ (int) config('encarbox.sitio.recojo_gratis_desde', 10) }}.
        </p>
        <p class="ven-rec-error" role="alert">{{ $error('paquetes') }}</p>
    </div>

    <fieldset class="ven-rec-grupo">
        <legend>¿Dónde pasamos?</legend>
        @if ($vendedor->tieneUbicacion())
            <p class="ven-rec-ayuda">Ya tenemos guardada su ubicación. Cámbiela solo si esta vez es otro lugar.</p>
        @endif

        {{-- Con el GPS del celular: lo pone el guion; sin JavaScript no se ve --}}
        <div class="ven-rec-gps solo-js" data-recojo-gps-caja>
            <button type="button" class="boton boton--oscuro" data-recojo-gps>
                @include('publico.parciales.icono', ['nombre' => 'pin'])
                Usar mi ubicación actual
            </button>
            <p class="ven-rec-gps-estado" data-recojo-gps-estado aria-live="polite"></p>
        </div>
        <input type="hidden" name="lat" value="{{ old('lat') }}" data-recojo-lat>
        <input type="hidden" name="lng" value="{{ old('lng') }}" data-recojo-lng>

        <div class="ven-rec-campo">
            <label for="{{ $id }}-enlace">O pegue el enlace de Google Maps</label>
            <input id="{{ $id }}-enlace" name="enlace_mapa" type="text" inputmode="url" maxlength="2000" autocomplete="off"
                value="{{ old('enlace_mapa') }}" placeholder="https://www.google.com/maps/…" data-recojo-enlace
                @if ($error('enlace_mapa') !== '') aria-invalid="true" @endif>
            <p class="ven-rec-error" role="alert">{{ $error('enlace_mapa') }}</p>
        </div>

        <div class="ven-rec-campo">
            <label for="{{ $id }}-direccion">Dirección o referencia</label>
            <input id="{{ $id }}-direccion" name="direccion" type="text" maxlength="255" autocomplete="street-address"
                value="{{ $valor('direccion', $vendedor->direccion) }}" placeholder="Av. América casi Pando, tienda verde"
                @if ($error('direccion') !== '') aria-invalid="true" @endif>
            <p class="ven-rec-error" role="alert">{{ $error('direccion') }}</p>
        </div>
        <p class="ven-rec-error" role="alert">{{ $error('ubicacion') }}</p>
    </fieldset>

    <div class="ven-rec-campo">
        <label for="{{ $id }}-nota">Nota para quien va (opcional)</label>
        <input id="{{ $id }}-nota" name="nota" type="text" maxlength="200" autocomplete="off"
            value="{{ $valor('nota', $modo === 'cambiar' ? $pendiente?->nota : '') }}" placeholder="Por ejemplo: tocar el timbre de arriba"
            @if ($error('nota') !== '') aria-invalid="true" @endif>
        <p class="ven-rec-error" role="alert">{{ $error('nota') }}</p>
    </div>

    <button type="submit" class="boton ven-rec-enviar">{{ $modo === 'cambiar' ? 'Guardar los cambios' : 'Pedir el recojo' }}</button>
</form>
