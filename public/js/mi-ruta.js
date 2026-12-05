/*
 * Mi ruta: los domicilios de hoy del repartidor, con el mapa a pantalla completa
 * y una parada a la vez. Se actualiza solo cada 20 segundos.
 * Puede mirar mañana u otro día para prepararse; salir a ruta y entregar es solo desde hoy.
 *
 * Mientras tiene paquetes en ruta, su celular comparte su ubicación con la oficina. La manda el guion
 * de toda la app (public/js/ubicacion-en-vivo.js), desde cualquier pantalla. Aquí se pide el permiso,
 * se dice si se está compartiendo y se ve el propio punto en el mapa.
 *
 * Los recojos de los vendedores (App\Services\Recojos) son paradas de la misma ruta, con tipo "recojo" y su
 * botón "Recogido" en vez de "Entregar".
 */
window.miRuta = function (cfg) {
    'use strict';

    var CADA_MS = 20000;
    var PARADAS_POR_TRAMO = 10; // Google Maps acepta 9 paradas intermedias y el destino
    // Si este celular dibuja la línea de la ruta sugerida: el repartidor puede preferir armar su propio recorrido
    var CLAVE_RUTA = 'encarbox-ver-ruta';
    var GLIFOS = { entregado: '✓', no_estaba: '✕', recogido: '✓' };
    var SIN_PAGAR = ['solicitado', 'esperando_pago', 'vencido', 'por_confirmar'];
    var TERMINADOS = ['entregado', 'no_estaba', 'recogido'];
    var SIN_CASILLERO = 'sin casillero';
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

    // Los casilleros en el orden del mueble (A1, A2… A10, B1…), los otros lugares (PISO) después y lo que no tiene
    // casillero al final: así se recorre el mueble una sola vez
    function ordenDelMueble(a, b) {
        var ca = /^([A-Z]{1,2})(\d{1,3})$/.exec(a);
        var cb = /^([A-Z]{1,2})(\d{1,3})$/.exec(b);
        if (ca && cb) return ca[1] === cb[1] ? Number(ca[2]) - Number(cb[2]) : (ca[1] < cb[1] ? -1 : 1);
        if (ca || cb) return ca ? -1 : 1;
        if (a === SIN_CASILLERO || b === SIN_CASILLERO) return a === SIN_CASILLERO ? 1 : -1;
        return a < b ? -1 : (a > b ? 1 : 0);
    }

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

    // Ubicación en vivo: la lleva el guion de toda la app; aquí se dibuja mi punto
    var vivo = window.EncarboxUbicacion || null;
    var quitarOyente = null;
    var posYo = null;        // mi última ubicación: { lat, lng, acc, t }
    var capaYo = null;
    var marcaYo = null;
    var circuloYo = null;
    var controlYo = null;

    function esta(lista, valor) { return lista.indexOf(valor) >= 0; }

    return {
        hoy: iso(hoy),
        siguiente: iso(siguiente),
        etiquetaSiguiente: iso(siguiente) === iso(manana) ? 'Mañana' : mayuscula(fmtDia.format(siguiente)),
        fecha: iso(hoy),
        // Cuántas entregas ya pagadas y recojos tengo para el día siguiente: se ve en su botón
        proximos: 0,
        paquetes: [],
        cargado: false,
        error: false,
        pantalla: false,
        actualId: null,
        confirmarNoEstaba: false,
        // El recojo cuyo "Recogido" espera el "Sí" (no se deshace), en la hoja del mapa o en la lista
        confirmarRecogido: null,
        saliendo: false,
        // ¿Tengo paquetes en ruta? Mientras sí, se comparte la ubicación
        enRuta: false,
        // apagada, revisando, pedir (falta el permiso), buscando, activa, sin_senal, bloqueada o no_soportada
        ubicacion: 'apagada',
        exactitud: null,
        // Mantener la pantalla encendida durante la ruta (si el navegador lo permite)
        pantallaEncendida: false,
        puedePantalla: false,
        // La línea de la ruta sugerida en el mapa. Se recuerda en el celular
        verRuta: true,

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
            if (!this.esHoy) return 'No tienes entregas ni recojos para ese día.';
            if (!this.proximos) return 'No tienes entregas ni recojos para hoy.';
            var dia = this.etiquetaSiguiente === 'Mañana' ? 'mañana' : 'el ' + this.etiquetaSiguiente.toLowerCase();
            return 'No tienes entregas ni recojos para hoy. Para ' + dia + ' tienes ' + this.proximos + '.';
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
        // Las entregas ya pagadas, con o sin ubicación: son las que van en la lista para firmar (los recojos no)
        get porEntregar() {
            return this.paquetes.filter(function (p) { return p.estado === 'programado' || p.estado === 'en_ruta'; });
        },
        // A ruta se sale solo con lo de hoy: mirando otro día no hay nada por salir
        get porSalir() {
            if (!this.esHoy) return 0;
            return this.paquetes.filter(function (p) { return p.estado === 'programado'; }).length;
        },
        // "Sácalos de: B4 (2) · C8 (1) · PISO (1)": de qué casilleros sacar lo que se lleva hoy, antes de salir
        get sacalos() {
            if (!this.esHoy) return '';
            var cuantos = {};
            this.paquetes.forEach(function (p) {
                if (p.estado !== 'programado' || p.tipo === 'recojo') return;
                var donde = p.casillero || SIN_CASILLERO;
                cuantos[donde] = (cuantos[donde] || 0) + 1;
            });
            return Object.keys(cuantos).sort(ordenDelMueble).map(function (c) { return c + ' (' + cuantos[c] + ')'; }).join(' · ');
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
            return paradas.length + (paradas.length === 1 ? ' parada' : ' paradas') + ' · unos ' + MapaEncarbox.km1(metros * factor) + ' por calle';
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

            try { this.verRuta = localStorage.getItem(CLAVE_RUTA) !== '0'; } catch (e) { /* sin acceso: queda a la vista */ }
            this.$watch('verRuta', function (si) {
                try { localStorage.setItem(CLAVE_RUTA, si ? '1' : '0'); } catch (e) { /* vale mientras siga abierta */ }
                self.dibujar();
            });

            MapaEncarbox.crear(this.$refs.mapa, {
                datos: cfg.datos,
                oficina: cfg.oficina,
                anillos: [],
                // Mi ruta ya tiene su propio «mapa grande», con la hoja de la parada
                pantallaCompleta: false,
            }).then(function (m) {
                mapa = m;
                capa = m.capa('paquetes');
                capaYo = m.capa('yo');
                self.crearBotonYo();
                // Cada cambio de la ubicación (permiso, señal, una nueva) llega aquí
                if (vivo) quitarOyente = vivo.alCambiar(function (d) { self.alCambiarUbicacion(d); });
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
            this.$watch('actualId', function () {
                self.confirmarNoEstaba = false;
                self.confirmarRecogido = null;
            });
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
                if (vivo) vivo.ponerEnRuta(this.enRuta);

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
            // Un segundo toque llega antes de que el botón se apague: no vuelve a pedir la salida ni abre el mapa dos veces
            if (this.saliendo) return;
            this.saliendo = true;
            try {
                await this.$wire.salirARuta();
                await this.cargar();
                // Recién salido es cuando tiene sentido pedir el permiso: el repartidor sabe para qué es
                if (this.enRuta && vivo) vivo.compartir();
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

        // "Recogido": los paquetes de un vendedor. Llega después del "Sí", porque no se deshace. Desde la hoja del
        // mapa pasa a la parada que sigue, como "No estaba"; desde la lista (un recojo sin ubicación), se queda ahí
        async marcarRecogido(id) {
            this.confirmarRecogido = null;
            var p = this.paquetes.find(function (q) { return q.id === id; });
            if (!p) return;
            var desdeHoja = this.pantalla && this.actualId === id;
            var i = this.indice;
            var ok = await this.$wire.recogido(p.recojo);
            await this.cargar();
            if (!ok || !desdeHoja) return;

            var ruta = this.ruta;
            this.actualId = ruta.length ? ruta[Math.min(Math.max(i, 0), ruta.length - 1)].id : id;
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

            // Línea de la ruta sugerida: oficina, 1, 2, 3... Sin ella quedan los números, que sirven para
            // encontrar cada paquete en la lista, y el repartidor elige su recorrido
            var paradas = this.ruta;
            if (paradas.length && this.verRuta) {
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
                var clases = 'me-paq' + (enRuta ? '' : ' chico') + (e.hueco ? ' hueco' : '') + (sel ? ' sel' : '')
                    + (p.tipo === 'recojo' ? ' recojo' : '');
                var html = '<span class="' + clases + '" style="--c:' + e.color + '">' + (enRuta ? p.parada : self.glifo(p)) + '</span>';

                L.marker([p.lat, p.lng], {
                    icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: html }),
                    title: (enRuta ? p.parada + '. ' : '') + (p.tipo === 'recojo' ? 'Recojo: ' : '') + p.nombre,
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
            // Cuánto hay que correr el centro para que la parada caiga en "objetivo". Es un corrimiento en la
            // pantalla: si el mapa está girado, enMapa() lo pasa a la dirección que le corresponde en el mapa
            var corrimiento = mapa.enMapa(L.point(tam.x / 2, tam.y / 2).subtract(objetivo));
            var centro = m.unproject(m.project([lat, lng], z).add(corrimiento), z);
            if (reducido || animar === false) m.setView(centro, z, { animate: false });
            else m.flyTo(centro, z, { duration: 0.6 });
        },

        estado(p) { return ESTADOS[p.estado] || ESTADOS.programado; },

        glifo(p) { return GLIFOS[p.estado] || ''; },

        // Dónde espera en la oficina y el número de su talón (casilleros): antes de salir, de dónde sacarlo; si el
        // cliente no estaba, dónde guardarlo (su lugar lo esperó mientras iba en ruta)
        casilleroDe(p) {
            if (!p || !p.casillero) return '';
            var talon = p.talon ? ' · Paquete ' + p.talon : '';
            if (p.estado === 'programado') return 'Sácalo de ' + p.casillero + talon;
            if (p.estado === 'no_estaba') return 'Guárdalo en ' + p.casillero + talon;
            return 'Casillero ' + p.casillero + talon;
        },

        detalle(p) {
            var partes = [];
            if (p.km_calle !== null && p.km_calle !== undefined) partes.push(MapaEncarbox.km1(p.km_calle * 1000) + ' por calle desde la oficina');
            else if (p.km !== null) partes.push(MapaEncarbox.km1(p.km * 1000) + ' de la oficina');
            if (p.monto !== null) partes.push('Domicilio ' + MapaEncarbox.bs(p.monto));
            if (p.tipo === 'recojo') partes.unshift(p.atrasado ? 'Recojo atrasado' : 'Recojo');
            if (p.recogido) partes.push('Recogido ' + p.recogido);
            if (p.telefono) partes.push(p.telefono);
            return partes.join(' · ');
        },

        // ---------- Ubicación en vivo ----------

        // Lo que avisa el guion de toda la app: cómo va la ubicación y, si hay, dónde estoy
        alCambiarUbicacion(d) {
            this.ubicacion = d.estado;
            this.exactitud = d.exactitud;
            this.pantallaEncendida = d.pantalla;
            this.puedePantalla = d.puedePantalla;
            posYo = d.posicion;
            this.dibujarYo();
        },

        // El botón "Compartir mi ubicación": la primera vez, el navegador pregunta si se permite
        compartir() {
            if (vivo) vivo.compartir();
        },

        cambiarPantalla() {
            if (vivo) vivo.pantalla(!this.pantallaEncendida);
        },

        // Mi punto en el mapa, con un círculo de cuánto puede errar cuando es grande
        dibujarYo() {
            if (!capaYo) return;
            var visible = this.ubicacion === 'activa' && posYo !== null;
            if (controlYo) controlYo.getContainer().hidden = !visible;
            if (!visible) {
                capaYo.clearLayers();
                marcaYo = null;
                circuloYo = null;
                return;
            }

            var ll = [posYo.lat, posYo.lng];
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

            if (posYo.acc > 30) {
                if (!circuloYo) {
                    circuloYo = L.circle(ll, {
                        radius: Math.min(posYo.acc, 3000),
                        color: color, weight: 1, opacity: 0.45, fillColor: color, fillOpacity: 0.08, interactive: false,
                    }).addTo(capaYo);
                } else {
                    circuloYo.setLatLng(ll).setRadius(Math.min(posYo.acc, 3000));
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
            if (posYo) this.centrarEn(posYo.lat, posYo.lng);
        },

        colorRuta() { return (ESTADOS.en_ruta || ESTADOS.programado).color; },

        destroy() {
            clearInterval(reloj);
            if (quitarOyente) quitarOyente();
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