/*
 * Mapa Encarbox: mapa de Cochabamba con datos propios (OpenStreetMap),
 * la oficina marcada y anillos de distancia para el precio del domicilio.
 *
 * Uso:
 *   MapaEncarbox.crear(elemento, { oficina: {lat, lng}, anillos: [{hasta_km, precio}], fuera: 'coordinar', cobertura: 10 })
 *     .then(function (mapa) { ... });
 *
 * Con "cobertura" (km por calle) los anillos son de referencia para la tarifa por km
 * (App\Services\TarifaDomicilio::anillosReferencia): cada uno dice su precio aproximado, porque
 * el mapa mide en línea recta y el precio sale de la distancia por calle.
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
            limites: true,
            distritos: false,
            alTocar: null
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

    function construir(el, cont, G, o) {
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

        var map = L.map(cont, {
            zoomControl: false, minZoom: 11, maxZoom: 17, zoomSnap: 1,
            maxBounds: L.latLngBounds([bb[0] - 0.06, bb[1] - 0.1], [bb[2] + 0.06, bb[3] + 0.1]),
            maxBoundsViscosity: 0.85, zoomAnimation: !reducido, fadeAnimation: !reducido
        });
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

        [['base', 210], ['limites', 300], ['zonas', 350], ['etiquetas', 450], ['marcas', 620]].forEach(function (p) {
            var pane = map.createPane(p[0]);
            pane.style.zIndex = p[1];
            if (p[0] !== 'marcas') pane.style.pointerEvents = 'none';
        });
        var rBase = L.canvas({ pane: 'base', padding: 0.4 });
        var rLim = L.canvas({ pane: 'limites', padding: 0.4 });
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
            parques.setStyle({ fillColor: T.park });
            agua.setStyle({ fillColor: T.water });
            Object.keys(rios).forEach(function (c) {
                rios[c].setStyle({ color: T.waterway, weight: ANCHO_RIO[c][i], opacity: c === 'river' ? 1 : 0.85 });
            });
            CLASES.forEach(function (c) {
                var w = ANCHO[c][i];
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
        function icono(e) {
            var rot = e[4] ? ' rotate(' + e[4] + 'deg)' : '';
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
                .map(function (a) { return { km: parseFloat(a && a.hasta_km), bs: parseFloat(a && a.precio) }; })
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
                interactive: false, keyboard: false, pane: 'etiquetas'
            });
        }
        function textoFuera() { return zonas.fuera === 'sin_cobertura' ? 'sin cobertura' : 'a coordinar'; }
        function dibujarZonas() {
            capaZonas.clearLayers();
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
                var texto = zonas.cobertura !== null
                    ? 'Hasta <b>' + bs(a.bs) + '</b> aprox.'
                    : 'Hasta <b>' + nfNum.format(a.km) + ' km</b> · <b>' + bs(a.bs) + '</b>';
                etiquetaZona(destino(OFI.lat, OFI.lng, 200, a.km * 1000), texto, '', T.z[i]).addTo(capaZonas);
            });
            var ult = an[an.length - 1].km;
            var afuera = zonas.cobertura !== null
                ? 'Más de <b>' + nfNum.format(zonas.cobertura) + ' km por calle</b> · ' + textoFuera()
                : 'Más de <b>' + nfNum.format(ult) + ' km</b> · ' + textoFuera();
            etiquetaZona(destino(OFI.lat, OFI.lng, 200, ult * 1000 + 1100), afuera, 'fuera').addTo(capaZonas);
        }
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
        var capaPunto = L.layerGroup().addTo(map);
        function punto(ll, texto) {
            capaPunto.clearLayers();
            if (!ll) return;
            ll = L.latLng(ll);
            if (texto === undefined) {
                var i = info(ll);
                texto = km2(i.metros) + ' · ' + (i.precio === null ? textoFuera() : bs(i.precio));
            }
            L.polyline([OFI, ll], op({ color: T.hl, weight: 1.6, opacity: 0.85, dashArray: '4 6' })).addTo(capaPunto);
            L.marker(ll, {
                icon: L.divIcon({ className: 'me-icono', iconSize: [0, 0], html: '<span class="me-pto"><span class="me-pto-dot"></span>' + (texto ? '<span class="me-pto-et">' + esc(texto) + '</span>' : '') + '</span>' }),
                interactive: false, keyboard: false, zIndexOffset: 900
            }).addTo(capaPunto);
        }

        /* ---------- capas para otras páginas (paquetes, rutas) ---------- */
        var capas = {};
        function capa(nombre) {
            if (!capas[nombre]) capas[nombre] = L.layerGroup().addTo(map);
            return capas[nombre];
        }

        /* ---------- vista ---------- */
        function encuadrar(radioKm) {
            var r = (radioKm || (zonas.anillos.length ? zonas.anillos[zonas.anillos.length - 1].km : 6)) * 1000;
            var b = L.latLngBounds([destino(OFI.lat, OFI.lng, 0, r), destino(OFI.lat, OFI.lng, 90, r), destino(OFI.lat, OFI.lng, 180, r), destino(OFI.lat, OFI.lng, 270, r)]);
            map.fitBounds(b, { padding: [18, 18], animate: !reducido });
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
            alTema.forEach(function (fn) { try { fn(T); } catch (e) { console.error(e); } });
        }
        var obs = new MutationObserver(retemar);
        obs.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        var ro = window.ResizeObserver ? new ResizeObserver(function () { map.invalidateSize(); }) : null;
        if (ro) ro.observe(el);

        map.on('zoomend', estiloBase);
        map.on('moveend', actualizarEtiquetas);
        map.on('click', function (e) { if (typeof o.alTocar === 'function') o.alTocar(e.latlng, info(e.latlng)); });

        /* ---------- mapa detallado (Mapbox) ---------- */
        // Si el sistema lo tiene encendido (window.EncarboxMapbox, lo pone PwaServiceProvider), debajo de
        // todo lo nuestro va el mapa de Mapbox en vez del propio. El mapa propio queda a la vista hasta que
        // Mapbox termina de cargar, y vuelve solo si Mapbox falla: nunca queda la pantalla sin mapa.
        var MB = window.EncarboxMapbox || null, capaGL = null, detallado = false, botonBase = null;
        var CLAVE_BASE = 'encarbox-mapa-base';
        var ATRIB_MB = '<a href="https://www.mapbox.com/about/maps/" target="_blank" rel="noopener">© Mapbox</a>';
        map.createPane('mapbox').style.zIndex = 205;
        map.getPane('mapbox').style.pointerEvents = 'none';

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
            if (si) { estiloBase(); actualizarEtiquetas(); }
        }

        function recordar(valor) { try { localStorage.setItem(CLAVE_BASE, valor); } catch (e) { /* sin permiso para guardar */ } }
        function prefiereSimple() { try { return localStorage.getItem(CLAVE_BASE) === 'simple'; } catch (e) { return false; } }
        function temaOscuro() { return document.documentElement.classList.contains('dark'); }

        function rotular() {
            if (!botonBase) return;
            botonBase.textContent = detallado || capaGL ? 'Mapa simple' : 'Mapa detallado';
            botonBase.title = detallado || capaGL ? 'Volver al mapa propio de Encarbox' : 'Ver el mapa con más detalle (Mapbox)';
        }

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

        function quitarMapbox(motivo) {
            if (capaGL) { try { map.removeLayer(capaGL); } catch (e) { /* ya no estaba */ } capaGL = null; }
            if (detallado) map.attributionControl.removeAttribution(ATRIB_MB);
            detallado = false;
            basePropia(true);
            rotular();
            if (motivo) console.warn('Mapa: se usa el mapa propio (' + motivo + ')');
        }

        // Le avisa al sistema que se abrió un mapa de Mapbox: es lo que Mapbox cuenta como una carga
        function contarCarga() {
            var token = document.querySelector('meta[name="csrf-token"]');
            try {
                fetch(MB.contar, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.content : '', 'X-Requested-With': 'XMLHttpRequest' }
                }).catch(function () { /* si no llega, la cuenta oficial sigue siendo la de Mapbox */ });
            } catch (e) { /* un navegador sin fetch no llega hasta aquí */ }
        }

        function ponerMapbox() {
            if (!MB || capaGL) return;
            var carpeta = '/vendor/mapbox/';
            cargarEstilo(carpeta + 'mapbox-gl.css');
            cargarGuion(carpeta + 'mapbox-gl.js')
                .then(function () { return cargarGuion(carpeta + 'leaflet-mapbox-gl.js'); })
                .then(function () {
                    if (!window.mapboxgl || !window.mapboxgl.supported() || !L.mapboxGL) throw new Error('este navegador no puede dibujarlo');
                    capaGL = L.mapboxGL({ accessToken: MB.token, style: temaOscuro() ? MB.oscuro : MB.claro, pane: 'mapbox', attributionControl: false });
                    capaGL.addTo(map);
                    rotular();

                    var gl = capaGL.getMapboxMap(), listo = false, estaCapa = capaGL;
                    var espera = setTimeout(function () { if (!listo && capaGL === estaCapa) quitarMapbox('Mapbox tardó demasiado'); }, 12000);
                    gl.once('load', function () {
                        if (capaGL !== estaCapa) return;
                        listo = true;
                        clearTimeout(espera);
                        detallado = true;
                        basePropia(false);
                        map.attributionControl.addAttribution(ATRIB_MB);
                        rotular();
                        contarCarga();
                    });
                    gl.on('error', function (e) {
                        if (!listo && capaGL === estaCapa) {
                            clearTimeout(espera);
                            quitarMapbox(e && e.error && e.error.message ? e.error.message : 'Mapbox no respondió');
                        }
                    });
                })
                .catch(function (e) { quitarMapbox(e && e.message); });
        }

        if (MB) {
            var BotonBase = L.Control.extend({
                options: { position: 'bottomleft' },
                onAdd: function () {
                    var div = L.DomUtil.create('div', 'leaflet-bar');
                    botonBase = L.DomUtil.create('button', 'me-base-btn', div);
                    botonBase.type = 'button';
                    L.DomEvent.disableClickPropagation(div);
                    L.DomEvent.on(botonBase, 'click', function () {
                        if (capaGL) { recordar('simple'); quitarMapbox(); } else { recordar('detallado'); ponerMapbox(); }
                    });
                    rotular();
                    return div;
                }
            });
            new BotonBase().addTo(map);
            // Quien eligió el mapa simple se queda con él: así tampoco gasta una carga
            if (!prefiereSimple()) ponerMapbox();
        }

        // Con el tema del panel cambia también el estilo de Mapbox (no cuenta como otra carga)
        alTema.push(function () {
            if (capaGL && detallado) { try { capaGL.getMapboxMap().setStyle(temaOscuro() ? MB.oscuro : MB.claro); } catch (e) { console.error(e); } }
        });

        anillos(o.anillos, o.fuera, o.cobertura);
        encuadrar();
        estiloBase();
        actualizarEtiquetas();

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
            colores: function () { return T; },
            alCambiarTema: function (fn) { alTema.push(fn); },
            mostrarDistritos: function (si) {
                if (si) { distritos.addTo(map); distritosEt.addTo(map); } else { map.removeLayer(distritos); map.removeLayer(distritosEt); }
            },
            mostrarLimites: function (si) { if (si) limites.addTo(map); else map.removeLayer(limites); },
            destruir: function () {
                obs.disconnect();
                if (ro) ro.disconnect();
                if (capaGL) { try { map.removeLayer(capaGL); } catch (e) { /* ya no estaba */ } capaGL = null; }
                map.remove();
            }
        };
    }

    return { crear: crear, distancia: distancia, km1: km1, km2: km2, bs: bs, esc: esc };
})();