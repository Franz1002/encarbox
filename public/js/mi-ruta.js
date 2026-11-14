/*
 * Mi ruta: los domicilios de hoy del repartidor, con el mapa a pantalla completa
 * y una parada a la vez. Se actualiza solo cada 20 segundos.
 * Puede mirar mañana u otro día para prepararse; salir a ruta y entregar es solo desde hoy.
 *
 * Mientras tiene paquetes en ruta, comparte su ubicación con la oficina (App\Services\UbicacionEnVivo):
 * la manda cada 20 segundos o antes si se movió, y la ve como un punto en su propio mapa.
 * El navegador solo la da con esta página abierta en la pantalla y con el permiso concedido.
 */
window.miRuta = function (cfg) {
    'use strict';

    var CADA_MS = 20000;
    var PARADAS_POR_TRAMO = 10; // Google Maps acepta 9 paradas intermedias y el destino
    var GLIFOS = { entregado: '✓', no_estaba: '✕' };
    var SIN_PAGAR = ['solicitado', 'esperando_pago', 'vencido', 'por_confirmar'];
    var TERMINADOS = ['entregado', 'no_estaba'];
    // Ubicación en vivo: cada cuántos segundos se manda y desde cuántos metros de movimiento se adelanta
    var VIVO = Object.assign({ cada: 20, metros: 50 }, cfg.vivo || {});
    // Estados de la ubicación en los que algo falta y hay que avisarle al repartidor
    var UBICACION_FALTA = ['pedir', 'bloqueada', 'sin_senal', 'no_soportada'];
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

    // Ubicación en vivo
    var vigia = null;        // el seguimiento del GPS (watchPosition)
    var latido = null;       // el reloj que la manda aunque el celular no avise nada nuevo
    var ultimaPos = null;    // la última que dio el celular: { lat, lng, acc, t }
    var ultimoEnvio = null;  // la última que se mandó: { lat, lng, t }
    var enviandoUbic = false;
    var envioPendiente = null; // se movió hace poco del último envío: sale apenas pasen los 10 segundos
    var capaYo = null;
    var marcaYo = null;
    var circuloYo = null;
    var controlYo = null;
    var permiso = null;      // el permiso del navegador, para enterarse si lo cambian con la página abierta

    function esta(lista, valor) { return lista.indexOf(valor) >= 0; }

    // Qué dice el navegador del permiso de ubicación: 'granted', 'denied' o 'prompt' (todavía no se preguntó)
    function consultarPermiso(alCambiar) {
        if (!navigator.permissions || !navigator.permissions.query) return Promise.resolve('prompt');
        return navigator.permissions.query({ name: 'geolocation' }).then(function (p) {
            if (!permiso) {
                permiso = p;
                p.onchange = function () { alCambiar(p.state); };
            }
            return p.state;
        }, function () { return 'prompt'; });
    }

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
        // ¿Tengo paquetes en ruta? Mientras sí, se comparte la ubicación
        enRuta: false,
        // apagada, revisando, pedir (falta el permiso), buscando, activa, sin_senal, bloqueada o no_soportada
        ubicacion: 'apagada',
        exactitud: null,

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
        // Lo que se le dice al repartidor sobre su ubicación, según cómo va
        get avisoUbicacion() {
            switch (this.ubicacion) {
                case 'activa':
                    return { titulo: 'Compartiendo tu ubicación' + (this.exactitud > 100 ? ' (aproximada)' : ''), detalle: '' };
                case 'buscando':
                    return { titulo: 'Buscando tu ubicación…', detalle: '' };
                case 'pedir':
                    return {
                        titulo: 'Comparte tu ubicación',
                        detalle: 'Mientras estés en ruta, la oficina ve en el mapa por dónde vas. Solo queda tu última ubicación, y se borra al terminar la ruta.',
                    };
                case 'bloqueada':
                    return {
                        titulo: 'Tu ubicación está bloqueada',
                        detalle: 'La oficina no puede verte en el mapa. Abre los permisos del navegador o de la app, elige Ubicación → Permitir y vuelve a abrir Mi ruta.',
                    };
                case 'sin_senal':
                    return { titulo: 'No llega tu ubicación', detalle: 'Revisa que la ubicación (GPS) del celular esté encendida.' };
                case 'no_soportada':
                    return { titulo: 'Este navegador no puede compartir tu ubicación', detalle: '' };
                default:
                    return { titulo: '', detalle: '' };
            }
        },
        get ubicacionFalta() { return this.enRuta && esta(UBICACION_FALTA, this.ubicacion); },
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
                capaYo = m.capa('yo');
                self.crearBotonYo();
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
                // Los pedidos salen juntos: la lista del día que se mira, cuántos hay para el siguiente
                // y si tengo algo en ruta (sin importar el día que miro: de eso depende compartir la ubicación)
                var respuestas = await Promise.all([
                    this.$wire.misDomicilios(pedida),
                    this.$wire.cuantosTengo(this.siguiente),
                    this.$wire.estoyEnRuta(),
                ]);
                var datos = respuestas[0];
                if (!Array.isArray(datos)) throw new Error('Respuesta inesperada');

                this.enRuta = respuestas[2] === true;
                this.revisarUbicacion();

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
                // Recién salido es cuando tiene sentido pedir el permiso: el repartidor sabe para qué es
                if (this.enRuta) this.compartir();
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
            this.centrarEn(p.lat, p.lng, animar);
        },

        centrarEn(lat, lng, animar) {
            if (!mapa) return;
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
            var centro = m.unproject(m.project([lat, lng], z).add(L.point(tam.x / 2, tam.y / 2)).subtract(objetivo), z);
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

        // ---------- Ubicación en vivo ----------

        // Después de cada actualización: empieza a compartir, pide el permiso o deja de compartir
        revisarUbicacion() {
            var self = this;
            if (!this.enRuta) {
                if (vigia !== null || this.ubicacion !== 'apagada') this.dejarDeCompartir();
                return;
            }
            if (vigia !== null || this.ubicacion !== 'apagada') return;
            if (!navigator.geolocation || !window.isSecureContext) {
                this.ubicacion = 'no_soportada';
                return;
            }

            this.ubicacion = 'revisando';
            consultarPermiso(function (estado) { self.alCambiarPermiso(estado); }).then(function (estado) {
                if (!self.enRuta || vigia !== null || self.ubicacion !== 'revisando') return;
                // Con el permiso ya dado, empieza sola; si falta, se pide con un botón para que se entienda para qué es
                if (estado === 'granted') self.compartir();
                else if (estado === 'denied') self.ubicacion = 'bloqueada';
                else self.ubicacion = 'pedir';
            });
        },

        // El permiso cambió con la página abierta (por ejemplo, lo dio en los ajustes)
        alCambiarPermiso(estado) {
            if (!this.enRuta) return;
            if (estado === 'granted') {
                if (vigia === null) this.compartir();
            } else if (estado === 'denied') {
                this.pararVigia();
                this.ubicacion = 'bloqueada';
                this.dibujarYo();
            } else if (vigia === null) {
                this.ubicacion = 'pedir';
            }
        },

        // Empieza a seguir el GPS. La primera vez, el navegador pregunta si se permite
        compartir() {
            var self = this;
            if (vigia !== null) return;
            if (!navigator.geolocation || !window.isSecureContext) {
                this.ubicacion = 'no_soportada';
                return;
            }

            this.ubicacion = 'buscando';
            vigia = navigator.geolocation.watchPosition(
                function (pos) { self.nuevaPosicion(pos); },
                function (err) { self.errorUbicacion(err); },
                { enableHighAccuracy: true, maximumAge: 10000, timeout: 30000 }
            );
            clearInterval(latido);
            latido = setInterval(function () { self.latir(); }, VIVO.cada * 1000);
        },

        nuevaPosicion(pos) {
            if (vigia === null) return; // llegó después de dejar de compartir
            var c = pos.coords;
            ultimaPos = { lat: c.latitude, lng: c.longitude, acc: c.accuracy, t: Date.now() };
            this.exactitud = Math.round(c.accuracy);
            this.ubicacion = 'activa';
            this.dibujarYo();
            this.enviarUbicacion();
        },

        errorUbicacion(err) {
            if (vigia === null) return;
            if (err && err.code === 1) { // sin permiso
                this.pararVigia();
                this.ubicacion = 'bloqueada';
                this.dibujarYo();
                return;
            }
            // Sin señal o tardó demasiado: se sigue intentando. Si hay una reciente, se sigue usando esa
            if (!ultimaPos || Date.now() - ultimaPos.t > 60000) {
                this.ubicacion = 'sin_senal';
                this.dibujarYo();
            }
        },

        // Cada 20 segundos. Quieto, el celular puede pasar un rato sin avisar nada nuevo: se le pide la ubicación
        latir() {
            var self = this;
            if (vigia === null) return;
            if (!ultimaPos || Date.now() - ultimaPos.t > 60000) {
                navigator.geolocation.getCurrentPosition(
                    function (pos) { self.nuevaPosicion(pos); },
                    function () { /* el aviso lo da el seguimiento */ },
                    { enableHighAccuracy: true, maximumAge: 15000, timeout: 20000 }
                );
                return;
            }
            this.enviarUbicacion();
        },

        // Se manda cada 20 segundos, o antes si se movió 50 metros (pero no más de una vez cada 10 segundos)
        enviarUbicacion() {
            var self = this;
            if (!ultimaPos || enviandoUbic) return;

            var ahora = Date.now();
            if (ahora - ultimaPos.t > 120000) return; // ya no dice dónde está
            var desde = ultimoEnvio ? ahora - ultimoEnvio.t : Infinity;
            var movido = ultimoEnvio ? MapaEncarbox.distancia(ultimoEnvio, ultimaPos) : Infinity;
            if (desde < VIVO.cada * 1000 - 1000) {
                if (movido < VIVO.metros) return;
                // Se movió, pero recién se mandó una: esta sale cuando se cumplan los 10 segundos
                if (desde < 10000) {
                    if (envioPendiente === null) {
                        envioPendiente = setTimeout(function () {
                            envioPendiente = null;
                            self.enviarUbicacion();
                        }, 10000 - desde + 50);
                    }
                    return;
                }
            }

            clearTimeout(envioPendiente);
            envioPendiente = null;
            var pos = ultimaPos;
            enviandoUbic = true;
            this.$wire.miUbicacion(pos.lat, pos.lng, Math.round(pos.acc))
                .then(function (seguir) {
                    ultimoEnvio = { lat: pos.lat, lng: pos.lng, t: Date.now() };
                    // Ya no le queda nada en ruta (entregó lo último desde otra pantalla, o se lo reasignaron)
                    if (seguir === false) {
                        self.enRuta = false;
                        self.dejarDeCompartir();
                    }
                })
                .catch(function () { /* se vuelve a intentar con la próxima */ })
                .finally(function () { enviandoUbic = false; });
        },

        pararVigia() {
            if (vigia !== null && navigator.geolocation) navigator.geolocation.clearWatch(vigia);
            vigia = null;
            clearInterval(latido);
            latido = null;
            clearTimeout(envioPendiente);
            envioPendiente = null;
            ultimaPos = null;
            ultimoEnvio = null;
        },

        dejarDeCompartir() {
            this.pararVigia();
            this.ubicacion = 'apagada';
            this.exactitud = null;
            this.dibujarYo();
        },

        // Mi punto en el mapa, con un círculo de cuánto puede errar cuando es grande
        dibujarYo() {
            if (!capaYo) return;
            var visible = this.ubicacion === 'activa' && ultimaPos !== null;
            if (controlYo) controlYo.getContainer().hidden = !visible;
            if (!visible) {
                capaYo.clearLayers();
                marcaYo = null;
                circuloYo = null;
                return;
            }

            var ll = [ultimaPos.lat, ultimaPos.lng];
            var color = this.colorRuta();
            if (!marcaYo) {
                marcaYo = L.marker(ll, {
                    icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: '<span class="mr-yo" style="--c:' + color + '"></span>' }),
                    interactive: false,
                    keyboard: false,
                    zIndexOffset: 900,
                }).addTo(capaYo);
            } else {
                marcaYo.setLatLng(ll);
            }

            if (ultimaPos.acc > 30) {
                if (!circuloYo) {
                    circuloYo = L.circle(ll, {
                        radius: Math.min(ultimaPos.acc, 3000),
                        color: color, weight: 1, opacity: 0.45, fillColor: color, fillOpacity: 0.08, interactive: false,
                    }).addTo(capaYo);
                } else {
                    circuloYo.setLatLng(ll).setRadius(Math.min(ultimaPos.acc, 3000));
                }
            } else if (circuloYo) {
                capaYo.removeLayer(circuloYo);
                circuloYo = null;
            }
        },

        // El botón del mapa que lleva hasta mi punto. Se ve solo mientras hay ubicación
        crearBotonYo() {
            var self = this;
            var color = this.colorRuta();
            var Boton = L.Control.extend({
                options: { position: 'topright' },
                onAdd: function () {
                    var div = L.DomUtil.create('div', 'leaflet-bar mr-yo-control');
                    var b = L.DomUtil.create('button', 'mr-yo-btn', div);
                    b.type = 'button';
                    b.title = 'Ir a mi ubicación';
                    b.setAttribute('aria-label', 'Ir a mi ubicación');
                    div.style.setProperty('--c', color);
                    div.hidden = true;
                    L.DomEvent.disableClickPropagation(div);
                    L.DomEvent.on(b, 'click', function () { self.irAMiUbicacion(); });
                    return div;
                },
            });
            controlYo = new Boton();
            controlYo.addTo(mapa.map);
        },

        irAMiUbicacion() {
            if (ultimaPos) this.centrarEn(ultimaPos.lat, ultimaPos.lng);
        },

        colorRuta() { return (ESTADOS.en_ruta || ESTADOS.programado).color; },

        destroy() {
            clearInterval(reloj);
            this.pararVigia();
            if (permiso) permiso.onchange = null;
            window.removeEventListener('popstate', alVolver);
            if (vigiaHoja) vigiaHoja.disconnect();
            document.documentElement.classList.remove('mr-bloqueo');
            if (mapa) mapa.destruir();
            mapa = null;
            capa = null;
            capaYo = null;
            marcaYo = null;
            circuloYo = null;
            controlYo = null;
        },
    };
};