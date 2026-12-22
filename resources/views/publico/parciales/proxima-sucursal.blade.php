{{-- «Muy pronto, Encarbox en Quillacollo», en el inicio y en «Para vendedores» (App\Services\ProximaSucursal). Se apaga solo
     cuando la sucursal se activa en el panel --}}
@if ($proxima = \App\Services\ProximaSucursal::cual())
    <section class="proxima" aria-labelledby="proxima-titulo">
        <div class="contenedor proxima__fila">
            <div>
                <p class="proxima__antes">Muy pronto</p>
                <h2 id="proxima-titulo">Encarbox en {{ $proxima->nombre }}</h2>
                <p>¿Vendes por internet allá? Déjanos tu celular y te avisamos apenas abramos.</p>
            </div>
            <a class="boton boton--oscuro" href="{{ route('quillacollo') }}">Quiero que me avisen</a>
        </div>
    </section>
@endif
