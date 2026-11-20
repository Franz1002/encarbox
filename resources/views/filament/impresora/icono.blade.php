{{-- El ícono de la impresora de la oficina, arriba, al lado de la campana (desde el 20 de noviembre, a pedido de Franz):
     un punto verde (conectada), rojo (desconectada con la oficina abierta) o gris (desconectada con la oficina cerrada,
     que es lo normal de noche). Lleva a la página "Impresora". Lo pone PwaServiceProvider con lo de
     App\Services\Avisos\AvisosImpresora::paraElIcono(), y public/js/campana.js lo pone al día con cada pregunta de la
     campana. El punto, en public/css/campana.css. --}}
<x-filament::icon-button
    tag="a"
    :href="$url"
    color="gray"
    icon="heroicon-o-printer"
    icon-size="lg"
    :label="$icono['texto']"
    class="eb-impresora"
    :data-color="$icono['color']"
/>
