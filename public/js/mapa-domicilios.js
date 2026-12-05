/*
 * Mapa de domicilios: los paquetes a domicilio sobre el mapa de Cochabamba, por estado,
 * con la ruta sugerida numerada (1, 2, 3...) desde la oficina.
 * Se actualiza solo cada 20 segundos mientras la página está a la vista.
 * El administrador ve además dónde está cada repartidor en ruta (lo manda su Mi ruta), mirando hoy.
 * Los recojos de los vendedores (App\Services\Recojos) van en la misma lista y en la misma ruta, con tipo
 * "recojo", su número como "r12" y su marca cuadrada: lo que se hace con ellos va a sus propios métodos.
 */
window.mapaDomicilios = function (cfg) {
    'use strict';

    var CADA_MS = 20000;
    var PARADAS_POR_TRAMO = 10; // Google Maps acepta 9 paradas intermedias y el destino
    var GLIFOS = { entregado: '✓', no_estaba: '✕', recogido: '✓' };
    var ESTADOS = {};
    cfg.estados.forEach(function (e) { ESTADOS[e.clave] = e; });
    // Repartidores en vivo: "ver" (solo el administrador) y desde cuántos segundos sin noticias se ven en gris
    var VIVO = Object.assign({ ver: false, sin_senal: 300 }, cfg.vivo || {});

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
    // ¿La vista con ese centro (en píxeles del acercamiento z) cabe dentro de los límites del mapa?
    function cabeLaVista(m, centro, z) {
        var limites = m.options.maxBounds;
        if (!limites) return true;
        var medio = m.getSize().divideBy(2);
        var so = m.project(limites.getSouthWest(), z);
        var ne = m.project(limites.getNorthEast(), z);
        return centro.x - medio.x >= so.x && centro.x + medio.x <= ne.x
            && centro.y - medio.y >= ne.y && centro.y + medio.y <= so.y;
    }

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
    var vivoRecibido = Date.now(); // cuándo llegaron los repartidores, para sumarle a su "hace" lo que pasó desde entonces
    // Al llegar desde un aviso al celular (?paquete=123, App\Services\Avisos\AvisosCelular): se abre ese paquete
    // apenas carga el mapa
    var abrirAlCargar = null;
    try {
        var pedido = new URLSearchParams(window.location.search).get('paquete');
        if (pedido && /^\d+$/.test(pedido)) abrirAlCargar = Number(pedido);
    } catch (e) { /* un navegador viejo: el mapa abre como siempre */ }

    return {
        hoy: iso(hoy),
        siguiente: iso(siguiente),
        etiquetaSiguiente: esManana ? 'Mañana' : mayuscula(fmtDia.format(siguiente)),
        fecha: iso(hoy),
        repartidor: '',
        verEntregados: true,
        verZonas: false,
        // La línea que une las paradas en el orden sugerido (los números quedan igual)
        verRuta: true,
        paquetes: [],
        seleccionado: null,
        ubicando: null,
        confirmarNoEstaba: false,
        // "Recogido" de un recojo, esperando el "Sí" (no se deshace)
        confirmarRecogido: false,
        repartidores: cfg.repartidores || [],
        repartidorMasivo: '',
        asignando: false,
        enviando: false,
        cargado: false,
        error: false,
        actualizado: '',
        // Quienes están en ruta ahora, con su última ubicación (o sin ella si no la comparten)
        repartidoresVivo: [],

        get visibles() {
            var ver = this.verEntregados;
            return this.paquetes.filter(function (p) { return ver || (p.estado !== 'entregado' && p.estado !== 'recogido'); });
        },
        get ruta() { return this.visibles.filter(function (p) { return p.parada !== null; }); },
        get otros() { return this.visibles.filter(function (p) { return p.lat !== null && p.parada === null; }); },
        get sinUbicacion() { return this.visibles.filter(function (p) { return p.lat === null; }); },
        // Los ya pagados que toca entregar, con o sin ubicación: son los que salen en la lista para firmar
        get porEntregar() {
            return this.visibles.filter(function (p) { return p.estado === 'programado' || p.estado === 'en_ruta'; });
        },
        // La lista para firmar (PDF) del día y del repartidor que están elegidos arriba
        get urlLista() {
            return cfg.lista + '?fecha=' + encodeURIComponent(this.fecha)
                + (this.repartidor !== '' ? '&repartidor=' + encodeURIComponent(this.repartidor) : '');
        },
        // La misma lista en Excel, con el mismo día y repartidor. Null si esta persona no la puede bajar
        get urlListaExcel() {
            if (!cfg.lista_excel) return null;
            return cfg.lista_excel + '?fecha=' + encodeURIComponent(this.fecha)
                + (this.repartidor !== '' ? '&repartidor=' + encodeURIComponent(this.repartidor) : '');
        },
        // Por entregar que todavía no tienen repartidor
        get sinAsignar() {
            return this.visibles.filter(function (p) { return p.estado === 'programado' && p.repartidor_id === null; });
        },
        // Cobros que piden atención: llevan 23 horas o más sin pago ("por_vencer") o ya vencieron ("vencido")
        get cobrosEnAlerta() {
            return this.paquetes.filter(function (p) { return p.cobro_alerta; });
        },
        get textoAlertaCobros() {
            var lista = this.cobrosEnAlerta;
            var vencidos = lista.filter(function (p) { return p.cobro_alerta === 'vencido'; }).length;
            var porVencer = lista.length - vencidos;
            var partes = [];

            if (porVencer) {
                partes.push(porVencer === 1
                    ? '1 cobro lleva ' + cfg.horas_aviso + ' horas o más sin pago'
                    : porVencer + ' cobros llevan ' + cfg.horas_aviso + ' horas o más sin pago');
            }
            if (vencidos && porVencer) partes.push(vencidos === 1 ? '1 ya venció' : vencidos + ' ya vencieron');
            if (vencidos && !porVencer) partes.push(vencidos === 1 ? '1 cobro venció sin pago' : vencidos + ' cobros vencieron sin pago');

            return partes.join(' y ') + (lista.length === 1 ? '. Tócalo para verlo.' : '. Toca uno para verlo.');
        },
        // Con "Todos los repartidores", la ruta puede juntar paquetes de personas distintas
        get rutaMezclada() {
            if (this.repartidor !== '') return false;
            var grupos = {};
            this.ruta.forEach(function (p) { grupos[p.repartidor_id === null ? 'sin' : p.repartidor_id] = true; });
            return Object.keys(grupos).length > 1;
        },
        get actual() {
            var id = this.seleccionado;
            return this.paquetes.find(function (p) { return p.id === id; }) || null;
        },
        get paqueteUbicando() {
            var id = this.ubicando;
            return this.paquetes.find(function (p) { return p.id === id; }) || null;
        },
        // El aviso mientras se marca una ubicación: un recojo se marca donde está el vendedor
        get textoUbicando() {
            var p = this.paqueteUbicando;
            if (!p) return 'Toca el mapa donde vive el cliente';
            return (p.tipo === 'recojo' ? 'Toca el mapa donde está ' : 'Toca el mapa donde vive ') + p.nombre;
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
                // A pantalla completa va el mapa con su ficha y el aviso de «Ubicar en el mapa»
                pantallaCompleta: this.$refs.mapa.parentElement,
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
            this.$watch('seleccionado', function () {
                self.confirmarNoEstaba = false;
                self.confirmarRecogido = false;
            });
            this.$watch('verEntregados', function () { self.dibujar(); });
            this.$watch('verRuta', function () { self.dibujar(); });
            this.$watch('verZonas', function (si) {
                if (mapa) mapa.anillos(si ? cfg.zonas.anillos : [], cfg.zonas.fuera_de_zona, cfg.zonas.cobertura_km);
            });
        },

        async cargar() {
            if (!mapa) return;
            if (!this.fecha) { this.fecha = this.hoy; return; }
            if (enCurso) { repetir = true; return; }

            enCurso = true;
            try {
                // Dónde están los repartidores solo tiene sentido mirando hoy, y solo lo ve el administrador
                var verVivo = VIVO.ver && this.fecha === this.hoy;
                var respuestas = await Promise.all([
                    this.$wire.cargar(this.fecha, this.repartidor),
                    verVivo ? this.$wire.repartidoresEnRuta(this.repartidor) : Promise.resolve([]),
                ]);
                var datos = respuestas[0];
                if (!Array.isArray(datos)) throw new Error('Respuesta inesperada');

                this.repartidoresVivo = Array.isArray(respuestas[1]) ? respuestas[1] : [];
                vivoRecibido = Date.now();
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

                if (abrirAlCargar !== null) {
                    var id = abrirAlCargar;
                    abrirAlCargar = null;
                    // La dirección vuelve a ser la del mapa: al recargar la página no se vuelve a abrir
                    try { history.replaceState(history.state, '', window.location.pathname); } catch (e) { /* queda como está */ }
                    // Si ya no está (lo resolvió otra persona), el mapa queda como siempre
                    if (this.paquetes.some(function (p) { return p.id === id; })) this.seleccionar(id, true);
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

            // Línea de la ruta sugerida: oficina, 1, 2, 3... Se puede quitar con "Ver ruta sugerida"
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

            // Primero los que no están en la ruta, para que los números queden encima.
            this.otros.concat(paradas).forEach(function (p) {
                var e = self.estado(p);
                var sel = p.id === self.seleccionado;
                var enRuta = p.parada !== null;
                var clases = 'me-paq' + (enRuta ? '' : ' chico') + (e.hueco ? ' hueco' : '') + (sel ? ' sel' : '')
                    + (p.tipo === 'recojo' ? ' recojo' : '');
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

            // Una entrega elegida con su lugar guardado: un rombo donde se dejó el paquete, unido con una línea
            // punteada a la ubicación del cliente. En rojo si fue lejos
            var elegido = this.actual;
            if (elegido && elegido.lugar && elegido.lat !== null && (this.verEntregados || elegido.estado !== 'entregado')) {
                var lugar = elegido.lugar;
                var colorLugar = lugar.lejos ? ESTADOS.no_estaba.color : ESTADOS.entregado.color;
                L.polyline([[elegido.lat, elegido.lng], [lugar.lat, lugar.lng]], {
                    color: colorLugar, weight: 2, opacity: 0.85, dashArray: '3 6', interactive: false,
                }).addTo(capa);
                L.marker([lugar.lat, lugar.lng], {
                    icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: '<span class="me-lugar" style="--c:' + colorLugar + '"></span>' }),
                    title: 'Dónde se entregó',
                    interactive: false,
                    keyboard: false,
                    zIndexOffset: 1500,
                }).addTo(capa);
            }

            // Encima de todo, los repartidores: un círculo con sus iniciales y, al lado, su nombre y hace cuánto
            this.repartidoresVivo.forEach(function (r) {
                if (r.lat === null) return;
                var viejo = self.sinSenal(r);
                var html = '<span class="me-rep' + (viejo ? ' viejo' : '') + '" style="--c:' + self.colorRuta() + '">'
                    + '<span class="me-rep-punto">' + MapaEncarbox.esc(r.iniciales) + '</span>'
                    + '<span class="me-rep-nombre">' + MapaEncarbox.esc(r.corto + ' · ' + self.edad(r)) + '</span>'
                    + '</span>';

                L.marker([r.lat, r.lng], {
                    icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: html }),
                    title: r.nombre + ' · ' + self.textoVivo(r),
                    zIndexOffset: 2000,
                    riseOnHover: true,
                })
                    .on('click', function () { self.verRepartidor(r); })
                    .addTo(capa);
            });
        },

        // ---------- Repartidores en ruta ----------

        colorRuta() { return (ESTADOS.en_ruta || ESTADOS.programado).color; },

        // Segundos desde su última ubicación, contando lo que pasó desde que llegó la lista
        segundos(r) { return r.hace + Math.round((Date.now() - vivoRecibido) / 1000); },

        sinSenal(r) { return r.lat !== null && this.segundos(r) >= VIVO.sin_senal; },

        // "ahora", "hace 3 min" o, si pasó más de una hora, la hora
        edad(r) {
            var s = this.segundos(r);
            if (s < 60) return 'ahora';
            if (s < 3600) return 'hace ' + Math.floor(s / 60) + ' min';
            return 'a las ' + r.hora;
        },

        // Lo que va en la lista: cuántos paquetes lleva y cómo está su ubicación
        textoVivo(r) {
            var partes = [r.paquetes === 1 ? '1 paquete' : r.paquetes + ' paquetes'];
            if (r.lat === null) partes.push('no está compartiendo su ubicación');
            else if (this.sinSenal(r)) partes.push('sin señal desde las ' + r.hora);
            else partes.push(this.edad(r) + (r.exactitud > 100 ? ', aproximada' : ''));
            return partes.join(' · ');
        },

        // Lleva el mapa hasta el repartidor
        verRepartidor(r) {
            if (r.lat === null || !mapa) return;
            this.seleccionado = null;
            this.dibujar();
            var z = Math.max(mapa.map.getZoom(), 15);
            if (reducido) mapa.map.setView([r.lat, r.lng], z);
            else mapa.map.flyTo([r.lat, r.lng], z, { duration: 0.6 });
            if (!pantallaAncha()) this.$refs.mapa.scrollIntoView({ block: 'start', behavior: reducido ? 'auto' : 'smooth' });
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

        // Si hay ruta, se encuadra la ruta; si no, todo lo que tiene ubicación. Y los repartidores que se ven en vivo
        enMapaParaEncuadrar() {
            var self = this;
            var lista = this.ruta.length ? this.ruta : this.otros;
            var puntos = lista.map(function (p) { return [p.lat, p.lng]; });
            this.repartidoresVivo.forEach(function (r) {
                if (r.lat !== null && !self.sinSenal(r)) puntos.push([r.lat, r.lng]);
            });
            return puntos;
        },

        // Lleva el punto a la franja del mapa que queda libre arriba de la ficha.
        verArriba(lat, lng, zoom) {
            var m = mapa.map;
            var tam = m.getSize();
            var y = tam.y * 0.3;
            var ficha = this.$refs.ficha;
            if (ficha) {
                var libre = ficha.getBoundingClientRect().top - m.getContainer().getBoundingClientRect().top;
                y = Math.min(y, Math.max(32, libre / 2));
            }
            // El centro del mapa queda más abajo que el punto. "Abajo" es en la pantalla: si el mapa está girado,
            // enMapa() lo pasa a la dirección que le corresponde en el mapa
            var baja = mapa.enMapa(L.point(0, tam.y / 2 - y));

            // El mapa tiene límites: si a este acercamiento no puede bajar tanto, se acerca más.
            var z = zoom || m.getZoom();
            if (z < 15 && !cabeLaVista(m, m.project([lat, lng], z).add(baja), z)) z = 15;

            var centro = m.unproject(m.project([lat, lng], z).add(baja), z);
            if (reducido) m.setView(centro, z);
            else m.flyTo(centro, z, { duration: 0.6 });
        },

        // ¿La ficha tapa este punto del mapa?
        tapado(lat, lng) {
            var ficha = this.$refs.ficha;
            if (!ficha) return false;
            var m = mapa.map;
            var base = m.getContainer().getBoundingClientRect();
            var caja = ficha.getBoundingClientRect();
            var punto = m.latLngToContainerPoint([lat, lng]);
            var x = base.left + punto.x;
            var y = base.top + punto.y;
            return x > caja.left - 24 && x < caja.right + 24 && y > caja.top - 28;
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

        // enFicha: la ficha ya muestra aparte cómo va el envío del cobro
        detalle(p, enFicha) {
            var partes = [];
            // Por calle si la ruta ya está calculada; si no, en línea recta
            if (p.km_calle !== null && p.km_calle !== undefined) partes.push(MapaEncarbox.km1(p.km_calle * 1000) + ' por calle');
            else if (p.km !== null) partes.push(MapaEncarbox.km1(p.km * 1000));
            // Con la promoción con la que se cobró o, sin cobrar, la que está encendida (App\Services\Promociones)
            if (p.monto !== null) partes.push(MapaEncarbox.bs(p.monto) + (p.promocion_cobro ? ' con «' + p.promocion_cobro + '»' : ''));
            else if (p.sugerido !== null) partes.push('Sugerido ' + MapaEncarbox.bs(p.sugerido) + (p.promocion ? ' con «' + p.promocion + '»' : ''));
            partes.push(p.repartidor ? p.repartidor : 'Sin repartidor');
            if (p.sin_fecha) partes.push('Sin fecha');
            if (p.entregado) partes.push('Entregado ' + p.entregado);
            if (p.recogido) partes.push('Recogido ' + p.recogido);
            if (p.atrasado) partes.push('Atrasado');
            if (p.telefono) partes.push(p.telefono);
            if (p.envio_alerta && !enFicha) partes.push('Cobro sin enviar');
            // El vencido ya lo dice su estado ("Pago vencido")
            if (p.cobro_alerta === 'por_vencer' && !enFicha) partes.push('Cobro por vencer');
            return partes.join(' · ');
        },

        seleccionar(id, desdeLista) {
            var self = this;
            this.seleccionado = id;
            this.dibujar();

            var p = this.actual;
            if (!p) return;

            // Con la ficha ya dibujada, se acomoda el mapa para que no tape el punto elegido.
            this.$nextTick(function () {
                // Entregado con su lugar guardado a más de 100 m: se ven los dos puntos, el del cliente y dónde se dejó
                if (p.lat !== null && p.lugar && p.lugar.metros > 100 && (self.verEntregados || p.estado !== 'entregado')) {
                    var ficha = self.$refs.ficha;
                    var tapa = ficha ? ficha.getBoundingClientRect().height + 24 : 40;
                    mapa.map.fitBounds(L.latLngBounds([[p.lat, p.lng], [p.lugar.lat, p.lugar.lng]]), {
                        paddingTopLeft: [40, 40], paddingBottomRight: [40, tapa], maxZoom: 16, animate: !reducido,
                    });
                } else if (p.lat !== null) {
                    if (desdeLista !== false) {
                        self.verArriba(p.lat, p.lng, Math.max(mapa.map.getZoom(), 15));
                    } else if (self.tapado(p.lat, p.lng)) {
                        // Tocado en el mapa: solo se mueve si quedó debajo de la ficha.
                        self.verArriba(p.lat, p.lng);
                    }
                }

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

        // Texto del botón de cobro según en qué quedó el paquete (lo decide el sistema)
        textoCobrar(p) { return p.cobrar_texto || 'Cobrar'; },

        // El sistema envía (o reenvía) el cobro por WhatsApp
        async enviarCobro(id) {
            if (this.enviando) return;

            this.enviando = true;
            try {
                await this.$wire.enviarCobro(id);
                await this.cargar();
            } finally {
                this.enviando = false;
            }
        },

        // Al abrir WhatsApp para enviarlo a mano, el cobro queda anotado como enviado
        async cobroAMano(id) {
            await this.$wire.cobroEnviadoAMano(id);
            await this.cargar();
        },

        // Opciones del selector de la ficha: sin repartidor (0), los usuarios activos y, si hace falta, el actual
        opcionesRepartidor(p) {
            var lista = [{ id: 0, nombre: 'Sin repartidor' }].concat(this.repartidores);
            var falta = p && p.repartidor_id !== null && !this.repartidores.some(function (r) { return r.id === p.repartidor_id; });
            if (falta) lista.push({ id: p.repartidor_id, nombre: p.repartidor || 'Usuario inactivo' });
            return lista;
        },

        async asignar(id, valor) {
            var repartidorId = parseInt(valor, 10);
            var p = this.paquetes.find(function (q) { return q.id === id; });
            if (p && p.tipo === 'recojo') await this.$wire.asignarRecojo(p.recojo, repartidorId > 0 ? repartidorId : null);
            else await this.$wire.asignar(id, repartidorId > 0 ? repartidorId : null);
            await this.cargar();
        },

        // "Recogido": los paquetes de un vendedor. Llega después del "Sí" de la ficha, porque no se deshace
        async marcarRecogido(id) {
            this.confirmarRecogido = false;
            var p = this.paquetes.find(function (q) { return q.id === id; });
            if (!p) return;
            var ok = await this.$wire.recogido(p.recojo);
            await this.cargar();
            if (ok) this.seleccionar(id, false);
        },

        // Asigna de una vez todos los "por entregar" de la lista que no tienen repartidor
        async asignarTodos() {
            var ids = this.sinAsignar.map(function (p) { return p.id; });
            if (!ids.length || this.repartidorMasivo === '' || this.asignando) return;

            this.asignando = true;
            try {
                await this.$wire.asignarVarios(ids, parseInt(this.repartidorMasivo, 10));
                this.repartidorMasivo = '';
                await this.cargar();
            } finally {
                this.asignando = false;
            }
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
            var p = this.paqueteUbicando;
            this.ubicando = null;
            // Un recojo: la ubicación es del vendedor y queda para sus siguientes recojos
            var ok = p && p.tipo === 'recojo'
                ? await this.$wire.ubicarRecojo(p.recojo, ll.lat, ll.lng)
                : await this.$wire.ubicar(id, ll.lat, ll.lng);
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
