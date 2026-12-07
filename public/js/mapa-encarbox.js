/*
 * Mapa Encarbox: mapa de Cochabamba con datos propios (OpenStreetMap),
 * la oficina marcada y anillos de distancia para el precio del domicilio.
 *
 * Uso:
 *   MapaEncarbox.crear(elemento, { oficina: {lat, lng}, anillos: [{hasta_km, precio}], fuera: 'coordinar', cobertura: 10 })
 *     .then(function (mapa) { ... });
 *
 * Con "cobertura" (km por calle) los anillos son de referencia para la tarifa por tramos
 * (App\Services\TarifaDomicilio::anillosReferencia): hay uno por tramo, dibujado más o menos donde
 * termina (el mapa mide en línea recta y el precio sale de la distancia por calle), y dice hasta
 * qué kilómetro por calle llega ("km_calle") y su precio.
 */
window.MapaEncarbox = (function () {
    'use strict';

    var cache = {};

    function cargarDatos(url) {
        if (!cache[url]) {
            cache[url] = fetch(url, { credentials: 'same-origin' })
                .then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .catch(function (e) {
                    delete cache[url];
                    throw e;
                });
        }
        return cache[url];
    }

    var nfKm1 = new Intl.NumberFormat('es-BO', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    var nfKm2 = new Intl.NumberFormat('es-BO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var nfNum = new Intl.NumberFormat('es-BO', { maximumFractionDigits: 2 });

    function km1(m) { return nfKm1.format(m / 1000) + ' km'; }
    function km2(m) { return nfKm2.format(m / 1000) + ' km'; }
    // Kilómetros (no metros) con hasta 2 decimales, sin ceros de más: "4 km", "4,8 km", "4,04 km". Es como los
    // escribe TarifaDomicilio::km, así una distancia nunca parece de otro tramo (4,04 no se lee "4,0")
    function km(k) { return nfNum.format(k) + ' km'; }
    function bs(v) { return 'Bs ' + nfNum.format(v); }
    function rad(d) { return d * Math.PI / 180; }

    function distancia(a, b) {
        var R = 6371008.8, p1 = rad(a.lat), p2 = rad(b.lat), dp = p2 - p1, dl = rad(b.lng - a.lng);
        var h = Math.sin(dp / 2) * Math.sin(dp / 2) + Math.cos(p1) * Math.cos(p2) * Math.sin(dl / 2) * Math.sin(dl / 2);
        return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)));
    }

    function destino(lat, lng, rumbo, d) {
        var R = 6371008.8, br = rad(rumbo), p1 = rad(lat), l1 = rad(lng), dr = d / R;
        var p2 = Math.asin(Math.sin(p1) * Math.cos(dr) + Math.cos(p1) * Math.sin(dr) * Math.cos(br));
        var l2 = l1 + Math.atan2(Math.sin(br) * Math.sin(dr) * Math.cos(p1), Math.cos(dr) - Math.sin(p1) * Math.sin(p2));
        return L.latLng(p2 * 180 / Math.PI, l2 * 180 / Math.PI);
    }

    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function dec(a) {
        var out = new Array(a.length / 2), la = 0, lo = 0;
        for (var i = 0, j = 0; i < a.length; i += 2, j++) {
            la += a[i];
            lo += a[i + 1];
            out[j] = L.latLng(la / 1e5, lo / 1e5);
        }
        return out;
    }

    // Lo más cerca que se acerca (5 de diciembre, a pedido de Franz: hasta 17 se veía una cuadra; pidió más, y después
    // «aún más»: con 21, la puerta de una casa).
    // Los datos propios tienen la precisión de un metro y Mapbox llega a 22, así que los dos aguantan.
    var MAX_ZOOM = 21;

    var CLASES = ['minor', 'tertiary', 'secondary', 'primary', 'trunk'];
    var ANCHO = {
        minor: [0.4, 0.55, 0.8, 1.5, 2.8, 5, 9],
        tertiary: [0.6, 0.9, 1.4, 2.4, 4, 6.5, 11],
        secondary: [0.8, 1.1, 1.8, 3, 4.8, 7.5, 12.5],
        primary: [1, 1.4, 2.2, 3.4, 5.4, 8.5, 14],
        trunk: [1.2, 1.7, 2.6, 4, 6.2, 9.5, 15]
    };
    var ANCHO_RIO = {
        river: [1, 1.2, 1.6, 2.2, 3, 4, 5],
        canal: [0.4, 0.5, 0.8, 1.1, 1.6, 2.2, 3],
        stream: [0.4, 0.5, 0.7, 1, 1.4, 2, 2.6]
    };
    var TIPO = { city: 'Municipio', town: 'Localidad', suburb: 'Zona', neighbourhood: 'Barrio', quarter: 'Barrio', village: 'Comunidad' };

    function crear(el, opciones) {
        var o = Object.assign({
            datos: '/mapa/cochabamba.json',
            oficina: null,
            anillos: [],
            fuera: 'coordinar',
            cobertura: null,
            // Km en línea recta que se ven al abrir (y con el botón de la oficina) cuando no hay anillos
            radio: null,
            limites: true,
            distritos: false,
            alTocar: null,
            // El botón de pantalla completa (5 de diciembre, a pedido de Franz). true: agranda el mapa; un elemento:
            // agranda ese (el mapa con lo que lleva encima, como la ficha del Mapa de domicilios); false: sin botón
            pantallaCompleta: true
        }, opciones || {});

        el.classList.add('mapa-encarbox');
        el.innerHTML = '';
        var cont = document.createElement('div');
        el.appendChild(cont);
        var aviso = document.createElement('div');
        aviso.className = 'me-cargando';
        aviso.textContent = 'Cargando el mapa…';
        el.appendChild(aviso);

        if (!window.L) {
            aviso.textContent = 'No se pudo cargar Leaflet. Revisa public/vendor/leaflet.';
            return Promise.reject(new Error('Leaflet no está cargado'));
        }

        return cargarDatos(o.datos).then(function (G) {
            aviso.remove();
            return construir(el, cont, G, o);
        }, function (e) {
            aviso.textContent = 'No se pudo cargar el mapa. Recarga la página.';
            throw e;
        });
    }

    // leaflet-rotate recalcula cada lienzo y cada dibujo vectorial (la ruta, las zonas) en cada paso del giro. A mitad
    // de un gesto de dos dedos eso los descoloca: los trazos siguen medidos con el acercamiento y el origen de antes
    // del gesto (Leaflet los vuelve a medir recién al terminar) y el recálculo los deja corridos hasta soltar. Se veía
    // la ruta arrastrándose respecto de las paradas y del fondo. Por eso, mientras cambia el acercamiento, al girar no
    // se recalculan: giran con su panel, como una imagen, y Leaflet los acomoda solo al terminar.
    // Se cambia la clase de Leaflet una sola vez; vale para todos los lienzos y dibujos de la página
    function cuidarDibujosAlGirar() {
        var P = L.Renderer.prototype;
        if (P._ebCuidaElGiro) return;
        P._ebCuidaElGiro = true;
        var deAntes = P.getEvents;
        L.Renderer.include({
            getEvents: function () {
                var e = deAntes.call(this), alGirar = e.rotate, yo = this;
                if (alGirar) {
                    e.rotate = function () {
                        if (yo._map && yo._map._ebEnZoom) return;
                        alGirar.call(yo);
                    };
                }
                return e;
            }
        });
    }

    /* ---------- mapa liviano ---------- */
    // Mapa liviano (7 de diciembre, a pedido de Franz: en su Honor X7b, de pantalla muy fina y gráficos modestos, el
    // mapa tardaba tanto que Mapbox no llegaba a cargar, y al acercar o alejar se trababa, también el simple; en otro
    // celular más simple andaba bien). Los dos mapas se dibujan con más puntos que los de la pantalla: el propio, al
    // doble (lo hace Leaflet en las pantallas finas), y el de Mapbox, a la finura de la pantalla (casi el triple en ese
    // celular). Si dibujar el mapa propio o cargar Mapbox tarda mucho, se baja la nitidez: el propio a un punto por
    // punto y Mapbox a 1,5. Se ve apenas menos nítido y dibuja de 2 a 4 veces menos. Este navegador lo recuerda
    // (borrar los datos del sitio lo vuelve a medir). Donde anda bien, no cambia nada
    var CLAVE_LIVIANO = 'encarbox-mapa-liviano';
    // Lo que se considera lento: un dibujo del mapa propio (en una computadora tarda unos pocos milisegundos) y la
    // carga de Mapbox (con buena conexión, 2 o 3 segundos)
    var DIBUJO_LENTO_MS = 60, CARGA_LENTA_MS = 12000;
    var FINURA_MAPBOX_LIVIANO = 1.5;
    var finuraReal = window.devicePixelRatio || 1;
    var liviano = (function () { try { return localStorage.getItem(CLAVE_LIVIANO) === '1'; } catch (e) { return false; } })();

    // Mapbox no tiene una opción para la finura: la lee de window.devicePixelRatio cada vez que dibuja o cambia de
    // tamaño. En modo liviano se le da otra (al resto de la página no le cambia nada: Leaflet la leyó al cargar)
    function toparFinura() {
        // Para los estilos: en liviano, Mi ruta apaga sus animaciones (mi-ruta.css)
        if (liviano) document.documentElement.classList.add('eb-mapa-liviano');
        if (!liviano || finuraReal <= FINURA_MAPBOX_LIVIANO) return;
        try {
            Object.defineProperty(window, 'devicePixelRatio', { configurable: true, get: function () { return FINURA_MAPBOX_LIVIANO; } });
        } catch (e) { /* el navegador no deja: queda como estaba */ }
    }
    toparFinura();

    function ponerLiviano(motivo) {
        if (liviano) return;
        liviano = true;
        try { localStorage.setItem(CLAVE_LIVIANO, '1'); } catch (e) { /* sin permiso para guardar: vale para esta vez */ }
        toparFinura();
        console.info('Mapa: modo liviano (' + motivo + ')');
        // Cada mapa de la página se vuelve a dibujar con menos puntos
        window.dispatchEvent(new CustomEvent('encarbox-mapa-liviano'));
    }

    // Los lienzos de Leaflet: lo mismo que su _update (Leaflet 1.9), pero con la escala del modo liviano. Si no, al
    // doble en las pantallas finas, como siempre
    function lienzosLivianos() {
        var P = L.Canvas.prototype;
        if (P._ebLiviano) return;
        P._ebLiviano = true;
        L.Canvas.include({
            _update: function () {
                if (this._map._animatingZoom && this._bounds) return;
                L.Renderer.prototype._update.call(this);
                var b = this._bounds, caja = this._container, t = b.getSize(),
                    m = liviano ? 1 : (L.Browser.retina ? 2 : 1);
                L.DomUtil.setPosition(caja, b.min);
                caja.width = m * t.x;
                caja.height = m * t.y;
                caja.style.width = t.x + 'px';
                caja.style.height = t.y + 'px';
                if (m !== 1) this._ctx.scale(m, m);
                this._ctx.translate(-b.min.x, -b.min.y);
                this.fire('update');
            }
        });
    }

    // Mide los primeros dibujos completos de un lienzo. Si dos tardan mucho, pasa a liviano. Deja de medir enseguida
    function vigilarDibujo(r) {
        if (liviano) return;
        var deAntes = r._redraw, lentos = 0, medidos = 0, listo = false;
        // No se devuelve el _redraw de antes al terminar: otro (el diagnóstico) pudo envolver a este
        r._redraw = function () {
            if (listo) return deAntes.apply(this, arguments);
            var t0 = performance.now();
            deAntes.apply(this, arguments);
            var dt = performance.now() - t0;
            // Un dibujo de un pedacito (al tocar una línea) no cuenta
            if (dt < 2) return;
            medidos++;
            if (dt > DIBUJO_LENTO_MS) lentos++;
            if (lentos >= 2) ponerLiviano('el mapa tardó ' + Math.round(dt) + ' ms en dibujarse');
            if (liviano || medidos >= 8) listo = true;
        };
    }

    function construir(el, cont, G, o) {
        // Hasta dónde se ve al abrir, en km en línea recta, cuando no hay anillos (o.radio; si no, 6 km)
        var RADIO = parseFloat(o.radio) > 0 ? Math.min(parseFloat(o.radio), 60) : 6;
        var OFI = o.oficina ? L.latLng(o.oficina.lat, o.oficina.lng) : L.latLng(G.ofi[0], G.ofi[1]);
        var bb = G.bbox;
        var reducido = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        var T = {};
        function leerTema() {
            var cs = getComputedStyle(el);
            var v = function (n) { return cs.getPropertyValue(n).trim(); };
            T = {
                roadLo: v('--me-road-lo'), roadCase: v('--me-road-case'), roadCaseMajor: v('--me-road-case-major'),
                road: {
                    minor: v('--me-road-minor'), tertiary: v('--me-road-tertiary'), secondary: v('--me-road-secondary'),
                    primary: v('--me-road-primary'), trunk: v('--me-road-trunk')
                },
                water: v('--me-water'), waterway: v('--me-waterway'), park: v('--me-park'),
                limite: v('--me-limite'), distrito: v('--me-distrito'),
                mask: v('--me-mask'), maskOp: parseFloat(v('--me-mask-op')) || 0.6, fillOp: parseFloat(v('--me-fill-op')) || 0.15,
                hl: v('--me-hl'), hlCase: v('--me-hl-case'), ink: v('--me-ink'), ink2: v('--me-ink-2'), ink3: v('--me-ink-3'),
                panel: v('--me-panel'), line: v('--me-line'),
                z: [1, 2, 3, 4, 5].map(function (i) { return v('--me-z' + i); })
            };
        }
        leerTema();

        // El giro lo hace el complemento leaflet-rotate (public/vendor/leaflet-rotate). La página lo carga solo
        // si está encendido en "Uso de mapas": sin él, el mapa queda como siempre, con el norte arriba
        var GIRA = typeof L.Map.prototype.setBearing === 'function' && !!L.Browser.any3d;

        // Cuánto se resiste el mapa cuando se lo arrastra más allá de sus límites (1 sería un tope duro)
        var FRENO_EN_EL_BORDE = 0.85;

        var map = L.map(cont, L.extend({
            zoomControl: false, minZoom: 11, maxZoom: MAX_ZOOM, zoomSnap: 1,
            maxBounds: L.latLngBounds([bb[0] - 0.06, bb[1] - 0.1], [bb[2] + 0.06, bb[3] + 0.1]),
            maxBoundsViscosity: FRENO_EN_EL_BORDE, zoomAnimation: !reducido, fadeAnimation: !reducido
        }, GIRA ? {
            // Del complemento se usa el giro con dos dedos. Su rueda con Shift no gira en Chrome de Windows y su
            // brújula cambia de modo con cada toque: esas dos cosas son nuestras (mira "giro del mapa")
            rotate: true, touchRotate: true, shiftKeyRotate: false, rotateControl: false
        } : {}));
        GIRA = GIRA && !!map._rotate;
        if (GIRA) {
            // Mientras cambia el acercamiento (el gesto de dos dedos o la animación), los dibujos no se recalculan
            // al girar: mira cuidarDibujosAlGirar(). "moveend" está por si un cambio termina sin avisar "zoomend"
            map.on('zoomstart', function () { map._ebEnZoom = true; });
            map.on('zoomend moveend', function () { map._ebEnZoom = false; });
            cuidarDibujosAlGirar();
            // En un celular, Leaflet ya había encendido su propio "acercar con dos dedos" antes de que el complemento
            // pusiera el suyo (touchGestures, que acerca y gira), y los dos atendían el mismo gesto. Con el mapa girado,
            // el de Leaflet calcula mal hacia dónde correr el mapa y pelea con el otro: el fondo y la ruta saltaban
            // durante el gesto y se iban de lugar al soltar. Se apaga el de Leaflet, que quedó suelto (ya no es
            // map.touchZoom); el del complemento hace las dos cosas
            (map._handlers || []).forEach(function (h) {
                var deDosDedos = typeof h._onTouchStart === 'function' && typeof h._onTouchMove === 'function';
                if (deDosDedos && h !== map.touchGestures && h.enabled()) h.disable();
            });
            // Al apagarse, el de Leaflet le quita al mapa la clase que le dice al navegador "los dos dedos son del
            // mapa" (sin ella el celular agranda la página entera en vez de acercar el mapa): se vuelve a poner
            if (map.touchZoom && map.touchZoom.enabled()) L.DomUtil.addClass(map.getContainer(), 'leaflet-touch-zoom');
        }

        // Cuánto está girado el mapa, en grados: 0 es el norte arriba y crece en el sentido del reloj
        function giro() { return GIRA ? map.getBearing() : 0; }
        // Con el mapa girado, "abajo en la pantalla" no es "abajo en el mapa". Convierte un corrimiento en píxeles
        // de pantalla en el que hay que sumarle a un punto de map.project() para que se vea así
        function enMapa(p) {
            p = L.point(p);
            var g = giro();
            if (!g) return p;
            var r = -g * Math.PI / 180, c = Math.cos(r), sn = Math.sin(r);
            return L.point(p.x * c - p.y * sn, p.x * sn + p.y * c);
        }

        // Con el mapa girado, lo que entra en la pantalla ya no es un rectángulo derecho: se encuadra el círculo
        // que contiene a los puntos, que entra con cualquier giro. Vale para todas las páginas (usan map.fitBounds)
        var encuadreDirecto = map.fitBounds;
        if (GIRA) {
            map.fitBounds = function (limites, opciones) {
                var b = L.latLngBounds(limites);
                if (this.getBearing() && b.isValid()) {
                    var z = this.getZoom(), so = this.project(b.getSouthWest(), z), ne = this.project(b.getNorthEast(), z);
                    var c = so.add(ne).divideBy(2), r = so.distanceTo(ne) / 2;
                    b = L.latLngBounds(this.unproject(L.point(c.x - r, c.y + r), z), this.unproject(L.point(c.x + r, c.y - r), z));
                }
                return encuadreDirecto.call(this, b, opciones);
            };
        }
        map.attributionControl.setPrefix(false);
        map.attributionControl.addAttribution('<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap</a> · <a href="https://openmaptiles.org/" target="_blank" rel="noopener">© OpenMapTiles</a> · Distritos: Ciudatos Lab');
        L.control.zoom({ position: 'topright', zoomInTitle: 'Acercar', zoomOutTitle: 'Alejar' }).addTo(map);

        var BotonOficina = L.Control.extend({
            options: { position: 'topright' },
            onAdd: function () {
                var div = L.DomUtil.create('div', 'leaflet-bar');
                var b = L.DomUtil.create('button', 'me-oficina-btn', div);
                b.type = 'button';
                b.title = 'Volver a la oficina';
                b.setAttribute('aria-label', 'Volver a la oficina');
                L.DomEvent.disableClickPropagation(div);
                L.DomEvent.on(b, 'click', function () { encuadrar(); });
                return div;
            }
        });
        new BotonOficina().addTo(map);

        // ── Pantalla completa ──
        // El mapa (o lo que se pidió con pantallaCompleta) pasa a cubrir toda la ventana con CSS (.me-completa), por
        // debajo de las ventanas de Filament (z-index 40): así «Cobrar» o «Confirmar pago» se siguen viendo encima. Si el
        // navegador deja, además se pide la pantalla completa de verdad para toda la página (sin la barra del navegador):
        // de un elemento solo, esas ventanas, que están en otro lado de la página, no se verían.
        // Se sale con el mismo botón, Escape o el gesto de atrás del celular (por eso deja una marca en el historial).
        var completa = { abierta: false, boton: null, caja: null };
        var htmlRaiz = document.documentElement;
        var completaQuieta = function () { setTimeout(function () { map.invalidateSize(); }, 60); };
        var completaBoton = function () {
            if (!completa.boton) return;
            var t = completa.abierta ? 'Salir de pantalla completa' : 'Pantalla completa';
            completa.boton.title = t;
            completa.boton.setAttribute('aria-label', t);
            completa.boton.setAttribute('aria-pressed', completa.abierta ? 'true' : 'false');
            completa.boton.innerHTML = completa.abierta
                ? '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 4v5H4"/><path d="M15 4v5h5"/><path d="M9 20v-5H4"/><path d="M15 20v-5h5"/></svg>'
                : '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 9V4h5"/><path d="M20 9V4h-5"/><path d="M4 15v5h5"/><path d="M20 15v5h-5"/></svg>';
        };
        var completaCerrarYa = function () {
            if (!completa.abierta) return;
            completa.abierta = false;
            completa.caja.classList.remove('me-completa');
            htmlRaiz.classList.remove('me-completa-abierta');
            if (document.fullscreenElement === htmlRaiz && document.exitFullscreen) {
                document.exitFullscreen().catch(function () { /* ya estaba fuera */ });
            }
            completaBoton();
            completaQuieta();
        };
        var completaCerrar = function () {
            if (!completa.abierta) return;
            // Si dejó su marca en el historial, se sale yendo atrás (popstate la cierra): así el gesto de atrás
            // que venga después no se come una página
            if (history.state && history.state.ebMapaCompleto) history.back();
            else completaCerrarYa();
        };
        var completaAbrir = function () {
            if (completa.abierta) return;
            completa.abierta = true;
            completa.caja.classList.add('me-completa');
            htmlRaiz.classList.add('me-completa-abierta');
            try { history.pushState(Object.assign({}, history.state || {}, { ebMapaCompleto: true }), ''); } catch (e) { /* sin historial */ }
            if (htmlRaiz.requestFullscreen && !document.fullscreenElement) {
                htmlRaiz.requestFullscreen().catch(function () { /* el navegador no lo permite: queda la del CSS */ });
            }
            completaBoton();
            completaQuieta();
        };
        var completaAtras = function () { if (completa.abierta) completaCerrarYa(); };
        var completaTecla = function (e) { if (e.key === 'Escape' && completa.abierta) completaCerrar(); };
        // Escape (o el sistema) sacó la pantalla completa del navegador: el mapa vuelve a su lugar
        var completaFuera = function () { if (completa.abierta && !document.fullscreenElement) completaCerrar(); };

        if (o.pantallaCompleta) {
            completa.caja = o.pantallaCompleta.nodeType === 1 ? o.pantallaCompleta : el;
            var BotonCompleta = L.Control.extend({
                options: { position: 'topright' },
                onAdd: function () {
                    var div = L.DomUtil.create('div', 'leaflet-bar');
                    completa.boton = L.DomUtil.create('button', 'me-completa-btn', div);
                    completa.boton.type = 'button';
                    completaBoton();
                    L.DomEvent.disableClickPropagation(div);
                    L.DomEvent.on(completa.boton, 'click', function () { if (completa.abierta) completaCerrar(); else completaAbrir(); });
                    return div;
                }
            });
            new BotonCompleta().addTo(map);
            window.addEventListener('popstate', completaAtras);
            document.addEventListener('keydown', completaTecla);
            document.addEventListener('fullscreenchange', completaFuera);
        }

        // Con el giro, los paneles propios van dentro de los del complemento: los dibujos (calles, límites, zonas)
        // en el que gira; los textos y las marcas en el que no, para que se sigan leyendo derechos
        [['base', 210, true], ['limites', 300, true], ['zonas', 350, true], ['etiquetas', 450, false], ['marcas', 620, false]].forEach(function (p) {
            var pane = map.createPane(p[0], GIRA ? map.getPane(p[2] ? 'rotatePane' : 'norotatePane') : undefined);
            pane.style.zIndex = p[1];
            if (p[0] !== 'marcas') pane.style.pointerEvents = 'none';
        });
        // El complemento rehace cada lienzo en cada paso del giro, y el del mapa propio tiene decenas de miles de
        // calles: girar iría a los saltos. Mientras se gira, lo ya dibujado gira con su panel, como una imagen, y se
        // redibuja cuando el giro se queda quieto. Es lo mismo que hace Leaflet al arrastrar el mapa
        function calmarAlGirar(lienzo) {
            var deAntes = lienzo.getEvents, espera = null;
            lienzo.getEvents = function () {
                var e = deAntes.call(this), ya = e.rotate, yo = this;
                if (ya) {
                    e.rotate = function () {
                        clearTimeout(espera);
                        espera = setTimeout(function () { if (yo._map) ya.call(yo); }, 120);
                    };
                }
                return e;
            };
            return lienzo;
        }
        lienzosLivianos();
        var rBase = calmarAlGirar(L.canvas({ pane: 'base', padding: 0.4 }));
        var rLim = calmarAlGirar(L.canvas({ pane: 'limites', padding: 0.4 }));
        vigilarDibujo(rBase);
        var rZonas = L.svg({ pane: 'zonas', padding: 0.5 });

        function op(x) { return L.extend({ interactive: false }, x); }

        /* ---------- mapa base ---------- */
        var parques = L.polygon(G.parks.map(function (p) { return p.map(dec); }), op({ renderer: rBase, stroke: false, fillOpacity: 1 })).addTo(map);
        var agua = L.polygon(G.water.map(function (p) { return p.map(dec); }), op({ renderer: rBase, stroke: false, fillOpacity: 1 })).addTo(map);
        var rios = {};
        ['stream', 'canal', 'river'].forEach(function (c) {
            if (G.waterways[c]) rios[c] = L.polyline(G.waterways[c].map(dec), op({ renderer: rBase, lineCap: 'round', lineJoin: 'round' })).addTo(map);
        });
        var vias = {};
        CLASES.forEach(function (c) {
            var lineas = G.roads[c].map(dec);
            vias[c] = { lineas: lineas, borde: L.polyline(lineas, op({ renderer: rBase, lineCap: 'round', lineJoin: 'round', smoothFactor: 1.2 })).addTo(map) };
        });
        CLASES.forEach(function (c) {
            vias[c].relleno = L.polyline(vias[c].lineas, op({ renderer: rBase, lineCap: 'round', lineJoin: 'round', smoothFactor: 1.2 })).addTo(map);
        });

        var limites = L.polyline([].concat.apply([], G.municipios.map(function (m) { return m.l.map(dec); })), op({ renderer: rLim, dashArray: '7 6', opacity: 0.9 }));
        var distritos = L.polyline([].concat.apply([], G.distritos.map(function (d) { return d.l.map(dec); })), op({ renderer: rLim, dashArray: '2 4', opacity: 0.9 }));
        var distritosEt = L.layerGroup(G.distritos.map(function (d) {
            return L.marker(d.c, {
                icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: '<span class="me-lbl me-lbl-distrito" style="transform:translate(-50%,-50%)">D-' + d.n + '</span>' }),
                interactive: false, keyboard: false, pane: 'etiquetas'
            });
        }));
        if (o.limites) limites.addTo(map);
        if (o.distritos) { distritos.addTo(map); distritosEt.addTo(map); }

        function estiloBase() {
            var z = map.getZoom(), i = Math.max(0, Math.min(6, z - 11));
            // Más allá de 17 las tablas no siguen: cada paso más cerca, las calles y los ríos el doble de anchos
            // (una calle mide lo mismo en metros, y a cada paso un metro ocupa el doble en la pantalla)
            var mas = z > 17 ? Math.pow(2, z - 17) : 1;
            parques.setStyle({ fillColor: T.park });
            agua.setStyle({ fillColor: T.water });
            Object.keys(rios).forEach(function (c) {
                rios[c].setStyle({ color: T.waterway, weight: ANCHO_RIO[c][i] * mas, opacity: c === 'river' ? 1 : 0.85 });
            });
            CLASES.forEach(function (c) {
                var w = ANCHO[c][i] * mas;
                var bajo = c === 'minor' ? z <= 13 : z <= 12;
                vias[c].borde.setStyle({ color: bajo ? T.roadLo : (c === 'minor' ? T.roadCase : T.roadCaseMajor), weight: bajo ? w : w + 2, opacity: 1 });
                vias[c].relleno.setStyle({ color: T.road[c], weight: w, opacity: bajo ? 0 : 1 });
            });
            limites.setStyle({ color: T.limite, weight: z >= 14 ? 1.6 : 1.2 });
            distritos.setStyle({ color: T.distrito, weight: 1.1 });
        }

        /* ---------- etiquetas (solo las visibles) ---------- */
        var ETQ = G.etiquetas, marcadores = new Array(ETQ.length);
        var capaEtq = L.layerGroup().addTo(map);
        // El ángulo con que se escribe el nombre de una calle: el de la calle más el giro del mapa, y nunca de cabeza
        function anguloDe(e) {
            var a = (((e[4] + giro()) % 360) + 360) % 360;
            if (a > 180) a -= 360;
            if (a > 90) a -= 180; else if (a < -90) a += 180;
            return Math.round(a * 10) / 10;
        }
        function icono(e) {
            var a = e[1] === 'road' ? anguloDe(e) : 0;
            var rot = a ? ' rotate(' + a + 'deg)' : '';
            return L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: '<span class="me-lbl me-lbl-' + e[1] + '" style="transform:translate(-50%,-50%)' + rot + '">' + esc(e[0]) + '</span>' });
        }
        function actualizarEtiquetas() {
            var z = map.getZoom(), b = map.getBounds().pad(0.25);
            for (var i = 0; i < ETQ.length; i++) {
                var e = ETQ[i], ver = e[5] <= z && b.contains([e[2], e[3]]);
                if (ver && !marcadores[i]) {
                    marcadores[i] = L.marker([e[2], e[3]], { icon: icono(e), interactive: false, keyboard: false, pane: 'etiquetas' });
                    capaEtq.addLayer(marcadores[i]);
                } else if (!ver && marcadores[i]) {
                    capaEtq.removeLayer(marcadores[i]);
                    marcadores[i] = null;
                }
            }
        }
        // Al girar el mapa, los nombres de calles que ya están dibujados toman su ángulo nuevo
        function girarEtiquetas() {
            for (var i = 0; i < ETQ.length; i++) {
                if (!marcadores[i] || ETQ[i][1] !== 'road') continue;
                var caja = marcadores[i].getElement(), texto = caja && caja.firstChild;
                if (texto) texto.style.transform = 'translate(-50%,-50%) rotate(' + anguloDe(ETQ[i]) + 'deg)';
            }
        }

        /* ---------- oficina ---------- */
        L.marker(OFI, {
            icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: '<span class="me-ofi"><span class="me-ofi-punto"></span><span class="me-ofi-txt">ENCARBOX</span></span>' }),
            interactive: false, keyboard: false, zIndexOffset: 1000
        }).addTo(map);

        /* ---------- anillos ---------- */
        // cobertura: km por calle de la tarifa por km. Con ella, los anillos son una referencia aproximada
        var zonas = { anillos: [], fuera: 'coordinar', cobertura: null };
        var capaZonas = L.layerGroup().addTo(map);

        function normalizarAnillos(lista) {
            var arr = Array.isArray(lista) ? lista : Object.values(lista || {});
            return arr
                .map(function (a) { return { km: parseFloat(a && a.hasta_km), bs: parseFloat(a && a.precio), calle: parseFloat(a && a.km_calle) }; })
                .filter(function (a) { return isFinite(a.km) && a.km > 0 && isFinite(a.bs) && a.bs >= 0; })
                .sort(function (a, b) { return a.km - b.km; })
                .slice(0, 5);
        }
        function circulo(r) {
            var pts = [];
            for (var i = 0; i < 144; i++) pts.push(destino(OFI.lat, OFI.lng, i * 2.5, r));
            return pts;
        }
        function etiquetaZona(p, html, clase, color) {
            return L.marker(p, {
                icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: '<span class="me-anillo ' + (clase || '') + '"' + (color ? ' style="--c:' + color + '"' : '') + '><i></i>' + html + '</span>' }),
                // Por encima de los nombres de barrios y lugares, que van en el mismo panel y les escribían encima
                interactive: false, keyboard: false, pane: 'etiquetas', zIndexOffset: 10000
            });
        }
        function textoFuera() { return zonas.fuera === 'sin_cobertura' ? 'sin cobertura' : 'a coordinar'; }

        // Los letreros de los anillos, del más chico al más grande, y el de "más lejos": { casa: un punto de su anillo
        // (de ahí sale a cuántos píxeles de la oficina le toca), marca }
        var letreros = [], letreroFuera = null;
        // ¿Se pisan dos cajas? Cada una es su centro y su tamaño, en píxeles de la pantalla
        function sePisan(a, b) {
            return Math.abs(a.x - b.x) < (a.ancho + b.ancho) / 2 && Math.abs(a.y - b.y) < (a.alto + b.alto) / 2;
        }
        // Con el mapa alejado (o con muchos tramos) los anillos quedan tan cerca que sus letreros se pisaban entre
        // ellos y con el de la oficina. Cada letrero va sobre su anillo si entra; si no, baja lo justo para no pisar
        // a los de adentro: alejado del todo, quedan en fila, como una lista.
        // Van justo debajo de la oficina en la pantalla, y el de "más lejos" justo arriba, y no en un rumbo del
        // mapa: centrados con la oficina entran también en el mapa angosto del celular (iban un poco de costado, y
        // ahí el borde los cortaba), y con el mapa girado siguen uno debajo del otro
        function acomodarLetreros(e) {
            if (!letreros.length) return;
            // En un acercamiento animado se acomodan de entrada para el acercamiento al que va: llegan a su lugar
            // con la animación, y no de un salto cuando termina
            var z = e && e.type === 'zoomanim' ? e.zoom : map.getZoom();
            var ofi = map.project(L.latLng(OFI.lat, OFI.lng), z);
            // A cuántos píxeles de la oficina queda su anillo (no cambia con el giro)
            function radio(l) { return map.project(l.casa, z).distanceTo(ofi); }
            // Lo deja a (x, y) píxeles de la oficina en la pantalla: x a la derecha, y hacia abajo
            function poner(l, x, y) { l.marca.setLatLng(map.unproject(ofi.add(enMapa([x, y])), z)); }
            // El punto de la oficina con su letrero ("ENCARBOX"), que queda a su derecha
            var puestos = [{ x: 46, y: 0, ancho: 128, alto: 30 }];
            letreros.forEach(function (l) {
                var el = l.marca.getElement(), caja = el && el.firstChild;
                var c = { x: 0, y: radio(l), ancho: (caja && caja.offsetWidth) || 190, alto: ((caja && caja.offsetHeight) || 24) + 3 };
                for (var paso = 0; paso < 150 && puestos.some(function (o) { return sePisan(c, o); }); paso++) c.y += 2;
                poner(l, c.x, c.y);
                puestos.push(c);
            });
            if (letreroFuera) poner(letreroFuera, 0, -radio(letreroFuera));
        }

        function dibujarZonas() {
            capaZonas.clearLayers();
            letreros = [];
            letreroFuera = null;
            var an = zonas.anillos;
            if (!an.length) return;
            var circ = an.map(function (a) { return circulo(a.km * 1000); });
            var exterior = [[bb[0] - 0.4, bb[1] - 0.6], [bb[0] - 0.4, bb[3] + 0.6], [bb[2] + 0.4, bb[3] + 0.6], [bb[2] + 0.4, bb[1] - 0.6]];
            L.polygon([exterior, circ[circ.length - 1]], op({ renderer: rZonas, stroke: false, fillColor: T.mask, fillOpacity: T.maskOp })).addTo(capaZonas);
            an.forEach(function (a, i) {
                var forma = i === 0 ? [circ[0]] : [circ[i], circ[i - 1]];
                L.polygon(forma, op({ renderer: rZonas, stroke: false, fillColor: T.z[i], fillOpacity: T.fillOp * (0.75 + 0.3 * i) })).addTo(capaZonas);
            });
            an.forEach(function (a, i) {
                L.polygon(circ[i], op({ renderer: rZonas, fill: false, color: T.z[i], weight: 2.4, opacity: 1 })).addTo(capaZonas);
                // Con tramos por calle, el anillo dice hasta qué kilómetro por calle llega su tramo
                var texto = zonas.cobertura !== null
                    ? (isFinite(a.calle)
                        ? 'Hasta <b>' + nfNum.format(a.calle) + ' km</b> por calle · <b>' + bs(a.bs) + '</b>'
                        : 'Hasta <b>' + bs(a.bs) + '</b> aprox.')
                    : 'Hasta <b>' + nfNum.format(a.km) + ' km</b> · <b>' + bs(a.bs) + '</b>';
                var casa = L.latLng(destino(OFI.lat, OFI.lng, 180, a.km * 1000));
                letreros.push({ casa: casa, marca: etiquetaZona(casa, texto, '', T.z[i]).addTo(capaZonas) });
            });
            var ult = an[an.length - 1].km;
            var afuera = zonas.cobertura !== null
                ? 'Más de <b>' + nfNum.format(zonas.cobertura) + ' km por calle</b> · ' + textoFuera()
                : 'Más de <b>' + nfNum.format(ult) + ' km</b> · ' + textoFuera();
            // Arriba del último anillo: abajo están los letreros de los anillos, y con el mapa alejado se pisaban
            var lejos = L.latLng(destino(OFI.lat, OFI.lng, 0, ult * 1000 + 1100));
            letreroFuera = { casa: lejos, marca: etiquetaZona(lejos, afuera, 'fuera').addTo(capaZonas) };
            // Recién con el mapa ya ubicado se puede medir en la pantalla
            map.whenReady(acomodarLetreros);
        }
        // Al acercar o alejar cambia cuánto lugar hay entre un anillo y otro; al girar, dónde queda "abajo" en el mapa
        map.on('zoomanim zoom rotate', acomodarLetreros);
        function anillos(lista, fuera, cobertura) {
            zonas.anillos = normalizarAnillos(lista);
            zonas.fuera = fuera === 'sin_cobertura' ? 'sin_cobertura' : 'coordinar';
            zonas.cobertura = isFinite(parseFloat(cobertura)) ? parseFloat(cobertura) : null;
            dibujarZonas();
        }

        /* ---------- lugares y distancias ---------- */
        var LUG = G.lugares.map(function (l) { return { nombre: l[0], clase: l[1], ll: L.latLng(l[2], l[3]) }; });
        function lugarCercano(ll, maxMetros) {
            var mejor = null, md = Infinity;
            for (var i = 0; i < LUG.length; i++) {
                var d = distancia(ll, LUG[i].ll);
                if (d < md) { md = d; mejor = LUG[i]; }
            }
            return md <= (maxMetros || 1200) ? { nombre: mejor.nombre, tipo: TIPO[mejor.clase] || 'Barrio', metros: Math.round(md) } : null;
        }
        function info(ll) {
            var m = distancia(OFI, ll), anillo = null, precio = null;
            for (var i = 0; i < zonas.anillos.length; i++) {
                if (m <= zonas.anillos[i].km * 1000) { anillo = i + 1; precio = zonas.anillos[i].bs; break; }
            }
            return { metros: m, km: Math.round(m / 10) / 100, anillo: anillo, precio: precio, cerca: lugarCercano(ll) };
        }

        /* ---------- punto marcado ---------- */
        // linea: el recorrido por las calles ([[lat, lng], …]), que se dibuja desde la oficina; true (o nada), la
        // línea recta desde la oficina, para una distancia que sale de ella; false, solo el punto
        var capaPunto = L.layerGroup().addTo(map);
        var ATRIB_ORS = 'Ruta: <a href="https://openrouteservice.org/" target="_blank" rel="noopener">openrouteservice</a>';
        var ultimoPunto = null, marcaPunto = null;
        function punto(ll, texto, linea) {
            capaPunto.clearLayers();
            marcaPunto = null;
            ultimoPunto = ll ? [ll, texto, linea] : null;
            if (!ll) return;
            ll = L.latLng(ll);
            if (texto === undefined) {
                var i = info(ll);
                texto = km2(i.metros) + ' · ' + (i.precio === null ? textoFuera() : bs(i.precio));
            }
            if (Array.isArray(linea) && linea.length > 1) {
                // Con un borde del color de fondo, para que se lea encima de las calles de cualquier tipo de mapa.
                // La atribución la pide openrouteservice cuando se muestra una ruta suya
                L.polyline(linea, op({ color: T.hlCase, weight: 7, opacity: 0.9, lineCap: 'round', lineJoin: 'round' })).addTo(capaPunto);
                L.polyline(linea, op({ color: T.hl, weight: 4, opacity: 1, lineCap: 'round', lineJoin: 'round', attribution: ATRIB_ORS })).addTo(capaPunto);
            } else if (linea === undefined || linea === true) {
                L.polyline([OFI, ll], op({ color: T.hl, weight: 1.6, opacity: 0.85, dashArray: '4 6' })).addTo(capaPunto);
            }
            // "4,3 km por calle · Bs 20": cada parte por separado, para poder ponerlas en dos líneas si no entra
            var et = texto ? '<span class="me-pto-et">' + String(texto).split(' · ').map(function (x) { return '<span class="me-pto-l">' + esc(x) + '</span>'; }).join('<span class="me-pto-sep"> · </span>') + '</span>' : '';
            // Encima del letrero de la oficina (1000): cerca de ella, lo que se lee es lo del punto
            marcaPunto = L.marker(ll, {
                icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: '<span class="me-pto"><span class="me-pto-dot"></span>' + et + '</span>' }),
                interactive: false, keyboard: false, zIndexOffset: 1100
            }).addTo(capaPunto);
            acomodarEtiqueta();
        }
        // El letrero del punto, del lado en que entra entero en el mapa: a la derecha, si no a la izquierda, y si
        // tampoco (un celular angosto) en dos líneas. Se vuelve a mirar al mover, acercar o girar el mapa
        function acomodarEtiqueta() {
            var el = marcaPunto && marcaPunto.getElement();
            var pto = el && el.querySelector('.me-pto'), et = el && el.querySelector('.me-pto-et');
            if (!et) return;
            var caja = map.getContainer().getBoundingClientRect();
            var cabe = function () { var r = et.getBoundingClientRect(); return r.left >= caja.left + 4 && r.right <= caja.right - 4; };
            var formas = [[], ['me-pto-izq'], ['me-pto-dos'], ['me-pto-dos', 'me-pto-izq']];
            for (var i = 0; i < formas.length; i++) {
                pto.classList.remove('me-pto-izq', 'me-pto-dos');
                formas[i].forEach(function (c) { pto.classList.add(c); });
                if (cabe()) return;
            }
            // No entra de ningún modo: en dos líneas, del lado con más lugar
            var x = pto.querySelector('.me-pto-dot').getBoundingClientRect().left - caja.left;
            if (x < caja.width / 2) pto.classList.remove('me-pto-izq');
        }
        map.on('moveend zoomend rotate', acomodarEtiqueta);

        /* ---------- capas para otras páginas (paquetes, rutas) ---------- */
        var capas = {};
        function capa(nombre) {
            if (!capas[nombre]) capas[nombre] = L.layerGroup().addTo(map);
            return capas[nombre];
        }

        /* ---------- vista ---------- */
        function encuadrar(radioKm) {
            var r = (radioKm || (zonas.anillos.length ? zonas.anillos[zonas.anillos.length - 1].km : RADIO)) * 1000;
            var b = L.latLngBounds([destino(OFI.lat, OFI.lng, 0, r), destino(OFI.lat, OFI.lng, 90, r), destino(OFI.lat, OFI.lng, 180, r), destino(OFI.lat, OFI.lng, 270, r)]);
            // Es un círculo alrededor de la oficina: entra igual con el mapa girado
            encuadreDirecto.call(map, b, { padding: [18, 18], animate: !reducido });
        }
        function irA(ll, zoom) {
            var z = Math.max(map.getZoom(), zoom || 15);
            if (reducido) map.setView(ll, z); else map.flyTo(ll, z, { duration: 0.6 });
        }

        /* ---------- tema claro / oscuro ---------- */
        var alTema = [];
        function retemar() {
            leerTema();
            estiloBase();
            dibujarZonas();
            if (ultimoPunto) punto(ultimoPunto[0], ultimoPunto[1], ultimoPunto[2]);
            alTema.forEach(function (fn) { try { fn(T); } catch (e) { console.error(e); } });
        }
        var obs = new MutationObserver(retemar);
        obs.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        var ro = window.ResizeObserver ? new ResizeObserver(function () { map.invalidateSize(); }) : null;
        if (ro) ro.observe(el);

        map.on('zoomend', estiloBase);
        map.on('moveend', actualizarEtiquetas);
        map.on('click', function (e) { if (typeof o.alTocar === 'function') o.alTocar(e.latlng, info(e.latlng)); });

        /* ---------- tipos de mapa (Mapbox) ---------- */
        // Si el sistema tiene Mapbox encendido (window.EncarboxMapbox, lo pone PwaServiceProvider), el fondo
        // puede ser un mapa de Mapbox en vez del propio: calles u oscuro (y satélite, si algún día se vuelve a
        // configurar), a elegir con el botón de capas. Va debajo de todo lo nuestro (límites, zonas, marcas). El mapa propio queda a la vista hasta
        // que Mapbox termina de cargar y vuelve solo si Mapbox falla: nunca queda la pantalla sin mapa.
        var MB = window.EncarboxMapbox || null;
        var capaGL = null, glListo = false, tipo = 'simple', pedido = null, esperaGL = null, cargaMapboxMs = null;
        var botonTipos = null, menuTipos = null, controlMarca = null, nota = null, relojNota = null;
        var CLAVE_BASE = 'encarbox-mapa-base';
        // Si Mapbox rechaza la clave o un límite, este navegador deja de intentarlo solo por un rato: si no,
        // cada pantalla con mapa volvería a fallar y a mostrar el aviso. Elegir un tipo en el menú lo intenta igual
        var CLAVE_PAUSA = 'encarbox-mapbox-pausa', MINUTOS_DE_PAUSA = 30;
        // Cuánto se espera a Mapbox antes de darlo por caído. Mientras tanto se ve el mapa propio, así que
        // esperar no molesta: con los datos del celular puede tardar
        var ESPERA_MAPBOX = 30000;
        var TIPOS = [['calles', 'Calles'], ['oscuro', 'Oscuro'], ['satelite', 'Satélite']].filter(function (t) {
            return MB && MB.estilos && MB.estilos[t[0]];
        }).concat([['simple', 'Simple']]);
        var ATRIB_MB = '<a href="https://www.mapbox.com/about/maps/" target="_blank" rel="noopener">© Mapbox</a> · <a href="https://www.mapbox.com/map-feedback/" target="_blank" rel="noopener">Mejorar este mapa</a>';
        var ATRIB_SAT = '<a href="https://www.maxar.com/" target="_blank" rel="noopener">© Maxar</a>';

        var paneMapbox = map.createPane('mapbox');
        paneMapbox.style.zIndex = 205;
        paneMapbox.style.pointerEvents = 'none';

        // Las capas del mapa propio, en el orden en que se dibujan
        var PROPIAS = [parques, agua].concat(Object.keys(rios).map(function (c) { return rios[c]; }));
        CLASES.forEach(function (c) { PROPIAS.push(vias[c].borde); });
        CLASES.forEach(function (c) { PROPIAS.push(vias[c].relleno); });
        PROPIAS.push(capaEtq);

        function basePropia(si) {
            PROPIAS.forEach(function (c) {
                if (si && !map.hasLayer(c)) c.addTo(map);
                if (!si && map.hasLayer(c)) map.removeLayer(c);
            });
            el.classList.toggle('me-detallado', !si);
            // Al volver, los nombres de calles traen el ángulo de cuando se quitaron: se ponen al giro de ahora
            if (si) { estiloBase(); actualizarEtiquetas(); girarEtiquetas(); }
        }

        function guardado() { try { return localStorage.getItem(CLAVE_BASE); } catch (e) { return null; } }
        function recordar(valor) { try { localStorage.setItem(CLAVE_BASE, valor); } catch (e) { /* sin permiso para guardar */ } }
        function olvidar() { try { localStorage.removeItem(CLAVE_BASE); } catch (e) { /* sin permiso para guardar */ } }
        function temaOscuro() { return document.documentElement.classList.contains('dark'); }
        function existe(id) { return TIPOS.some(function (t) { return t[0] === id; }); }
        function pausar() { try { localStorage.setItem(CLAVE_PAUSA, String(Date.now())); } catch (e) { /* sin permiso para guardar */ } }
        function reanudar() { try { localStorage.removeItem(CLAVE_PAUSA); } catch (e) { /* sin permiso para guardar */ } }
        function enPausa() {
            try {
                var desde = parseInt(localStorage.getItem(CLAVE_PAUSA), 10);
                return !!desde && Date.now() - desde < MINUTOS_DE_PAUSA * 60000;
            } catch (e) { return false; }
        }
        // Lo que la persona eligió en este navegador, o null si nunca eligió
        function eligio() { var g = guardado(); return g && existe(g) ? g : null; }
        // Quien no eligió sigue al tema del panel: claro → calles, oscuro → oscuro
        function tipoInicial() {
            var propio = eligio();
            if (propio) return propio;
            var porTema = temaOscuro() ? 'oscuro' : 'calles';
            return existe(porTema) ? porTema : TIPOS[0][0];
        }
        // Un tipo guardado que ya no se ofrece (el satélite se quitó el 16 de noviembre de 2026) se olvida, y con él
        // la pausa que pudo dejar su último intento: el mapa vuelve a seguir al tema del panel
        if (MB) {
            var guardadoViejo = guardado();
            if (guardadoViejo && !existe(guardadoViejo)) { olvidar(); reanudar(); }
        }

        // Un aviso corto sobre el mapa, que se va solo
        function avisar(texto) {
            if (!nota) {
                nota = L.DomUtil.create('div', 'me-nota', el);
                nota.setAttribute('role', 'status');
            }
            nota.textContent = texto;
            nota.hidden = false;
            clearTimeout(relojNota);
            relojNota = setTimeout(function () { if (nota) nota.hidden = true; }, 7000);
        }

        function atribuir() {
            map.attributionControl.removeAttribution(ATRIB_MB);
            map.attributionControl.removeAttribution(ATRIB_SAT);
            if (glListo && tipo !== 'simple') {
                map.attributionControl.addAttribution(ATRIB_MB);
                if (tipo === 'satelite') map.attributionControl.addAttribution(ATRIB_SAT);
            }
        }

        function pintarTipos() {
            if (!menuTipos) return;
            var actual = capaGL ? (pedido || tipo) : 'simple';
            Array.prototype.forEach.call(menuTipos.children, function (b) {
                var si = b.getAttribute('data-tipo') === actual;
                b.classList.toggle('me-tipo-actual', si);
                b.setAttribute('aria-pressed', si ? 'true' : 'false');
            });
        }
        function abrirTipos() { menuTipos.hidden = false; botonTipos.setAttribute('aria-expanded', 'true'); pintarTipos(); }
        function cerrarTipos() { if (menuTipos) { menuTipos.hidden = true; botonTipos.setAttribute('aria-expanded', 'false'); } }

        var archivos = {};
        function cargarGuion(src) {
            if (!archivos[src]) {
                archivos[src] = new Promise(function (bien, mal) {
                    var g = document.createElement('script');
                    g.src = src; g.onload = bien; g.onerror = function () { delete archivos[src]; mal(new Error('No cargó ' + src)); };
                    document.head.appendChild(g);
                });
            }
            return archivos[src];
        }
        function cargarEstilo(href) {
            if (document.querySelector('link[href="' + href + '"]')) return;
            var l = document.createElement('link');
            l.rel = 'stylesheet'; l.href = href;
            document.head.appendChild(l);
        }

        function quitarMapbox() {
            clearTimeout(esperaGL);
            if (controlMarca) { try { controlMarca.remove(); } catch (e) { /* ya no estaba */ } controlMarca = null; }
            if (capaGL) { try { map.removeLayer(capaGL); } catch (e) { /* ya no estaba */ } }
            capaGL = null; glListo = false; pedido = null; tipo = 'simple';
            paneMapbox.style.opacity = '';
            basePropia(true);
            lineasEnMapbox();
            atribuir();
            pintarTipos();
        }

        // Mapbox no respondió o rechazó el pedido: se sigue con el mapa propio y se dice. Lo que la persona
        // había elegido no se cambia: se vuelve a intentar la próxima vez que abra un mapa (o, si fue un
        // rechazo, cuando pase la pausa)
        function fallar(motivo) {
            quitarMapbox();
            avisar('No se pudo cargar el mapa de Mapbox. Se muestra el mapa simple.');
            console.warn('Mapa: se usa el mapa propio (' + motivo + ')');
        }

        // Le avisa al sistema que se creó un mapa de Mapbox: es lo que Mapbox cuenta como una carga
        function contarCarga() {
            // En una página de un cliente la carga la cuenta el servidor al dibujarla («Marcar en el mapa»)
            if (!MB.contar) return;
            var token = document.querySelector('meta[name="csrf-token"]');
            try {
                fetch(MB.contar, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.content : '', 'X-Requested-With': 'XMLHttpRequest' }
                }).catch(function () { /* si no llega, la cuenta oficial sigue siendo la de Mapbox */ });
            } catch (e) { /* un navegador sin fetch no llega hasta aquí */ }
        }

        // La marca de Mapbox tiene que verse en sus mapas. La dibuja su propia biblioteca, pero dentro de su
        // lienzo, que es más grande que el mapa y queda fuera de la vista: se pasa a un control de Leaflet,
        // encima de la atribución. Al quitar Mapbox, su biblioteca la retira sola
        function mostrarMarca(gl) {
            try {
                var marca = gl.getContainer().querySelector('a.mapboxgl-ctrl-logo');
                if (!marca || !marca.parentNode || controlMarca) return;
                var Marca = L.Control.extend({
                    options: { position: 'bottomright' },
                    onAdd: function () {
                        var caja = L.DomUtil.create('div', 'me-mapbox-marca');
                        caja.appendChild(marca.parentNode);
                        return caja;
                    }
                });
                controlMarca = new Marca();
                controlMarca.addTo(map);
            } catch (e) { console.error(e); }
        }

        // Con el giro, la capa de Mapbox no se gira como una imagen (sus letreros quedarían torcidos y las esquinas,
        // vacías): se le pasa el giro a Mapbox, que redibuja su mapa ya girado y con los nombres derechos. Para eso
        // su caja se coloca sin contar el giro (está fuera del panel que gira) y se rehacen las cuentas del
        // acercamiento animado, que en leaflet-mapbox-gl suponen el norte arriba. Sin el giro se usa tal cual
        var CapaQueGira = null;
        function capaMapbox(opciones) {
            if (!GIRA) return L.mapboxGL(opciones);
            if (!CapaQueGira) {
                var Base = L.MapboxGL;
                CapaQueGira = Base.extend({
                    // La esquina de arriba a la izquierda del mapa, en las coordenadas del panel principal (el que no gira)
                    _origen: function () { return this._map._getMapPanePos().multiplyBy(-1); },
                    _rumbo: function () { return -this._map.getBearing(); },
                    _initContainer: function () {
                        var caja = this._container = L.DomUtil.create('div', 'leaflet-gl-layer');
                        var t = this.getSize(), margen = this._map.getSize().multiplyBy(this.options.padding);
                        caja.style.width = t.x + 'px';
                        caja.style.height = t.y + 'px';
                        L.DomUtil.setPosition(caja, this._origen().subtract(margen));
                    },
                    getEvents: function () {
                        var e = Base.prototype.getEvents.call(this);
                        e.rotate = this._alGirar;
                        return e;
                    },
                    // Mapbox dibuja recién en el cuadro siguiente al pedido. Cuando el mapa se mueve desde una animación
                    // (la brújula, el enderezado solo, el impulso al soltar), las marcas y la ruta ya cambiaron en este
                    // cuadro y el fondo llegaría un cuadro tarde: se ve como si lo demás se arrastrara. Por eso aquí se
                    // dibuja en el momento. _render y _frame son internos de Mapbox GL 2.15 (el de public/vendor/mapbox):
                    // si no están o fallan, se pide el dibujo como siempre
                    _pedirDibujo: function () {
                        var gl = this._glMap;
                        if (gl._update) gl._update(); else gl.update();
                    },
                    _dibujarYa: function () {
                        var gl = this._glMap;
                        try {
                            if (typeof gl._render !== 'function') { this._pedirDibujo(); return; }
                            // El cuadro que Mapbox ya tenía pedido sobra: dibujaría lo mismo otra vez
                            if (gl._frame && gl._frame.cancel) { gl._frame.cancel(); gl._frame = null; }
                            gl._renderNextFrame = null;
                            gl._sourcesDirty = true;
                            gl._render(performance.now());
                        } catch (e) {
                            try { this._pedirDibujo(); } catch (e2) { /* Mapbox ya no está */ }
                        }
                    },
                    _alGirar: function () {
                        var gl = this._glMap;
                        // A mitad de un acercamiento animado el lienzo va estirado: se acomoda al terminar (_transitionEnd)
                        if (!gl || !this._map || this._map._animatingZoom) return;
                        this._transformGL(gl);
                        // Con dos dedos el giro llega junto con el acercamiento, que pide su propio dibujo (_pinchZoom)
                        if (this._zooming) this._pedirDibujo(); else this._dibujarYa();
                    },
                    _update: function () {
                        if (!this._map) return;
                        this._offset = this._origen();
                        if (this._zooming) return;
                        var t = this.getSize(), caja = this._container, gl = this._glMap,
                            margen = this._map.getSize().multiplyBy(this.options.padding);
                        L.DomUtil.setPosition(caja, this._origen().subtract(margen));
                        this._transformGL(gl);
                        var ancho = Math.round(t.x), alto = Math.round(t.y);
                        if (Math.round(gl.transform.width) !== ancho || Math.round(gl.transform.height) !== alto) {
                            caja.style.width = ancho + 'px';
                            caja.style.height = alto + 'px';
                            if (gl._resize) gl._resize(); else gl.resize();
                        } else this._dibujarYa();
                    },
                    _transformGL: function (gl) {
                        Base.prototype._transformGL.call(this, gl);
                        // Mapbox mide el giro al revés: su "rumbo" es hacia dónde apunta la parte de arriba
                        gl.transform.bearing = this._rumbo();
                    },
                    // Al acercar con animación, Leaflet estira el lienzo hasta que Mapbox dibuja el mapa nuevo. El punto
                    // que va a quedar en el centro (e.center) viaja al medio de la pantalla y todo crece desde ahí,
                    // esté el mapa girado o no
                    _animateZoom: function (e) {
                        var mapa = this._map, escala = mapa.getZoomScale(e.zoom), medio = mapa.getSize().divideBy(2);
                        var esquina = L.DomUtil.getPosition(this._container).add(mapa._getMapPanePos());
                        // Sin redondear: al acercar varios niveles de golpe, medio píxel de error se vería multiplicado
                        var centro = mapa.layerPointToContainerPoint(mapa.project(e.center).subtract(mapa.getPixelOrigin()));
                        L.DomUtil.setTransform(this._glMap._actualCanvas, medio.add(esquina.subtract(centro).multiplyBy(escala)).subtract(esquina), escala);
                    },
                    _transitionEnd: function () {
                        L.Util.requestAnimFrame(function () {
                            if (!this._map) return;
                            L.DomUtil.setTransform(this._glMap._actualCanvas, L.point(0, 0), 1);
                            this._glMap.once('moveend', L.Util.bind(function () { if (this._map) this._zoomEnd(); }, this));
                            this._glMap.jumpTo({ center: this._map.getCenter(), zoom: this._map.getZoom() - 1, bearing: this._rumbo() });
                        }, this);
                    }
                });
            }
            return new CapaQueGira(opciones);
        }

        function crearGL(id) {
            pedido = id;
            pintarTipos();
            var carpeta = '/vendor/mapbox/';
            cargarEstilo(carpeta + 'mapbox-gl.css');
            cargarGuion(carpeta + 'mapbox-gl.js')
                .then(function () { return cargarGuion(carpeta + 'leaflet-mapbox-gl.js'); })
                .then(function () {
                    // Mientras bajaban los archivos la persona pudo elegir el mapa simple, u otro pedido ya lo creó
                    if (capaGL || pedido === null) return;
                    if (!window.mapboxgl || !window.mapboxgl.supported() || !L.mapboxGL) throw new Error('este navegador no puede dibujarlo');

                    // Oculto hasta que termina de cargar: si no, se vería mezclado con el mapa propio
                    paneMapbox.style.opacity = '0';
                    var esta = capaGL = capaMapbox({
                        accessToken: MB.token, style: MB.estilos[pedido], pane: 'mapbox',
                        // Nuestro mapa es plano: sin esto los estilos nuevos de Mapbox vienen como globo
                        attributionControl: false, projection: 'mercator'
                    });
                    capaGL.addTo(map);
                    // Mapbox cuenta la carga al crear el mapa, llegue o no a dibujarse: aquí también
                    contarCarga();

                    var gl = capaGL.getMapboxMap(), desde = performance.now();
                    esperaGL = setTimeout(function () { if (capaGL === esta && !glListo) {
                        // Tardó tanto que se dejó: la próxima vez, liviano, para que llegue a cargar
                        ponerLiviano('Mapbox no cargó en ' + (ESPERA_MAPBOX / 1000) + ' s');
                        fallar('Mapbox tardó demasiado');
                    } }, ESPERA_MAPBOX);
                    gl.once('load', function () {
                        if (capaGL !== esta) return;
                        clearTimeout(esperaGL);
                        // Cargó bien: si venía en pausa por un rechazo anterior, ya no hace falta
                        reanudar();
                        glListo = true;
                        lineasEnMapbox();
                        // Cambiar de estilo (Calles, Oscuro, Satélite) borra lo agregado: se vuelve a poner
                        gl.on('style.load', function () { if (capaGL === esta && glListo) lineasEnMapbox(); });
                        cargaMapboxMs = performance.now() - desde;
                        if (performance.now() - desde > CARGA_LENTA_MS) ponerLiviano('Mapbox tardó ' + Math.round((performance.now() - desde) / 1000) + ' s en cargar');
                        tipo = pedido || tipo;
                        pedido = null;
                        basePropia(false);
                        paneMapbox.style.opacity = '';
                        mostrarMarca(gl);
                        atribuir();
                        pintarTipos();
                    });
                    gl.on('error', function (e) {
                        if (capaGL !== esta) return;
                        var err = (e && e.error) || {}, estado = err.status, texto = String(err.message || '');
                        // Una pieza suelta que falta (404) no es motivo para dejar Mapbox
                        if (estado === 404) return;
                        // 401, 403 y 429: Mapbox rechaza la clave o se pasó un límite. Ahí no hay mapa que valga
                        var rechazo = estado === 401 || estado === 403 || estado === 429 || /access token/i.test(texto);
                        if (rechazo) pausar();
                        if (!glListo || rechazo) fallar(texto || 'Mapbox no respondió');
                    });
                })
                .catch(function (e) { fallar((e && e.message) || 'no cargó'); });
        }

        // Al pasar a liviano (mira "mapa liviano"), este mapa se vuelve a dibujar con menos puntos: los lienzos propios
        // y, si está, el de Mapbox, que al cambiar de tamaño lee la finura nueva
        window.addEventListener('encarbox-mapa-liviano', function () {
            if (!map._loaded) return;
            [rBase, rLim].forEach(function (r) { if (r._map) r._update(); });
            if (capaGL && glListo) {
                try { var gl = capaGL.getMapboxMap(); if (gl._resize) gl._resize(); else gl.resize(); } catch (e) { /* Mapbox ya no está */ }
            }
        });

        function aplicar(id) {
            if (!MB || id === 'simple' || !MB.estilos[id]) { quitarMapbox(); return; }
            if (!capaGL) { crearGL(id); return; }
            if (glListo && id === tipo) { pintarTipos(); return; }
            // El mismo mapa de Mapbox con otro estilo: no cuenta como otra carga
            try { capaGL.getMapboxMap().setStyle(MB.estilos[id]); } catch (e) { fallar((e && e.message) || 'no cambió de estilo'); return; }
            if (glListo) { tipo = id; atribuir(); } else { pedido = id; }
            pintarTipos();
        }

        if (MB) {
            var ControlTipos = L.Control.extend({
                options: { position: 'topright' },
                onAdd: function () {
                    var caja = L.DomUtil.create('div', 'me-tipos');
                    var barra = L.DomUtil.create('div', 'leaflet-bar', caja);
                    botonTipos = L.DomUtil.create('button', 'me-tipos-btn', barra);
                    botonTipos.type = 'button';
                    botonTipos.title = 'Tipo de mapa';
                    botonTipos.setAttribute('aria-label', 'Tipo de mapa');
                    botonTipos.setAttribute('aria-expanded', 'false');
                    botonTipos.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M12 3 3 8l9 5 9-5-9-5z"/><path d="m3 12.5 9 5 9-5"/><path d="m3 17 9 5 9-5"/></svg>';
                    // El menú se abre hacia la izquierda, en una fila
                    menuTipos = L.DomUtil.create('div', 'me-tipos-menu', caja);
                    menuTipos.hidden = true;
                    TIPOS.forEach(function (t) {
                        var b = L.DomUtil.create('button', 'me-tipo', menuTipos);
                        b.type = 'button';
                        b.textContent = t[1];
                        b.setAttribute('data-tipo', t[0]);
                        // Lo que se elige se recuerda en este navegador
                        L.DomEvent.on(b, 'click', function () { recordar(t[0]); cerrarTipos(); aplicar(t[0]); });
                    });
                    L.DomEvent.disableClickPropagation(caja);
                    L.DomEvent.disableScrollPropagation(caja);
                    L.DomEvent.on(botonTipos, 'click', function () { if (menuTipos.hidden) abrirTipos(); else cerrarTipos(); });
                    L.DomEvent.on(caja, 'keydown', function (e) { if (e.key === 'Escape' && !menuTipos.hidden) { cerrarTipos(); botonTipos.focus(); } });
                    return caja;
                }
            });
            new ControlTipos().addTo(map);
            map.on('click', cerrarTipos);
        }

        // Quien no eligió un tipo sigue al tema del panel (cambiar de estilo no cuenta como otra carga)
        alTema.push(function () {
            if (MB && capaGL && !eligio()) aplicar(tipoInicial());
        });

        /* ---------- límites y distritos dibujados por Mapbox ---------- */
        // Con el fondo de Mapbox, las líneas punteadas de los límites municipales y de los distritos las dibuja Mapbox, no
        // el lienzo de Leaflet (7 de diciembre). En el celular de Franz (Honor X7b, Adreno 610) cada redibujo de esa línea
        // punteada en el lienzo trababa la parte gráfica de 3 a 6 segundos (medido con las trazas de Chrome por USB): al
        // acercar o alejar, Mi ruta quedaba congelada. Mapbox dibuja sus líneas en unos milisegundos. Con el mapa simple
        // siguen en el lienzo. ?mapa-limites=lienzo deja el lienzo también con Mapbox, para comparar
        var verLimites = !!o.limites, verDistritos = !!o.distritos;
        var LIMITES_EN_LIENZO = new URLSearchParams(location.search).get('mapa-limites') === 'lienzo';
        var LINEAS_MB = [
            // El guion de Mapbox se mide en anchos de línea: '7 6' con 1,4 de ancho son unos 5 y 4,3
            { id: 'encarbox-limites', capa: limites, ver: function () { return verLimites; }, color: function () { return T.limite; },
                ancho: ['step', ['zoom'], 1.2, 14, 1.6], guion: [5, 4.3] },
            { id: 'encarbox-distritos', capa: distritos, ver: function () { return verDistritos; }, color: function () { return T.distrito; },
                ancho: 1.1, guion: [1.8, 3.6] }
        ];
        function geoDe(capa) {
            var lineas = capa.getLatLngs();
            if (lineas.length && !Array.isArray(lineas[0])) lineas = [lineas];
            return {
                type: 'Feature', properties: {},
                geometry: { type: 'MultiLineString', coordinates: lineas.map(function (l) { return l.map(function (p) { return [p.lng, p.lat]; }); }) }
            };
        }
        function lineasEnMapbox() {
            // Antes de armar la lista (Mapbox se quitó mientras el mapa se armaba), no hay nada que mover todavía
            if (!LINEAS_MB) return;
            var gl = null;
            try { gl = !LIMITES_EN_LIENZO && capaGL && glListo ? capaGL.getMapboxMap() : null; } catch (e) { gl = null; }
            LINEAS_MB.forEach(function (l) {
                var enMapbox = false;
                if (gl) {
                    try {
                        if (!gl.getSource(l.id)) gl.addSource(l.id, { type: 'geojson', data: geoDe(l.capa) });
                        if (!gl.getLayer(l.id)) {
                            gl.addLayer({ id: l.id, type: 'line', source: l.id, layout: { 'line-join': 'round' },
                                paint: { 'line-width': l.ancho, 'line-dasharray': l.guion, 'line-opacity': 0.9 } });
                        }
                        gl.setPaintProperty(l.id, 'line-color', l.color());
                        gl.setLayoutProperty(l.id, 'visibility', l.ver() ? 'visible' : 'none');
                        enMapbox = true;
                    } catch (e) {
                        // El estilo todavía no estaba listo u otro error: esta vez van en el lienzo, como siempre
                        console.warn('Mapa: los límites quedan en el lienzo (' + ((e && e.message) || e) + ')');
                    }
                }
                var enLienzo = l.ver() && !enMapbox;
                if (enLienzo && !map.hasLayer(l.capa)) l.capa.addTo(map);
                if (!enLienzo && map.hasLayer(l.capa)) map.removeLayer(l.capa);
            });
        }
        alTema.push(lineasEnMapbox);

        /* ---------- giro del mapa ---------- */
        // En el celular se gira con dos dedos; en la computadora, con Shift + la rueda o arrastrando con el botón
        // derecho. Mientras el mapa está girado aparece una brújula que marca el norte: un toque lo endereza.
        var cajaNorte = null, agujaNorte = null, animNorte = null, esperaEtq = null, esperaRueda = null, arrastre = null;
        // A menos de estos grados del norte, al soltar se endereza solo: casi derecho es peor que derecho
        var CERCA_DEL_NORTE = 8;
        // Lo que hay que torcer los dos dedos para que el mapa empiece a girar. Al acercar o alejar nadie los mueve
        // perfectamente derechos: sin esto, cada acercamiento dejaría el mapa un poco torcido
        var UMBRAL_DEDOS = 12;
        // Con el botón derecho el mapa sigue al puntero alrededor del centro. Pegado al centro (a menos de estos
        // píxeles), un píxel de más cambia el ángulo de golpe y el mapa daría un latigazo: ahí no gira
        var CERCA_DEL_CENTRO = 30;

        function soltarAnimacion() { if (animNorte) { cancelAnimationFrame(animNorte); animNorte = null; } }

        // Vuelve al norte por el camino corto (de 350° sigue hasta 360)
        function alNorte() {
            soltarAnimacion();
            var desde = giro();
            if (!desde) return;
            // A mitad de un acercamiento animado (el que hace el mapa al soltar los dos dedos, por ejemplo) el fondo
            // de Mapbox va estirado y no puede acompañar el giro: se vería arrastrado. Se endereza cuando termina
            if (map._animatingZoom) { animNorte = requestAnimationFrame(alNorte); return; }
            if (reducido) { map.setBearing(0); return; }
            var hasta = desde > 180 ? 360 : 0, t0 = performance.now(), DURA = 280;
            (function paso() {
                var k = Math.min(1, (performance.now() - t0) / DURA);
                map.setBearing(k === 1 ? 0 : desde + (hasta - desde) * (1 - Math.pow(1 - k, 3)));
                animNorte = k < 1 ? requestAnimationFrame(paso) : null;
            })();
        }
        function enderezarSiCerca() {
            var g = giro();
            if (g && (g < CERCA_DEL_NORTE || g > 360 - CERCA_DEL_NORTE)) alNorte();
        }
        function alGirar() {
            var g = giro();
            if (cajaNorte) cajaNorte.hidden = !g;
            if (agujaNorte) agujaNorte.style.transform = 'rotate(' + g + 'deg)';
            // Girado, cada lienzo tiene que cubrir la pantalla torcida y sale más grande. Con menos margen de sobra
            // queda del tamaño de siempre: en un celular son varios megapíxeles por lienzo
            rBase.options.padding = rLim.options.padding = g ? 0.15 : 0.4;
            // Para frenar el arrastre en el borde, Leaflet mira dónde están en la pantalla dos esquinas de los límites
            // (arriba a la izquierda y abajo a la derecha). Con el mapa girado esas esquinas quedan en cualquier lado
            // y la cuenta sale mal: lejos de todo borde, el mapa se frenaba o se adelantaba al dedo. Girado, el
            // arrastre va libre; si se pasa de los límites, Leaflet lo devuelve al soltar, como siempre
            map.options.maxBoundsViscosity = g ? 0 : FRENO_EN_EL_BORDE;
            girarEtiquetas();
            // Con el giro cambia qué nombres entran en la pantalla: se revisa cuando el mapa se queda quieto
            clearTimeout(esperaEtq);
            esperaEtq = setTimeout(actualizarEtiquetas, 180);
        }

        if (GIRA) {
            var ControlNorte = L.Control.extend({
                options: { position: 'topright' },
                onAdd: function () {
                    cajaNorte = L.DomUtil.create('div', 'leaflet-bar me-norte');
                    cajaNorte.hidden = true;
                    var b = L.DomUtil.create('button', 'me-norte-btn', cajaNorte);
                    b.type = 'button';
                    b.title = 'Poner el norte arriba';
                    b.setAttribute('aria-label', 'Poner el norte arriba');
                    b.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path class="me-norte-n" d="M12 2.5 16.5 12h-9z"/><path class="me-norte-s" d="M12 21.5 7.5 12h9z"/></svg>';
                    agujaNorte = b.firstChild;
                    L.DomEvent.disableClickPropagation(cajaNorte);
                    L.DomEvent.on(b, 'click', function () { alNorte(); });
                    return cajaNorte;
                }
            });
            new ControlNorte().addTo(map);
            map.on('rotate', alGirar);

            // Shift + rueda. Va antes que el acercamiento de Leaflet (fase de captura) y corta ahí, para que no acerque
            // a la vez: Leaflet escucha la rueda en este mismo elemento, por eso no alcanza con stopPropagation.
            // Con Shift apretado, Chrome en Windows manda la rueda como movimiento horizontal: se mira cualquiera de los dos
            cont.addEventListener('wheel', function (e) {
                if (!e.shiftKey) return;
                var d = e.deltaY || e.deltaX;
                if (!d) return;
                e.preventDefault();
                e.stopImmediatePropagation();
                if (e.deltaMode === 1) d *= 33; // algunos navegadores cuentan en líneas y no en píxeles
                soltarAnimacion();
                map.setBearing(giro() + Math.max(-15, Math.min(15, d * 0.15)));
                clearTimeout(esperaRueda);
                esperaRueda = setTimeout(enderezarSiCerca, 600);
            }, { capture: true, passive: false });

            // Botón derecho: el mapa gira alrededor de su centro siguiendo al puntero, como un plato
            var alCentro = function (e) {
                var r = cont.getBoundingClientRect(), x = e.clientX - (r.left + r.width / 2), y = e.clientY - (r.top + r.height / 2);
                return { angulo: Math.atan2(y, x) * 180 / Math.PI, lejos: x * x + y * y >= CERCA_DEL_CENTRO * CERCA_DEL_CENTRO };
            };
            var enControl = function (e) { return !!(e.target && e.target.closest && e.target.closest('.leaflet-control')); };
            var moverGiro = function (e) {
                if (!arrastre) return;
                e.preventDefault();
                if (!arrastre.empezo) {
                    // Un clic derecho con el pulso de cualquiera se mueve un par de píxeles: eso no es un giro
                    if (Math.abs(e.clientX - arrastre.x) + Math.abs(e.clientY - arrastre.y) < 5) return;
                    arrastre.empezo = true;
                }
                var p = alCentro(e);
                // Pegado al centro el giro espera, y al salir sigue desde donde quedó (se vuelve a tomar el ángulo)
                if (!p.lejos) { arrastre.angulo = null; return; }
                if (arrastre.angulo === null) { arrastre.angulo = p.angulo; arrastre.giro = giro(); return; }
                map.setBearing(arrastre.giro + p.angulo - arrastre.angulo);
            };
            var soltarGiro = function () {
                document.removeEventListener('mousemove', moverGiro);
                document.removeEventListener('mouseup', soltarGiro);
                arrastre = null;
                enderezarSiCerca();
            };
            cont.addEventListener('mousedown', function (e) {
                if (e.button !== 2 || enControl(e) || arrastre) return;
                soltarAnimacion();
                var p = alCentro(e);
                arrastre = { x: e.clientX, y: e.clientY, empezo: false, angulo: p.lejos ? p.angulo : null, giro: giro() };
                document.addEventListener('mousemove', moverGiro);
                document.addEventListener('mouseup', soltarGiro);
            });
            // El menú del navegador taparía el mapa (en Windows sale al soltar; en otros sistemas, al apretar)
            cont.addEventListener('contextmenu', function (e) { if (!enControl(e)) e.preventDefault(); });

            // Dos dedos: el complemento gira desde el primer grado. Aquí el giro arranca trabado y se suelta al pasar
            // el umbral, contando desde donde están los dedos en ese momento, para que no pegue un salto
            var dedos = map.touchGestures;
            if (dedos) {
                var puntas = function (e) {
                    return map.mouseEventToContainerPoint(e.touches[0]).subtract(map.mouseEventToContainerPoint(e.touches[1]));
                };
                var alTocar = dedos._onTouchStart, alMover = dedos._onTouchMove, alSoltar = dedos._onTouchEnd;
                dedos.disable();
                dedos._onTouchStart = function (e) {
                    var empieza = !!e.touches && e.touches.length === 2 && !map._animatingZoom && !this._zooming && !this._rotating;
                    alTocar.call(this, e);
                    if (!empieza) return;
                    this._ebAngulo = null;
                    if (this._rotating) {
                        var v = puntas(e);
                        this._ebAngulo = Math.atan2(v.x, v.y);
                        this._rotating = false;
                        soltarAnimacion();
                    }
                };
                dedos._onTouchMove = function (e) {
                    if (this._ebAngulo !== null && this._ebAngulo !== undefined && !this._rotating && e.touches && e.touches.length === 2) {
                        var v = puntas(e), d = (Math.atan2(v.x, v.y) - this._ebAngulo) * 180 / Math.PI;
                        d = ((d + 540) % 360) - 180;
                        if (Math.abs(d) >= UMBRAL_DEDOS) {
                            // Las mismas cuentas con que el complemento anota el arranque de un giro
                            this._startTheta = Math.atan(v.x / v.y);
                            this._startBearing = map.getBearing() + (v.y < 0 ? 180 : 0);
                            this._rotating = true;
                        }
                    }
                    alMover.call(this, e);
                };
                dedos._onTouchEnd = function () {
                    var giraba = this._rotating;
                    alSoltar.call(this);
                    // El complemento deja esto encendido si los dedos se levantan sin haberse movido, y el
                    // siguiente gesto ya no arranca: aquí se apaga siempre
                    this._rotating = false;
                    this._ebAngulo = null;
                    if (giraba) enderezarSiCerca();
                };
                dedos.enable();
            }
        }

        anillos(o.anillos, o.fuera, o.cobertura);
        encuadrar();
        estiloBase();
        actualizarEtiquetas();

        // Recién ahora, con la vista del mapa ya puesta (volver al mapa propio la necesita): el tipo que toca.
        // Quien eligió el simple se queda con él, y así tampoco gasta una carga. Si Mapbox viene rechazando
        // los pedidos, por un rato se arranca en el mapa propio sin intentarlo
        if (MB) aplicar(enPausa() ? 'simple' : tipoInicial());

        diagnostico();

        /* ---------- diagnóstico ---------- */
        // Para saber qué es lo lento en un celular que no se puede conectar a una computadora (7 de diciembre: el de
        // Franz). Se enciende abriendo cualquier página con ?mapa-diagnostico=1 (=0 lo apaga) y este navegador lo
        // recuerda. Muestra en el mapa cuánto tarda cada parte y cómo va el último movimiento, para mandar una captura
        function diagnostico() {
            var pide = new URLSearchParams(location.search).get('mapa-diagnostico');
            try {
                if (pide === '1') localStorage.setItem('encarbox-mapa-diagnostico', '1');
                if (pide === '0') localStorage.removeItem('encarbox-mapa-diagnostico');
                if (localStorage.getItem('encarbox-mapa-diagnostico') !== '1') return;
            } catch (e) { if (pide !== '1') return; }

            var caja = document.createElement('div');
            caja.className = 'me-diagnostico';
            el.appendChild(caja);

            var D = { dibujos: 0, dibujoUlt: 0, dibujoMax: 0, etqMs: 0, largas: 0, largaMax: 0, mov: null };
            var redrawAntes = rBase._redraw;
            rBase._redraw = function () {
                var t0 = performance.now();
                redrawAntes.apply(this, arguments);
                var dt = performance.now() - t0;
                if (dt < 1) return;
                D.dibujos++; D.dibujoUlt = dt; D.dibujoMax = Math.max(D.dibujoMax, dt);
            };
            map.off('moveend', actualizarEtiquetas);
            map.on('moveend', function () {
                var t0 = performance.now();
                actualizarEtiquetas();
                D.etqMs = performance.now() - t0;
            });
            // Las tareas que traban la página (más de 50 ms sin poder responder a los dedos)
            try {
                new PerformanceObserver(function (lista) {
                    lista.getEntries().forEach(function (t) { D.largas++; D.largaMax = Math.max(D.largaMax, t.duration); });
                }).observe({ entryTypes: ['longtask'] });
            } catch (e) { /* este navegador no las mide */ }

            // Un movimiento (arrastrar, acercar, alejar): cuántos cuadros por segundo y el cuadro más largo
            var cuadros = 0, inicio = 0, ultimo = 0, peor = 0, midiendo = false;
            function paso(t) {
                if (!midiendo) return;
                if (ultimo) peor = Math.max(peor, t - ultimo);
                ultimo = t; cuadros++;
                requestAnimationFrame(paso);
            }
            map.on('movestart zoomstart', function () {
                if (midiendo) return;
                midiendo = true; cuadros = 0; peor = 0; ultimo = 0; inicio = performance.now();
                requestAnimationFrame(paso);
            });
            map.on('moveend', function () {
                if (!midiendo) return;
                midiendo = false;
                var dur = performance.now() - inicio;
                D.mov = { ms: dur, fps: cuadros / Math.max(dur / 1000, 0.001), peor: peor };
                mostrar();
            });

            function n(x) { return Math.round(x); }
            function mostrar() {
                var lienzo = rBase._container, t = map.getSize(), etq = 0;
                for (var i = 0; i < marcadores.length; i++) if (marcadores[i]) etq++;
                caja.textContent = [
                    'Diagnóstico del mapa (?mapa-diagnostico=0 lo apaga)',
                    'Liviano: ' + (liviano ? 'sí' : 'no') + ' · finura ' + finuraReal + ' → Mapbox ' + window.devicePixelRatio,
                    'Mapa ' + t.x + '×' + t.y + ' · lienzo ' + (lienzo ? lienzo.width + '×' + lienzo.height : '—'),
                    'Fondo: ' + (glListo ? 'Mapbox (' + tipo + ')' + (cargaMapboxMs ? ', cargó en ' + (cargaMapboxMs / 1000).toFixed(1) + ' s' : '') : 'mapa simple'),
                    'Dibujo simple: ' + D.dibujos + ' veces, último ' + n(D.dibujoUlt) + ' ms, máx ' + n(D.dibujoMax) + ' ms',
                    'Nombres: ' + etq + ' a la vista, ' + n(D.etqMs) + ' ms',
                    'Trabas: ' + D.largas + ', la peor ' + n(D.largaMax) + ' ms',
                    'Zoom ' + map.getZoom() + (D.mov ? ' · último movimiento: ' + n(D.mov.fps) + ' cuadros/s, peor cuadro ' + n(D.mov.peor) + ' ms' : ' · mueve el mapa para medir')
                ].join('\n');
            }
            mostrar();
            setInterval(mostrar, 2000);
        }

        return {
            map: map,
            oficina: OFI,
            anillos: anillos,
            punto: punto,
            info: info,
            lugarCercano: lugarCercano,
            capa: capa,
            encuadrar: encuadrar,
            irA: irA,
            // El giro: cuánto está girado (grados, 0 = norte arriba) y volver al norte
            giro: giro,
            alNorte: alNorte,
            // Un corrimiento en píxeles de la pantalla, pasado al mapa (cuenta el giro): mira enMapa, arriba
            enMapa: enMapa,
            colores: function () { return T; },
            alCambiarTema: function (fn) { alTema.push(fn); },
            mostrarDistritos: function (si) {
                verDistritos = !!si;
                if (si) distritosEt.addTo(map); else map.removeLayer(distritosEt);
                lineasEnMapbox();
            },
            mostrarLimites: function (si) { verLimites = !!si; lineasEnMapbox(); },
            // La pantalla completa: abrirla, cerrarla y saber si está abierta
            pantallaCompleta: function (si) {
                if (si === undefined) return completa.abierta;
                if (!completa.caja) return false;
                if (si) completaAbrir(); else completaCerrar();
                return completa.abierta;
            },
            destruir: function () {
                if (completa.caja) {
                    completaCerrarYa();
                    window.removeEventListener('popstate', completaAtras);
                    document.removeEventListener('keydown', completaTecla);
                    document.removeEventListener('fullscreenchange', completaFuera);
                }
                obs.disconnect();
                if (ro) ro.disconnect();
                clearTimeout(esperaGL);
                clearTimeout(relojNota);
                clearTimeout(esperaEtq);
                clearTimeout(esperaRueda);
                soltarAnimacion();
                if (arrastre) {
                    document.removeEventListener('mousemove', moverGiro);
                    document.removeEventListener('mouseup', soltarGiro);
                    arrastre = null;
                }
                if (capaGL) { try { map.removeLayer(capaGL); } catch (e) { /* ya no estaba */ } capaGL = null; }
                map.remove();
            }
        };
    }

    return { crear: crear, distancia: distancia, km1: km1, km2: km2, km: km, bs: bs, esc: esc };
})();