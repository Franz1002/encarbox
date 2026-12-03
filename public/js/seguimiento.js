/*
 * El seguimiento del paquete en el sitio (resources/views/publico/seguimiento*.blade.php).
 *
 * En el formulario: el número de paquete se escribe en mayúsculas y en los dígitos solo entran números.
 *
 * En la página del paquete, con lo que trae <script id="seg-datos"> (SeguimientoController):
 *   - el mapa, mientras va en camino: el mapa propio (public/js/mapa-encarbox.js) con quien lo lleva y el punto
 *     de entrega;
 *   - se vuelve a preguntar cada tanto (30 segundos en camino, 60 mientras se prepara la entrega). Si cambió el
 *     estado (se confirmó el pago, salió, se entregó) recarga la página; si no, solo mueve al repartidor.
 *     Con la pestaña escondida no pregunta, y al volver pregunta enseguida.
 * Si algo falla, la página sigue como llegó: lo importante ya está escrito en ella.
 */
(function () {
    'use strict';

    /* ---------- El formulario ---------- */

    var campoCodigo = document.querySelector('[data-seg-codigo]');
    if (campoCodigo) {
        campoCodigo.addEventListener('input', function () {
            var desde = campoCodigo.selectionStart, hasta = campoCodigo.selectionEnd;
            var grande = campoCodigo.value.toUpperCase();
            if (grande !== campoCodigo.value) {
                campoCodigo.value = grande;
                try { campoCodigo.setSelectionRange(desde, hasta); } catch (e) { /* algunos teclados no lo permiten */ }
            }
        });
    }

    var campoDigitos = document.querySelector('[data-seg-digitos]');
    if (campoDigitos) {
        campoDigitos.addEventListener('input', function () {
            var limpio = campoDigitos.value.replace(/\D+/g, '').slice(0, 4);
            if (limpio !== campoDigitos.value) campoDigitos.value = limpio;
        });
    }

    /* ---------- El festejo de un paquete entregado ---------- */

    // La primera vez que el cliente ve su paquete entregado (3 de diciembre, a pedido de Franz), unos papelitos de
    // los colores de la marca caen unos segundos. Una sola vez por paquete en ese navegador; sin movimiento si el
    // celular pide reducirlo. Si algo falla, la página sigue igual.
    (function festejar() {
        var marca = document.querySelector('[data-seg-festejo]');
        if (!marca || !window.requestAnimationFrame) return;
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

        var clave = 'encarbox-festejo-' + marca.getAttribute('data-seg-festejo');
        try {
            if (localStorage.getItem(clave)) return;
            localStorage.setItem(clave, '1');
        } catch (e) { return; /* sin poder recordarlo, mejor no festejar en cada visita */ }

        var lienzo = document.createElement('canvas');
        lienzo.className = 'seg-festejo';
        lienzo.setAttribute('aria-hidden', 'true');
        document.body.appendChild(lienzo);
        var ctx = lienzo.getContext('2d');
        if (!ctx) { lienzo.remove(); return; }

        var escala = Math.min(window.devicePixelRatio || 1, 2);
        var ancho = 0, alto = 0;
        function medir() {
            ancho = window.innerWidth; alto = window.innerHeight;
            lienzo.width = ancho * escala; lienzo.height = alto * escala;
            ctx.setTransform(escala, 0, 0, escala, 0, 0);
        }
        medir();
        window.addEventListener('resize', medir);

        var colores = ['#00e0a0', '#001147', '#00785a', '#35efb9', '#0a1f5c'];
        var papeles = [];
        var cuantos = Math.min(140, Math.round(ancho / 4));
        for (var i = 0; i < cuantos; i++) {
            papeles.push({
                x: Math.random() * ancho,
                y: -20 - Math.random() * alto * 0.6,
                vx: (Math.random() - 0.5) * 1.6,
                vy: 2 + Math.random() * 3,
                giro: Math.random() * Math.PI,
                vgiro: (Math.random() - 0.5) * 0.25,
                w: 6 + Math.random() * 6,
                h: 3 + Math.random() * 4,
                color: colores[i % colores.length]
            });
        }

        var inicio = null, DURA = 3200;
        function paso(t) {
            if (inicio === null) inicio = t;
            var pasado = t - inicio;
            ctx.clearRect(0, 0, ancho, alto);
            // Al final se van desvaneciendo, sin cortar de golpe
            ctx.globalAlpha = pasado > DURA - 700 ? Math.max(0, (DURA - pasado) / 700) : 1;
            papeles.forEach(function (p) {
                p.x += p.vx; p.y += p.vy; p.giro += p.vgiro; p.vy += 0.02;
                ctx.save();
                ctx.translate(p.x, p.y);
                ctx.rotate(p.giro);
                ctx.fillStyle = p.color;
                ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h * Math.abs(Math.cos(p.giro * 2)) + 1);
                ctx.restore();
            });
            if (pasado < DURA) {
                requestAnimationFrame(paso);
            } else {
                window.removeEventListener('resize', medir);
                lienzo.remove();
            }
        }
        requestAnimationFrame(paso);
    })();

    /* ---------- La página del paquete ---------- */

    var nodo = document.getElementById('seg-datos');
    if (!nodo) return;

    var D;
    try { D = JSON.parse(nodo.textContent); } catch (e) { return; }

    var CAMION = '<svg class="icono" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 6.5h11v9h-11zM13.5 9.5h4l3 3.2v2.8h-7z"/><circle cx="6.5" cy="17.6" r="1.9"/><circle cx="17" cy="17.6" r="1.9"/></svg>';
    var CASA = '<svg class="icono" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 11.5 12 4l8.5 7.5"/><path d="M6 10v9.5h12V10"/><path d="M10 19.5v-5h4v5"/></svg>';

    var nombre = D.nombre || 'el repartidor';
    var textoHace = document.querySelector('[data-seg-hace]');
    var mapa = null, marcaRepartidor = null, encuadrado = false;
    // La última ubicación: cuántos segundos tenía al llegar y cuándo llegó, para decir "hace 2 min" sin preguntar
    var ultima = D.repartidor ? { pos: D.repartidor, llego: Date.now() } : null;

    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function segundosDesde() {
        return ultima ? ultima.pos.hace + Math.round((Date.now() - ultima.llego) / 1000) : null;
    }

    function sinSenal() {
        var s = segundosDesde();
        return s !== null && s > (D.sin_senal || 300);
    }

    // "Ubicación de Ana hace 2 min"; pasado un rato, con la hora, que se entiende mejor
    function pintarHace() {
        if (!textoHace) return;
        var s = segundosDesde();
        if (s === null) {
            textoHace.textContent = 'Todavía no vemos dónde va: el mapa se actualiza solo.';
            return;
        }
        var cuando = s < 60 ? 'hace un momento'
            : s < 3600 ? 'hace ' + Math.floor(s / 60) + ' min'
            : 'a las ' + ultima.pos.hora;
        textoHace.textContent = 'Ubicación de ' + nombre + ' ' + cuando + (sinSenal() ? '. Puede que ya no esté ahí.' : '');
    }

    function icono(clase, html) {
        return L.divIcon({ className: 'seg-icono', iconSize: [0, 0], html: '<span class="seg-marca ' + clase + '">' + html + '</span>' });
    }

    function iconoRepartidor() {
        return icono('seg-marca--repartidor' + (sinSenal() ? ' seg-marca--sin-senal' : ''),
            CAMION + '<span class="seg-marca__nombre">' + esc(D.nombre || 'Repartidor') + '</span>');
    }

    function panel() {
        return mapa && mapa.getPane('marcas') ? 'marcas' : 'markerPane';
    }

    function ponerRepartidor(pos) {
        if (pos) ultima = { pos: pos, llego: Date.now() };
        pintarHace();
        if (!mapa || !ultima) return;

        var ll = [ultima.pos.lat, ultima.pos.lng];
        if (marcaRepartidor) {
            marcaRepartidor.setLatLng(ll);
            marcaRepartidor.setIcon(iconoRepartidor());
        } else {
            marcaRepartidor = L.marker(ll, { icon: iconoRepartidor(), keyboard: false, interactive: false, pane: panel(), zIndexOffset: 1000 }).addTo(mapa);
        }
    }

    // Al abrir: que se vean el repartidor y el punto de entrega. Después no se mueve solo, por si la persona
    // acercó o corrió el mapa para mirar algo
    function encuadrar() {
        if (!mapa || encuadrado) return;
        var puntos = [];
        if (ultima) puntos.push([ultima.pos.lat, ultima.pos.lng]);
        if (D.destino) puntos.push([D.destino.lat, D.destino.lng]);
        if (!puntos.length) return;
        encuadrado = true;
        if (puntos.length === 1) {
            mapa.setView(puntos[0], 15, { animate: false });
        } else {
            mapa.fitBounds(L.latLngBounds(puntos), { padding: [70, 70], maxZoom: 16, animate: false });
        }
    }

    function iniciarMapa() {
        var el = document.querySelector('[data-seg-mapa]');
        if (!el || !window.L || !window.MapaEncarbox) return;

        window.MapaEncarbox.crear(el, { oficina: D.oficina, radio: 3 }).then(function (m) {
            mapa = m.map;
            if (D.destino) {
                L.marker([D.destino.lat, D.destino.lng], { icon: icono('seg-marca--destino', CASA), keyboard: false, interactive: false, pane: panel() }).addTo(mapa);
            }
            ponerRepartidor(null);
            encuadrar();
        }, function () { /* sin mapa: el recorrido y los botones siguen ahí */ });
    }

    /* ---------- Lo que se actualiza solo ---------- */

    var reloj = null;

    function programar() {
        clearTimeout(reloj);
        if (!D.actualizar || document.hidden) return;
        reloj = setTimeout(preguntar, D.actualizar * 1000);
    }

    function preguntar() {
        clearTimeout(reloj);
        fetch(D.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                // Sin permiso (la sesión venció): se recarga y pide los 4 dígitos de nuevo
                if (r.status === 404) { location.reload(); return null; }
                return r.ok ? r.json() : null;
            })
            .then(function (d) {
                if (!d) return;
                if (d.version !== D.version) { location.reload(); return; }
                if (d.destino) D.destino = d.destino;
                ponerRepartidor(d.repartidor);
                encuadrar();
            })
            .catch(function () { /* sin conexión: se vuelve a intentar en el próximo turno */ })
            .then(programar);
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) clearTimeout(reloj);
        else if (D.actualizar) preguntar();
    });

    if (D.mapa) iniciarMapa();
    pintarHace();
    programar();
    if (D.mapa) setInterval(pintarHace, 15000);
})();
