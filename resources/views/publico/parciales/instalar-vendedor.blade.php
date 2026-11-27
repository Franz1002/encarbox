{{--
    «Tenga su página a mano», arriba de la página del vendedor (27 de noviembre, a pedido de Franz): su página como una app
    en el celular, con el cubo de Encarbox y su nombre debajo. Va escondido y lo muestra public/js/vendedor-instalar.js
    solo en un celular y solo si se puede: en Android, cuando el navegador ofrece instalarla (con «Instalar»); en
    iPhone, con el paso de Compartir. Ya instalada, o con «Ahora no» (30 días), no aparece. El mismo guion registra el
    service worker (public/sw-vendedor.js), que el navegador pide para instalarla, y avisa cuando la instala o la abre
    desde el ícono (data-app, VendedorController::app), para ver en Vendedores quién usa la app.
--}}
<section class="ven-instalar" data-instalar hidden aria-labelledby="ven-instalar-titulo"
    data-sw="{{ asset('sw-vendedor.js') }}" data-alcance="{{ url('/v') }}/"
    data-app="{{ route('vendedor.app', ['enlace' => $vendedor->enlace]) }}" data-token="{{ csrf_token() }}">
    <div class="contenedor ven-instalar__fila">
        <img class="ven-instalar__icono" src="{{ asset('img/pwa/icono-192.png') }}" alt="" width="44" height="44">
        <div class="ven-instalar__texto">
            <p class="ven-instalar__titulo" id="ven-instalar-titulo">Tenga su página a mano</p>
            <p data-instalar-android>Agréguela a su celular y ábrala con su ícono, como una app.</p>
            <p data-instalar-iphone hidden>Toque el botón Compartir del navegador y elija «Agregar a inicio».</p>
        </div>
        <div class="ven-instalar__acciones">
            <button type="button" class="boton boton--chico" data-instalar-si>Instalar</button>
            <button type="button" class="ven-instalar__no" data-instalar-no>Ahora no</button>
        </div>
    </div>
</section>
