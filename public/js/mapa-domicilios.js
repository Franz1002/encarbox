/*
 * Mapa de domicilios: los paquetes a domicilio sobre el mapa de Cochabamba, por estado,
 * con la ruta sugerida numerada (1, 2, 3...) desde la oficina.
 * Se actualiza solo cada 20 segundos mientras la página está a la vista.
 */
window.mapaDomicilios = function (cfg) {
    'use strict';

    var CADA_MS = 20000;
    var PARADAS_POR_TRAMO = 10; // Google Maps acepta 9 paradas intermedias y el destino
    var GLIFOS = { entregado: '✓', no_estaba: '✕' };
    var ESTADOS = {};
    cfg.estados.forEach(function (e) { ESTADOS[e.clave] = e; });

    var fmtDia = new Intl.DateTimeFormat('es-BO', { weekday: 'long' });
    var fmtFecha = new Intl.DateTimeFormat('es-BO', { day: 'numeric', month: 'long' });
    var fmtHora = new Intl.DateTimeFormat('es-BO', { hour: '2-digit', minute: '2-digit', hour12: false });
    var reducido = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function iso(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    function masDias(d, n) {
        var r = new Date(d);
        r.setDate(r.getDate() + n);
        return r;
    }
    function mayuscula(s) { return s.charAt(0).toUpperCase() + s.slice(1); }
    function pantallaAncha() { return window.matchMedia('(min-width: 1024px)').matches; }

    var hoy = new Date();
    var siguiente = masDias(hoy, 1);
    if (siguiente.getDay() === 0) siguiente = masDias(siguiente, 1); // los domingos no se entrega
    var esManana = iso(siguiente) === iso(masDias(hoy, 1));

    var mapa = null;
    var capa = null;
    var reloj = null;
    var enCurso = false;
    var repetir = false;
    var encuadrarAlCargar = true;

    return {
        hoy: iso(hoy),
        siguiente: iso(siguiente),
        etiquetaSiguiente: esManana ? 'Mañana' : mayuscula(fmtDia.format(siguiente)),
        fecha: iso(hoy),
        repartidor: '',
        verEntregados: true,
        verZonas: false,
        paquetes: [],
        seleccionado: null,
        ubicando: null,
        confirmarNoEstaba: false,
        cargado: false,
        error: false,
        actualizado: '',

        get visibles() {
            var ver = this.verEntregados;
            return this.paquetes.filter(function (p) { return ver || p.estado !== 'entregado'; });
        },
        get ruta() { return this.visibles.filter(function (p) { return p.parada !== null; }); },
        get otros() { return this.visibles.filter(function (p) { return p.lat !== null && p.parada === null; }); },
        get sinUbicacion() { return this.visibles.filter(function (p) { return p.lat === null; }); },
        get actual() {
            var id = this.seleccionado;
            return this.paquetes.find(function (p) { return p.id === id; }) || null;
        },
        get paqueteUbicando() {
            var id = this.ubicando;
            return this.paquetes.find(function (p) { return p.id === id; }) || null;
        },
        get titulo() {
            if (!this.fecha) return '';
            var d = new Date(this.fecha + 'T12:00:00');
            var texto = fmtDia.format(d) + ' ' + fmtFecha.format(d);
            return this.fecha === this.hoy ? 'Hoy, ' + texto : mayuscula(texto);
        },
        get resumen() {
            var visibles = this.visibles;
            return cfg.estados
                .map(function (e) {
                    return Object.assign({}, e, { total: visibles.filter(function (p) { return p.estado === e.clave; }).length });
                })
                .filter(function (e) { return e.total > 0; });
        },
        get resumenRuta() {
            var paradas = this.ruta;
            if (!paradas.length || !mapa) return '';
            var metros = 0;
            var antes = mapa.oficina;
            paradas.forEach(function (p) {
                var aqui = { lat: p.lat, lng: p.lng };
                metros += MapaEncarbox.distancia(antes, aqui);
                antes = aqui;
            });
            var factor = parseFloat(cfg.zonas.factor_calle) || 1.3;
            return paradas.length + (paradas.length === 1 ? ' parada' : ' paradas') + ' · ' + MapaEncarbox.km1(metros) + ' en línea recta, unos ' + MapaEncarbox.km1(metros * factor) + ' por calle';
        },
        // Enlaces de Google Maps con las paradas en orden, de 10 en 10.
        get tramos() {
            var paradas = this.ruta;
            if (!paradas.length || !mapa) return [];
            var tramos = [];
            var origen = mapa.oficina.lat + ',' + mapa.oficina.lng;

            for (var i = 0; i < paradas.length; i += PARADAS_POR_TRAMO) {
                var grupo = paradas.slice(i, i + PARADAS_POR_TRAMO);
                var destino = grupo[grupo.length - 1];
                var intermedias = grupo.slice(0, -1).map(function (p) { return p.lat + ',' + p.lng; }).join('|');
                var url = 'https://www.google.com/maps/dir/?api=1&travelmode=driving'
                    + '&origin=' + encodeURIComponent(origen)
                    + '&destination=' + encodeURIComponent(destino.lat + ',' + destino.lng)
                    + (intermedias ? '&waypoints=' + encodeURIComponent(intermedias) : '');

                tramos.push({
                    url: url,
                    etiqueta: paradas.length <= PARADAS_POR_TRAMO
                        ? 'Abrir la ruta en Google Maps'
                        : 'Google Maps: paradas ' + grupo[0].parada + ' a ' + destino.parada,
                });
                origen = destino.lat + ',' + destino.lng;
            }
            return tramos;
        },

        init() {
            var self = this;

            MapaEncarbox.crear(this.$refs.mapa, {
                datos: cfg.datos,
                oficina: cfg.oficina,
                anillos: [],
                alTocar: function (ll) { self.tocarMapa(ll); },
            }).then(function (m) {
                mapa = m;
                capa = m.capa('paquetes');
                m.alCambiarTema(function () { self.dibujar(); });
                self.cargar();
                reloj = setInterval(function () {
                    if (!document.hidden && self.ubicando === null) self.cargar();
                }, CADA_MS);
            });

            this.$watch('fecha', function () {
                self.seleccionado = null;
                encuadrarAlCargar = true;
                self.cargar();
            });
            this.$watch('repartidor', function () {
                self.seleccionado = null;
                encuadrarAlCargar = true;
                self.cargar();
            });
            this.$watch('seleccionado', function () { self.confirmarNoEstaba = false; });
            this.$watch('verEntregados', function () { self.dibujar(); });
            this.$watch('verZonas', function (si) {
                if (mapa) mapa.anillos(si ? cfg.zonas.anillos : [], cfg.zonas.fuera_de_zona);
            });
        },

        async cargar() {
            if (!mapa) return;
            if (!this.fecha) { this.fecha = this.hoy; return; }
            if (enCurso) { repetir = true; return; }

            enCurso = true;
            try {
                var datos = await this.$wire.cargar(this.fecha, this.repartidor);
                if (!Array.isArray(datos)) throw new Error('Respuesta inesperada');

                this.paquetes = datos;
                this.error = false;
                this.cargado = true;
                this.actualizado = fmtHora.format(new Date());
                if (this.seleccionado !== null && !this.actual) this.seleccionado = null;
                this.dibujar();

                if (encuadrarAlCargar) {
                    encuadrarAlCargar = false;
                    this.encuadrar();
                }
            } catch (e) {
                this.error = true;
            } finally {
                enCurso = false;
                if (repetir) {
                    repetir = false;
                    this.cargar();
                }
            }
        },

        dibujar() {
            if (!capa) return;
            var self = this;
            capa.clearLayers();

            // Línea de la ruta: oficina, 1, 2, 3...
            var paradas = this.ruta;
            if (paradas.length) {
                var linea = [[mapa.oficina.lat, mapa.oficina.lng]].concat(paradas.map(function (p) { return [p.lat, p.lng]; }));
                L.polyline(linea, {
                    color: mapa.colores().hl,
                    weight: 3,
                    opacity: 0.75,
                    dashArray: '2 8',
                    lineCap: 'round',
                    interactive: false,
                }).addTo(capa);
            }

            // Primero los que no están en la ruta, para que los números queden encima.
            this.otros.concat(paradas).forEach(function (p) {
                var e = self.estado(p);
                var sel = p.id === self.seleccionado;
                var enRuta = p.parada !== null;
                var clases = 'me-paq' + (enRuta ? '' : ' chico') + (e.hueco ? ' hueco' : '') + (sel ? ' sel' : '');
                var html = '<span class="' + clases + '" style="--c:' + e.color + '">' + (enRuta ? p.parada : self.glifo(p)) + '</span>';

                L.marker([p.lat, p.lng], {
                    icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: html }),
                    title: (enRuta ? p.parada + '. ' : '') + p.codigo + ' · ' + p.nombre,
                    zIndexOffset: sel ? 1000 : (enRuta ? 500 - p.parada : 0),
                    riseOnHover: true,
                })
                    .on('click', function () { self.seleccionar(p.id, false); })
                    .addTo(capa);
            });
        },

        encuadrar() {
            var puntos = this.enMapaParaEncuadrar();
            if (!puntos.length) {
                mapa.encuadrar();
                return;
            }
            puntos.push([mapa.oficina.lat, mapa.oficina.lng]);
            mapa.map.fitBounds(L.latLngBounds(puntos), { padding: [40, 40], maxZoom: 15 });
        },

        // Si hay ruta, se encuadra la ruta; si no, todo lo que tiene ubicación.
        enMapaParaEncuadrar() {
            var lista = this.ruta.length ? this.ruta : this.otros;
            return lista.map(function (p) { return [p.lat, p.lng]; });
        },

        // Lleva el punto a la parte de arriba del mapa, para que la ficha no lo tape.
        verArriba(lat, lng, zoom) {
            var m = mapa.map;
            var z = zoom || m.getZoom();
            var centro = m.unproject(m.project([lat, lng], z).add([0, m.getSize().y * 0.2]), z);
            if (reducido) m.setView(centro, z);
            else m.flyTo(centro, z, { duration: 0.6 });
        },

        estado(p) { return ESTADOS[p.estado] || ESTADOS.programado; },

        glifo(p) { return GLIFOS[p.estado] || ''; },

        detalle(p) {
            var partes = [];
            if (p.km !== null) partes.push(MapaEncarbox.km1(p.km * 1000));
            if (p.monto !== null) partes.push(MapaEncarbox.bs(p.monto));
            else if (p.sugerido !== null) partes.push('Sugerido ' + MapaEncarbox.bs(p.sugerido));
            partes.push(p.repartidor ? p.repartidor : 'Sin repartidor');
            if (p.sin_fecha) partes.push('Sin fecha');
            if (p.entregado) partes.push('Entregado ' + p.entregado);
            if (p.telefono) partes.push(p.telefono);
            return partes.join(' · ');
        },

        seleccionar(id, desdeLista) {
            var self = this;
            this.seleccionado = id;
            this.dibujar();

            var p = this.actual;
            if (!p) return;

            if (p.lat !== null) {
                if (desdeLista !== false) {
                    this.verArriba(p.lat, p.lng, Math.max(mapa.map.getZoom(), 15));
                } else {
                    // Tocado en el mapa: solo se mueve si quedaría debajo de la ficha.
                    var y = mapa.map.latLngToContainerPoint([p.lat, p.lng]).y;
                    if (y > mapa.map.getSize().y * 0.5) this.verArriba(p.lat, p.lng);
                }
            }

            this.$nextTick(function () {
                if (pantallaAncha()) {
                    var item = self.$refs.lista.querySelector('[data-id="' + id + '"]');
                    if (item) item.scrollIntoView({ block: 'nearest', behavior: reducido ? 'auto' : 'smooth' });
                } else if (desdeLista !== false) {
                    self.$refs.mapa.scrollIntoView({ block: 'start', behavior: reducido ? 'auto' : 'smooth' });
                }
            });
        },

        cerrar() {
            this.seleccionado = null;
            this.dibujar();
        },

        async marcarNoEstaba(id) {
            this.confirmarNoEstaba = false;
            var ok = await this.$wire.noEstaba(id);
            await this.cargar();
            if (ok) this.seleccionar(id, false);
        },

        empezarUbicar(id) {
            this.seleccionado = id;
            this.ubicando = id;
            this.dibujar();
            if (!pantallaAncha()) {
                this.$refs.mapa.scrollIntoView({ block: 'start', behavior: reducido ? 'auto' : 'smooth' });
            }
        },

        async tocarMapa(ll) {
            if (this.ubicando === null) {
                if (this.seleccionado !== null) this.cerrar();
                return;
            }

            var id = this.ubicando;
            this.ubicando = null;
            var ok = await this.$wire.ubicar(id, ll.lat, ll.lng);
            await this.cargar();
            if (ok) this.seleccionar(id, false);
        },

        destroy() {
            clearInterval(reloj);
            if (mapa) mapa.destruir();
            mapa = null;
            capa = null;
        },
    };
};