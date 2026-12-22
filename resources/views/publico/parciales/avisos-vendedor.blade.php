{{--
    Los avisos en el celular del vendedor (App\Services\Avisos\AvisosVendedor, 27 de noviembre, a pedido de Franz): un
    aviso arriba de su página, «¿Le avisamos en este celular?», y la ventana de la campanita de la cabecera, donde los
    activa, elige cuáles quiere (a alguno le pueden molestar) o los quita. Todo va escondido: lo muestra
    public/js/vendedor-avisos.js solo si el navegador puede recibir avisos. La campanita va en la cabecera
    (@push('cabecera_privada'), en vendedor.blade.php). De «usted».
--}}
@use('App\Services\Avisos\AvisosVendedor')

<section class="ven-instalar ven-avisos-oferta" data-avisos-oferta hidden aria-labelledby="ven-avisos-oferta-titulo">
    <div class="contenedor ven-instalar__fila">
        <span class="ven-avisos-oferta__icono">@include('publico.parciales.icono', ['nombre' => 'campana'])</span>
        <div class="ven-instalar__texto">
            <p class="ven-instalar__titulo" id="ven-avisos-oferta-titulo" data-avisos-oferta-titulo>¿Le avisamos en este celular?</p>
            <p data-avisos-oferta-texto>Cuando recibimos sus paquetes, cuando entregamos uno y cuando confirmamos su recojo. Usted elige cuáles.</p>
        </div>
        <div class="ven-instalar__acciones">
            <button type="button" class="boton boton--chico" data-avisos-oferta-si>Activar avisos</button>
            <button type="button" class="ven-instalar__no" data-avisos-oferta-no>Ahora no</button>
        </div>
    </div>
</section>

<dialog class="ven-avisos" data-avisos-ventana aria-labelledby="ven-avisos-titulo">
    <div class="ven-avisos__cabeza">
        <h2 class="ven-avisos__titulo" id="ven-avisos-titulo" data-avisos-titulo>Avisos en este celular</h2>
        <button type="button" class="ven-avisos__cerrar" data-avisos-cerrar aria-label="Cerrar">&times;</button>
    </div>

    {{-- Sin activar: qué le llega y «Activar avisos» --}}
    <div data-avisos-estado="apagado" hidden>
        <p>Le avisamos aquí, aunque tenga su página cerrada:</p>
        <ul class="ven-avisos__lista">
            @foreach (AvisosVendedor::tipos() as $tipo)
                <li>{{ $tipo['titulo'] }}</li>
            @endforeach
        </ul>
        <p class="ven-avisos__nota">Después puede elegir cuáles quiere, aquí mismo.</p>
        <button type="button" class="boton ven-avisos__boton" data-avisos-activar>Activar avisos</button>
    </div>

    {{-- Activados: cuáles quiere, y quitarlos --}}
    <div data-avisos-estado="activado" hidden>
        <p>Le avisamos en este celular cuando:</p>
        <fieldset class="ven-avisos__tipos">
            <legend class="solo-lectores">Qué avisos quiere recibir</legend>
            @foreach (AvisosVendedor::tipos() as $clave => $tipo)
                <label class="ven-avisos__tipo">
                    <input type="checkbox" value="{{ $clave }}" data-avisos-tipo>
                    <span>
                        <strong>{{ $tipo['titulo'] }}</strong>
                        <small>{{ $tipo['detalle'] }}</small>
                    </span>
                </label>
            @endforeach
        </fieldset>
        <p class="ven-avisos__nota" data-avisos-ninguno hidden>No marcó ninguno: no le llegará ningún aviso.</p>
        <button type="button" class="ven-avisos__quitar" data-avisos-quitar>Quitar los avisos de este celular</button>
    </div>

    <div data-avisos-estado="bloqueado" hidden>
        <p>Los avisos están bloqueados para su página.</p>
        <p class="ven-avisos__nota">Para permitirlos: en la configuración del celular, entre a Apps, después a Chrome (o a su página, si la instaló), a Notificaciones, y elija «Permitir». Después vuelva a tocar la campanita.</p>
    </div>

    <div data-avisos-estado="iphone" hidden>
        <p>En iPhone, los avisos llegan solo con su página instalada.</p>
        <p class="ven-avisos__nota">Toque el botón Compartir del navegador y elija «Agregar a inicio». Después ábrala desde su ícono y toque la campanita.</p>
    </div>

    <div data-avisos-estado="sin_soporte" hidden>
        <p>Este navegador no puede recibir avisos.</p>
        <p class="ven-avisos__nota">Abra su página en Chrome y toque la campanita.</p>
    </div>

    <div data-avisos-estado="revisando">
        <p class="ven-avisos__nota">Un momento…</p>
    </div>

    <p class="ven-avisos__mensaje" data-avisos-mensaje role="status" aria-live="polite"></p>
</dialog>
