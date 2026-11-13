/*
 * Mi ruta: los domicilios de hoy del repartidor, con el mapa a pantalla completa
 * y una parada a la vez. Se actualiza solo cada 20 segundos.
 * Puede mirar mañana u otro día para prepararse; salir a ruta y entregar es solo desde hoy.
 */
window.miRuta = function (cfg) {
    'use strict';

    var CADA_MS = 20000;
    var PARADAS_POR_TRAMO = 10; // Google Maps acepta 9 paradas intermedias y el destino
    var GLIFOS = { entregado: '✓', no_estaba: '✕' };
    var SIN_PAGAR = ['solicitado', 'esperando_pago', 'vencido', 'por_confirmar'];
    var TERMINADOS = ['entregado', 'no_estaba'];
    var ESTADOS = {};
    cfg.estados.forEach(function (e) { ESTADOS[e.clave] = e; });

    var fmtDia = new Intl.DateTimeFormat('es-BO', { weekday: 'long' });
    var fmtFecha = new Intl.DateTimeFormat('es-BO', { day: 'numeric', month: 'long' });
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

    var hoy = new Date();
    var manana = masDias(hoy, 1);
    var siguiente = manana.getDay() === 0 ? masDias(manana, 1) : manana; // los domingos no se entrega

    var mapa = null;
    var capa = null;
    var reloj = null;
    var enCurso = false;
    var repetir = false;
    var encuadrarAlCargar = false;
    var alVolver = null;
    var vigiaHoja = null;
    var abrirAlCargar = new URLSearchParams(window.location.search).get('modo') === 'mapa';

    function esta(lista, valor) { return lista.indexOf(valor) >= 0; }

    return {
        hoy: iso(hoy),
        siguiente: iso(siguiente),
        etiquetaSiguiente: iso(siguiente) === iso(manana) ? 'Mañana' : mayuscula(fmtDia.format(siguiente)),
        fecha: iso(hoy),
        // Cuántas entregas ya pagadas tengo para el día siguiente: se ve en su botón
        proximos: 0,
        paquetes: [],
        cargado: false,
        error: false,
        pantalla: false,
        actualId: null,
        confirmarNoEstaba: false,
        saliendo: false,

        get esHoy() { return this.fecha === this.hoy; },
        get titulo() {
            if (!this.fecha) return '';
            var d = new Date(this.fecha + 'T12:00:00');
            var texto = fmtDia.format(d) + ' ' + fmtFecha.format(d);
            if (this.esHoy) return 'Hoy, ' + texto;
            return this.fecha === iso(manana) ? 'Mañana, ' + texto : mayuscula(texto);
        },
        // "Mañana (2)": el botón del día siguiente dice si ya hay algo que preparar
        get botonSiguiente() {
            return this.etiquetaSiguiente + (this.proximos ? ' (' + this.proximos + ')' : '');
        },
        // Sin nada para el día que se mira. Si es hoy y hay algo para el día siguiente, lo dice
        get textoVacio() {
            if (!this.esHoy) return 'No tienes domicilios asignados para ese día.';
            if (!this.proximos) return 'No tienes domicilios asignados para hoy.';
            var dia = this.etiquetaSiguiente === 'Mañana' ? 'mañana' : 'el ' + this.etiquetaSiguiente.toLowerCase();
            return 'No tienes domicilios asignados para hoy. Para ' + dia + ' tienes ' + this.proximos + '.';
        },
        // La lista para firmar (PDF) con mis entregas del día que estoy mirando
        get urlLista() {
            return cfg.lista + '?fecha=' + encodeURIComponent(this.fecha) + '&repartidor=' + encodeURIComponent(cfg.yo);
        },
        get ruta() { return this.paquetes.filter(function (p) { return p.parada !== null; }); },
        get sinUbicacion() {
            return this.paquetes.filter(function (p) {
                return p.lat === null && !esta(TERMINADOS, p.estado) && !esta(SIN_PAGAR, p.estado);
            });
        },
        get sinPagar() { return this.paquetes.filter(function (p) { return esta(SIN_PAGAR, p.estado); }); },
        get hechos() { return this.paquetes.filter(function (p) { return esta(TERMINADOS, p.estado); }); },
        // A ruta se sale solo con lo de hoy: mirando otro día no hay nada por salir
        get porSalir() {
            if (!this.esHoy) return 0;
            return this.paquetes.filter(function (p) { return p.estado === 'programado'; }).length;
        },
        get actual() {
            var id = this.actualId;
            return this.paquetes.find(function (p) { return p.id === id; }) || null;
        },
        get indice() {
            var id = this.actualId;
            return this.ruta.findIndex(function (p) { return p.id === id; });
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
            return paradas.length + (paradas.length === 1 ? ' entrega' : ' entregas') + ' · unos ' + MapaEncarbox.km1(metros * factor) + ' por calle';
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
            }).then(function (m) {
                mapa = m;
                capa = m.capa('paquetes');
                m.alCambiarTema(function () { self.dibujar(); });
                self.cargar().then(function () {
                    if (abrirAlCargar && (self.ruta.length || self.hechos.length)) {
                        abrirAlCargar = false;
                        self.abrirMapa();
                    } else {
                        self.encuadrar();
                    }
                });
                reloj = setInterval(function () {
                    if (!document.hidden) self.cargar();
                }, CADA_MS);
            });

            // El botón "atrás" del celular cierra el mapa en vez de salir de la página.
            alVolver = function () { if (self.pantalla) self.cerrarMapa(true); };
            window.addEventListener('popstate', alVolver);

            // Si la hoja de abajo cambia de tamaño, la parada se vuelve a acomodar para que no quede tapada.
            if (window.ResizeObserver) {
                vigiaHoja = new ResizeObserver(function () { if (self.pantalla) self.enfocar(false); });
                vigiaHoja.observe(this.$refs.hoja);
            }
            this.$watch('actualId', function () { self.confirmarNoEstaba = false; });
            // Al cambiar de día se vuelve a pedir la lista y el mapa se acomoda a lo de ese día
            this.$watch('fecha', function () {
                self.actualId = null;
                encuadrarAlCargar = true;
                self.cargar();
            });
        },

        async cargar() {
            if (!mapa) return;
            // Si borran la fecha del campo, vuelve a hoy (eso dispara otra carga)
            if (!this.fecha) { this.fecha = this.hoy; return; }
            if (enCurso) { repetir = true; return; }

            enCurso = true;
            var pedida = this.fecha;
            try {
                // Los dos pedidos salen juntos: la lista del día que se mira y cuántos hay para el siguiente
                var respuestas = await Promise.all([
                    this.$wire.misDomicilios(pedida),
                    this.$wire.cuantosTengo(this.siguiente),
                ]);
                var datos = respuestas[0];
                if (!Array.isArray(datos)) throw new Error('Respuesta inesperada');

                // Si mientras tanto cambiaron de día, esta respuesta es del día anterior: no se muestra y se pide de nuevo
                if (pedida !== this.fecha) {
                    repetir = true;
                    return;
                }

                this.paquetes = datos;
                this.proximos = parseInt(respuestas[1], 10) || 0;
                this.error = false;
                this.cargado = true;
                if (this.actualId !== null && !this.actual) {
                    this.actualId = this.ruta.length ? this.ruta[0].id : null;
                }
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

        async salir() {
            this.saliendo = true;
            try {
                await this.$wire.salirARuta();
                await this.cargar();
                if (this.ruta.length) this.abrirMapa();
            } finally {
                this.saliendo = false;
            }
        },

        abrirMapa(id) {
            var self = this;
            if (id === undefined) {
                id = this.ruta.length ? this.ruta[0].id : (this.hechos.length ? this.hechos[0].id : null);
            }
            this.actualId = id;

            if (!this.pantalla) {
                this.pantalla = true;
                document.documentElement.classList.add('mr-bloqueo');
                try { history.pushState({ miRuta: 'mapa' }, ''); } catch (e) { /* sin historial */ }
                var raiz = document.documentElement;
                if (raiz.requestFullscreen && !document.fullscreenElement) {
                    raiz.requestFullscreen().catch(function () { /* el navegador no lo permite */ });
                }
            }

            this.dibujar();
            this.$nextTick(function () {
                mapa.map.invalidateSize();
                self.enfocar(false);
            });
        },

        cerrarMapa(desdeHistorial) {
            if (!this.pantalla) return;
            if (!desdeHistorial && history.state && history.state.miRuta === 'mapa') {
                history.back(); // el evento popstate vuelve a llamar a cerrarMapa(true)
                return;
            }

            var self = this;
            this.pantalla = false;
            document.documentElement.classList.remove('mr-bloqueo');
            if (document.fullscreenElement && document.exitFullscreen) {
                document.exitFullscreen().catch(function () { /* ya estaba fuera */ });
            }
            this.$nextTick(function () {
                mapa.map.invalidateSize();
                self.encuadrar();
            });
        },

        mover(paso) {
            var ruta = this.ruta;
            var i = this.indice + paso;
            if (i < 0 || i >= ruta.length) return;
            this.actualId = ruta[i].id;
            this.dibujar();
            this.enfocar();
        },

        async marcarNoEstaba(id) {
            this.confirmarNoEstaba = false;
            var i = this.indice;
            var ok = await this.$wire.noEstaba(id);
            await this.cargar();
            if (!ok) return;

            var ruta = this.ruta;
            this.actualId = ruta.length ? ruta[Math.min(Math.max(i, 0), ruta.length - 1)].id : id;
            this.dibujar();
            this.enfocar();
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

            var otros = this.paquetes.filter(function (p) { return p.lat !== null && p.parada === null; });

            otros.concat(paradas).forEach(function (p) {
                var e = self.estado(p);
                var sel = p.id === self.actualId;
                var enRuta = p.parada !== null;
                var clases = 'me-paq' + (enRuta ? '' : ' chico') + (e.hueco ? ' hueco' : '') + (sel ? ' sel' : '');
                var html = '<span class="' + clases + '" style="--c:' + e.color + '">' + (enRuta ? p.parada : self.glifo(p)) + '</span>';

                L.marker([p.lat, p.lng], {
                    icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: html }),
                    title: (enRuta ? p.parada + '. ' : '') + p.nombre,
                    zIndexOffset: sel ? 1000 : (enRuta ? 500 - p.parada : 0),
                })
                    .on('click', function () {
                        if (self.pantalla) {
                            self.actualId = p.id;
                            self.dibujar();
                            self.enfocar();
                        } else {
                            self.abrirMapa(p.id);
                        }
                    })
                    .addTo(capa);
            });
        },

        encuadrar() {
            if (!mapa) return;
            var lista = this.ruta.length ? this.ruta : this.paquetes.filter(function (p) { return p.lat !== null; });
            if (!lista.length) {
                mapa.encuadrar();
                return;
            }
            var puntos = lista.map(function (p) { return [p.lat, p.lng]; });
            puntos.push([mapa.oficina.lat, mapa.oficina.lng]);
            mapa.map.fitBounds(L.latLngBounds(puntos), { padding: [30, 30], maxZoom: 15 });
        },

        // Centra la parada en la parte del mapa que no tapa la hoja de abajo (o de la izquierda).
        enfocar(animar) {
            var p = this.actual;
            if (!p || p.lat === null || !mapa) return;

            var m = mapa.map;
            var tam = m.getSize();
            var objetivo = L.point(tam.x / 2, tam.y / 2);
            var hoja = this.$refs.hoja;

            if (this.pantalla && hoja && hoja.offsetParent !== null) {
                var rm = m.getContainer().getBoundingClientRect();
                var rh = hoja.getBoundingClientRect();
                if (rh.left - rm.left < 10 && rh.width < tam.x * 0.7 && rh.height > tam.y * 0.8) {
                    objetivo = L.point((rh.right - rm.left + tam.x) / 2, tam.y / 2); // hoja a la izquierda
                } else {
                    objetivo = L.point(tam.x / 2, Math.max(70, (rh.top - rm.top) / 2)); // hoja abajo
                }
            }

            var z = Math.max(m.getZoom(), 15);
            var centro = m.unproject(m.project([p.lat, p.lng], z).add(L.point(tam.x / 2, tam.y / 2)).subtract(objetivo), z);
            if (reducido || animar === false) m.setView(centro, z, { animate: false });
            else m.flyTo(centro, z, { duration: 0.6 });
        },

        estado(p) { return ESTADOS[p.estado] || ESTADOS.programado; },

        glifo(p) { return GLIFOS[p.estado] || ''; },

        detalle(p) {
            var partes = [];
            if (p.km !== null) partes.push(MapaEncarbox.km1(p.km * 1000) + ' de la oficina');
            if (p.monto !== null) partes.push('Domicilio ' + MapaEncarbox.bs(p.monto));
            if (p.telefono) partes.push(p.telefono);
            return partes.join(' · ');
        },

        destroy() {
            clearInterval(reloj);
            window.removeEventListener('popstate', alVolver);
            if (vigiaHoja) vigiaHoja.disconnect();
            document.documentElement.classList.remove('mr-bloqueo');
            if (mapa) mapa.destruir();
            mapa = null;
            capa = null;
        },
    };
};