{{--
    Una cuenta en la lista de Usuarios del celular. Los datos los arma UserResource::tarjeta(): aquí solo
    se acomodan, con el estilo de las tarjetas de Paquetes (public/css/app-movil.css, .eb-tj…).

    Va todo con <span>: la tarjeta entera es un enlace (al tocarla se edita la cuenta) y dentro de un
    enlace no van bloques. "Editar" y los tres puntos los pone la tabla, fuera de esta vista.
--}}
@php
    $t = $getState();
@endphp

<span class="eb-tj">
    <span class="eb-tj-cabecera">
        <span class="eb-tj-nombre">{{ $t['nombre'] }}</span>
        <x-filament::badge color="primary">{{ $t['rol'] }}</x-filament::badge>
    </span>

    <span class="eb-tj-celular eb-tj-corta">{{ $t['correo'] }}</span>

    @if (filled($t['celular'] ?? null))
        <span class="eb-tj-celular">{{ $t['celular'] }}</span>
    @else
        <span class="eb-tj-dato eb-tj-aviso">Falta su celular</span>
    @endif

    <span class="eb-tj-datos">
        <span class="eb-tj-dato">{{ $t['sucursal'] }}</span>
        @if ($t['activo'])
            <span class="eb-tj-dato">Cuenta activa</span>
        @else
            <span class="eb-tj-dato eb-tj-aviso">Cuenta desactivada</span>
        @endif
    </span>

    @if ($t['superusuario'])
        <span class="eb-tj-linea">
            <x-filament::icon icon="heroicon-m-shield-check" class="eb-tj-pin" />
            <span>Superusuario: solo él cambia su cuenta</span>
        </span>
    @endif

    @if (! empty($t['bloqueo']))
        <span class="eb-tj-linea eb-tj-aviso">
            <x-filament::icon icon="heroicon-m-lock-closed" class="eb-tj-pin" />
            <span>{{ $t['bloqueo'] }}</span>
        </span>
    @endif
</span>
