/*
 * El mapa del reporte de domicilios (App\Filament\Widgets\Domicilios\MapaEntregas): un punto por domicilio entregado
 * en el período, donde lo pidió el cliente, con los anillos de los tramos de precio de referencia. Solo para mirar:
 * no cambia nada. Los puntos son medio transparentes: donde se juntan muchos, el color se ve más fuerte.
 * Al cambiar el período, Livewire reemplaza el bloque (wire:key) y el mapa se arma de nuevo.
 */
window.mapaEntregas = function (cfg) {
    'use strict';

    // El verde de "Entregado" en el Mapa de domicilios (App\Support\EstadoDomicilio)
    var COLOR = '#059669';
    var mapa = null;

    return {
        init() {
            var self = this;

            MapaEncarbox.crear(this.$refs.mapa, {
                datos: cfg.datos,
                oficina: cfg.oficina,
                anillos: cfg.zonas.anillos,
                fuera: cfg.zonas.fuera_de_zona,
                cobertura: cfg.zonas.cobertura_km,
            }).then(function (m) {
                mapa = m;
                self.dibujar();
                self.encuadrar();
            }).catch(function () { /* el mapa ya dice que no pudo cargar */ });
        },

        dibujar() {
            var capa = mapa.capa('entregas');
            capa.clearLayers();

            cfg.puntos.forEach(function (p) {
                L.circleMarker([p.lat, p.lng], {
                    radius: 6,
                    weight: 1.5,
                    color: COLOR,
                    opacity: 0.9,
                    fillColor: COLOR,
                    fillOpacity: 0.35,
                })
                    .bindTooltip(MapaEncarbox.esc(p.titulo))
                    .addTo(capa);
            });
        },

        // Que se vean todos los puntos y la oficina; con pocos y cerca, sin acercarse de más
        encuadrar() {
            if (!cfg.puntos.length) return;

            var puntos = cfg.puntos.map(function (p) { return [p.lat, p.lng]; });
            puntos.push([mapa.oficina.lat, mapa.oficina.lng]);
            mapa.map.fitBounds(L.latLngBounds(puntos), { padding: [30, 30], maxZoom: 14 });
        },

        destroy() {
            if (mapa) mapa.destruir();
            mapa = null;
        },
    };
};
