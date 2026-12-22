{{--
    El logo del vendedor, arriba de su página (2 de diciembre: App\Services\LogoVendedor). Es también el botón para
    ponerlo, cambiarlo o quitarlo: abre un recuadro en el lugar (un <details>, sin JavaScript). Lo mismo va en el ícono
    de su app. Sin logo, un círculo que invita a ponerlo.
--}}
@php
    // El de ejemplo, en el simulador para grabar (App\Services\SimuladorVendedora)
    $logoDeEjemplo ??= null;
    $tieneLogo = $logoDeEjemplo !== null || \App\Services\LogoVendedor::tiene($vendedor);
    $errorLogo = $errors->logo->first('logo');
    $avisoLogo = session('logo_aviso');
@endphp
<details class="ven-logo" @if ($errorLogo) open @endif>
    <summary class="ven-logo__boton" aria-label="{{ $tieneLogo ? 'Cambiar su logo' : 'Poner su logo' }}">
        @if ($tieneLogo)
            <img class="ven-logo__imagen" src="{{ $logoDeEjemplo ?? \App\Services\LogoVendedor::url($vendedor, 'icono-192') }}" alt="Logo de {{ $vendedor->nombre }}" width="72" height="72">
        @else
            <span class="ven-logo__vacio" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="5" width="17" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m20.5 16-4.5-4.5L7 19"/></svg>
                <span>Su logo</span>
            </span>
        @endif
        <span class="ven-logo__lapiz" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20h4L19 9l-4-4L4 16z"/></svg>
        </span>
    </summary>

    <div class="ven-logo__panel">
        <p class="ven-logo__titulo">{{ $tieneLogo ? 'Su logo' : 'Ponga el logo de su tienda' }}</p>
        <p class="ven-logo__ayuda">Va aquí arriba y en el ícono de su página en el celular. Una imagen PNG o JPG de hasta {{ \App\Services\LogoVendedor::MAX_MB }} MB: mejor cuadrada, con fondo blanco o transparente.</p>

        <form method="post" action="{{ route('vendedor.logo', ['enlace' => $vendedor->enlace]) }}" enctype="multipart/form-data" class="ven-logo__form">
            @csrf
            <label class="solo-lectores" for="logo-archivo">La imagen de su logo</label>
            <input id="logo-archivo" class="ven-logo__archivo" type="file" name="logo" accept="image/png,image/jpeg,image/webp" required
                @if ($errorLogo) aria-invalid="true" aria-describedby="logo-error" @endif>
            @if ($errorLogo)
                <p class="ven-logo__error" id="logo-error">{{ $errorLogo }}</p>
            @endif
            <button type="submit" class="boton boton--chico">{{ $tieneLogo ? 'Cambiar mi logo' : 'Guardar mi logo' }}</button>
        </form>

        @if ($tieneLogo)
            <form method="post" action="{{ route('vendedor.logo.quitar', ['enlace' => $vendedor->enlace]) }}" class="ven-logo__quitar">
                @csrf
                <button type="submit">Quitar mi logo</button>
            </form>
        @endif
    </div>
</details>
@if ($avisoLogo)
    <p class="ven-logo__aviso" role="status">{{ $avisoLogo }}</p>
@endif
