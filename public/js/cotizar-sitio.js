/*
 * «¿Cuánto cuesta llevarlo a mi casa?» en Tarifas (resources/views/publico/parciales/cotizador.blade.php).
 *
 * El mapa se baja recién al abrirlo. Al tocar el mapa, arrastrar el pin o usar el GPS le pide el precio al servidor
 * (App\Services\CotizarDomicilio::paraElSitio) y lo muestra con la ruta desde la oficina. No guarda el lugar.
 */
(function () {
    'use strict';

    var nodo = document.getElementById('cot-datos');
    if (!nodo) return;

    var D;
    try { D = JSON.parse(nodo.textContent); } catch (e) { return; }

    function uno(nombre) { return document.querySelector('[data-cot-' + nombre + ']'); }

    var abrir = uno('abrir'), cuerpo = uno('cuerpo'), lienzo = uno('mapa'), gps = uno('gps'), ayuda = uno('ayuda');
    var caja = uno('precio'), rotulo = uno('rotulo'), monto = uno('monto'), promocion = uno('promocion'), detalle = uno('detalle');
    var sigue = uno('sigue'), coordinar = uno('coordinar');
    var PIN = '<svg viewBox="0 0 40 52" aria-hidden="true"><path d="M20 51C20 51 37 31.5 37 19A17 17 0 0 0 3 19C3 31.5 20 51 20 51Z" fill="currentColor" stroke="#fff" stroke-width="2.5"/><circle cx="20" cy="19" r="6.5" fill="#fff"/></svg>';

    var mapa = null, pin = null, ruta = null, espera = null, pedido = 0, abierto = false;

    var quieto = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function decir(texto) { ayuda.textContent = texto; }

    // ---- Bajar el mapa, en orden: Leaflet primero, que el nuestro lo usa
    function estilo(url) {
        var l = document.createElement('link');
        l.rel = 'stylesheet';
        l.href = url;
        document.head.appendChild(l);
    }

    function guion(url) {
        return new Promise(function (bien, mal) {
            var s = document.createElement('script');
            s.src = url;
            s.onload = bien;
            s.onerror = mal;
            document.head.appendChild(s);
        });
    }

    function abrirMapa() {
        if (abierto) return;
        abierto = true;
        abrir.hidden = true;
        cuerpo.hidden = false;
        D.estilos.forEach(estilo);

        D.guiones.reduce(function (antes, url) {
            return antes.then(function () { return guion(url); });
        }, Promise.resolve()).then(function () {
            return window.MapaEncarbox.crear(lienzo, { oficina: D.oficina, radio: 3 });
        }).then(function (m) {
            mapa = m.map;
            mapa.setView([D.oficina.lat, D.oficina.lng], 13, { animate: false });
            mapa.on('click', function (e) { poner(e.latlng, false); });
        }).catch(function () {
            // Que se pueda probar otra vez, sin recargar la página
            abierto = false;
            cuerpo.hidden = true;
            abrir.hidden = false;
            abrir.lastChild.textContent = ' No se pudo cargar. Intentar otra vez';
        });
    }

    // ---- El punto
    function poner(ll, acercar) {
        if (!mapa) return;
        if (!pin) {
            pin = L.marker(ll, {
                draggable: true,
                autoPan: true,
                keyboard: true,
                title: 'Tu casa',
                icon: L.divIcon({ className: 'ubi-pin', html: PIN, iconSize: [40, 52], iconAnchor: [20, 51] }),
                pane: mapa.getPane('marcas') ? 'marcas' : 'markerPane',
                zIndexOffset: 1000
            }).addTo(mapa);
            pin.on('dragend', cotizar);
        } else {
            pin.setLatLng(ll);
        }
        if (acercar) mapa.setView(ll, Math.max(mapa.getZoom(), 15));
        decir('Si no es exacto, arrastra el punto hasta tu casa.');
        cotizar();
    }

    // ---- El precio, recién cuando el punto se queda quieto
    function cotizar() {
        clearTimeout(espera);
        pedido++;
        mostrar('Te cuesta', 'Calculando…', '', true);
        espera = setTimeout(pedir, 700);
    }

    function mostrar(arriba, grande, abajo, apagado) {
        caja.hidden = false;
        caja.classList.toggle('ubi-precio--sin', apagado);
        rotulo.hidden = arriba === '';
        rotulo.textContent = arriba;
        monto.textContent = grande;
        detalle.textContent = abajo;
        promocion.hidden = true;
        sigue.hidden = true;
        coordinar.hidden = true;
        // El precio va debajo del mapa: si no se ve entero, la página baja lo justo
        caja.scrollIntoView({ block: 'nearest', behavior: quieto ? 'auto' : 'smooth' });
    }

    function pedir() {
        var numero = pedido;
        var ll = pin.getLatLng();
        var datos = new FormData();
        datos.append('_token', D.token);
        datos.append('lat', ll.lat.toFixed(5));
        datos.append('lng', ll.lng.toFixed(5));

        fetch(D.url, { method: 'POST', body: datos, headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) {
                if (r.ok) return r.json();
                throw r.status;
            })
            .then(function (p) {
                // Llegó la respuesta de un punto anterior: ya no vale
                if (numero === pedido) responder(p);
            })
            .catch(function (motivo) {
                if (numero !== pedido) return;
                dibujar([]);
                if (motivo === 419) mostrar('', 'La página estuvo abierta mucho rato', 'Vuelve a cargarla y marca tu casa otra vez.', true);
                else if (motivo === 429) mostrar('', 'Espera un minuto', 'Miraste muchos lugares seguidos. Mueve el punto otra vez en un momento.', true);
                else mostrar('', 'No pudimos calcular el precio', 'Revisa tu conexión y mueve el punto otra vez.', true);
            });
    }

    function responder(p) {
        dibujar(p.recorrido || []);

        if (p.zona === 'ok') {
            mostrar(p.por_calle ? 'Te cuesta' : 'Te cuesta, más o menos', p.texto,
                p.por_calle ? '' : 'Ahora no pudimos medir el camino por las calles: es un precio aproximado.', false);
            if (p.promocion) {
                promocion.textContent = 'Con la promoción «' + p.promocion + '»';
                promocion.hidden = false;
            }
            sigue.hidden = false;
            return;
        }

        if (p.zona === 'fuera') {
            mostrar('', 'Ese lugar queda fuera de Cochabamba', 'Mueve el punto hasta tu casa.', true);
            return;
        }

        if (p.coordinar) {
            mostrar('', 'Queda más lejos de nuestras zonas', 'Escríbenos y vemos si podemos llevártelo y a cuánto.', true);
            coordinar.hidden = false;
        } else {
            mostrar('', 'Por ahora no llegamos hasta ahí', 'Puedes recoger tu paquete en nuestra oficina.', true);
        }
    }

    // La ruta por las calles, y el mapa se acomoda para que se vea entera
    function dibujar(puntos) {
        if (!mapa) return;
        if (ruta) { mapa.removeLayer(ruta); ruta = null; }
        if (!puntos.length) return;
        ruta = L.polyline(puntos, { color: '#0f766e', weight: 5, opacity: 0.85, className: 'ubi-ruta', interactive: false }).addTo(mapa);
        mapa.fitBounds(ruta.getBounds().extend(pin.getLatLng()), { paddingTopLeft: [40, 60], paddingBottomRight: [40, 90], maxZoom: 16 });
    }

    // ---- El GPS del celular
    if (!('geolocation' in navigator) || !window.isSecureContext) {
        gps.hidden = true;
    } else {
        gps.addEventListener('click', function () {
            gps.setAttribute('aria-busy', 'true');
            decir('Buscando dónde estás…');
            navigator.geolocation.getCurrentPosition(function (pos) {
                gps.removeAttribute('aria-busy');
                poner(L.latLng(pos.coords.latitude, pos.coords.longitude), true);
            }, function (err) {
                gps.removeAttribute('aria-busy');
                decir((err && err.code === 1 ? 'Tu celular no dejó ver la ubicación.' : 'No pudimos encontrar tu ubicación.') + ' Mueve el mapa y toca donde está tu casa.');
            }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 });
        });
    }

    abrir.addEventListener('click', abrirMapa);
    // El botón de arriba en Tarifas, y quien llega desde el inicio con #cotizar
    document.querySelectorAll('[data-cot-ir]').forEach(function (b) { b.addEventListener('click', abrirMapa); });
    if (window.location.hash === '#cotizar') abrirMapa();
})();
