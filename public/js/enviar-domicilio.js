/*
 * «Enviar a domicilio» a mano (App\Filament\Pages\EnviarADomicilio, 23 de diciembre): el personal marca en el mapa
 * dónde entregar (tocando, con el GPS o pegando el enlace de Google Maps que mandó el cliente) y ve el precio sugerido
 * por la distancia por calle (CotizarDomicilioPanelController). El monto del domicilio se prellena y se puede cambiar.
 * Calcado del cotizador del sitio (public/js/cotizar-sitio.js), pero adentro del panel y hablándole a Livewire.
 */
(function () {
    'use strict';

    var nodo = document.getElementById('envdom-datos');
    if (!nodo) return;

    var D;
    try { D = JSON.parse(nodo.textContent); } catch (e) { return; }

    function uno(n) { return document.querySelector('[data-env-' + n + ']'); }

    var lienzo = uno('mapa'), gps = uno('gps'), ayuda = uno('ayuda'), enlace = uno('enlace'), pegar = uno('pegar');
    var caja = uno('precio'), rotulo = uno('rotulo'), total = uno('total'), detalle = uno('detalle');
    var latIn = uno('lat'), lngIn = uno('lng'), montoIn = uno('monto');
    var PIN = '<svg viewBox="0 0 40 52" aria-hidden="true"><path d="M20 51C20 51 37 31.5 37 19A17 17 0 0 0 3 19C3 31.5 20 51 20 51Z" fill="currentColor" stroke="#fff" stroke-width="2.5"/><circle cx="20" cy="19" r="6.5" fill="#fff"/></svg>';

    var mapa = null, pin = null, ruta = null, espera = null, pedido = 0;
    var quieto = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function decir(t) { ayuda.textContent = t; }

    // Deja un valor en un campo de Livewire (wire:model), como si lo hubieran escrito
    function aLivewire(input, valor) {
        if (!input) return;
        input.value = valor;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function guion(url) {
        return new Promise(function (bien, mal) {
            var s = document.createElement('script');
            s.src = url; s.onload = bien; s.onerror = mal;
            document.head.appendChild(s);
        });
    }

    D.guiones.reduce(function (antes, url) {
        return antes.then(function () { return guion(url); });
    }, Promise.resolve()).then(function () {
        return window.MapaEncarbox.crear(lienzo, { oficina: D.oficina, radio: 3 });
    }).then(function (m) {
        mapa = m.map;
        mapa.setView([D.oficina.lat, D.oficina.lng], 13, { animate: false });
        mapa.on('click', function (e) { poner(e.latlng, false); });
    }).catch(function () {
        decir('No se pudo cargar el mapa. Recarga la página.');
    });

    function poner(ll, acercar) {
        if (!mapa) return;
        if (!pin) {
            pin = L.marker(ll, {
                draggable: true, autoPan: true, keyboard: true, title: 'Dónde entregar',
                icon: L.divIcon({ className: 'ubi-pin', html: PIN, iconSize: [40, 52], iconAnchor: [20, 51] }),
                pane: mapa.getPane('marcas') ? 'marcas' : 'markerPane', zIndexOffset: 1000
            }).addTo(mapa);
            pin.on('dragend', cotizar);
        } else {
            pin.setLatLng(ll);
        }
        if (acercar) mapa.setView(ll, Math.max(mapa.getZoom(), 15));
        aLivewire(latIn, ll.lat.toFixed(7));
        aLivewire(lngIn, ll.lng.toFixed(7));
        decir('Si no es exacto, arrastra el punto hasta el lugar.');
        cotizar();
    }

    function cotizar() {
        clearTimeout(espera);
        pedido++;
        mostrar('Precio sugerido', 'Calculando…', '', true);
        espera = setTimeout(pedir, 700);
    }

    function mostrar(arriba, grande, abajo, apagado) {
        caja.hidden = false;
        caja.classList.toggle('envdom__precio--sin', !!apagado);
        rotulo.hidden = arriba === '';
        rotulo.textContent = arriba;
        total.textContent = grande;
        detalle.textContent = abajo;
    }

    function pedir() {
        var numero = pedido;
        var ll = pin.getLatLng();
        var datos = new FormData();
        datos.append('_token', D.token);
        datos.append('paquete', D.paquete);
        datos.append('lat', ll.lat.toFixed(5));
        datos.append('lng', ll.lng.toFixed(5));

        fetch(D.url, { method: 'POST', body: datos, headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { if (r.ok) return r.json(); throw r.status; })
            .then(function (p) { if (numero === pedido) responder(p); })
            .catch(function (motivo) {
                if (numero !== pedido) return;
                dibujar([]);
                if (motivo === 429) mostrar('', 'Espera un minuto', 'Miraste muchos lugares seguidos; mueve el punto en un momento.', true);
                else mostrar('', 'No se pudo calcular el precio', 'Revisa la conexión y mueve el punto otra vez.', true);
            });
    }

    function responder(p) {
        dibujar(p.recorrido || []);

        if (p.zona === 'ok') {
            var det = 'Domicilio ' + bs(p.domicilio) + ' + almacenaje ' + bs(p.almacenaje)
                + (p.promocion ? ' · promoción «' + p.promocion + '»' : '')
                + (p.por_calle ? '' : ' · camino aproximado');
            mostrar(p.por_calle ? 'Precio sugerido' : 'Precio aproximado', p.texto, det, false);
            // Prellena el monto del domicilio (se puede cambiar)
            aLivewire(montoIn, Number(p.domicilio).toFixed(2));
            return;
        }

        aLivewire(montoIn, '');
        if (p.zona === 'fuera') mostrar('', 'Ese lugar queda fuera de Cochabamba', 'Mueve el punto hasta el lugar de entrega.', true);
        else mostrar('', 'Queda más lejos de las zonas', 'Pon el monto a mano si igual lo vas a llevar.', true);
    }

    function bs(n) {
        n = Number(n) || 0;
        return 'Bs ' + (n % 1 === 0 ? n.toFixed(0) : n.toFixed(2));
    }

    function dibujar(puntos) {
        if (!mapa) return;
        if (ruta) { mapa.removeLayer(ruta); ruta = null; }
        if (!puntos.length) return;
        ruta = L.polyline(puntos, { color: '#0f766e', weight: 5, opacity: 0.85, className: 'ubi-ruta', interactive: false }).addTo(mapa);
        mapa.fitBounds(ruta.getBounds().extend(pin.getLatLng()), { paddingTopLeft: [40, 60], paddingBottomRight: [40, 90], maxZoom: 16 });
    }

    // Pegar el enlace de Google Maps: saca el primer par de coordenadas (de @lat,lng, q=lat,lng o lat, lng)
    function delEnlace(texto) {
        texto = String(texto || '');
        var m = texto.match(/@(-?\d{1,2}\.\d{3,}),\s*(-?\d{1,3}\.\d{3,})/)
            || texto.match(/[?&]q=(-?\d{1,2}\.\d{3,}),\s*(-?\d{1,3}\.\d{3,})/)
            || texto.match(/!3d(-?\d{1,2}\.\d{3,})!4d(-?\d{1,3}\.\d{3,})/)
            || texto.match(/(-?\d{1,2}\.\d{3,}),\s*(-?\d{1,3}\.\d{3,})/);
        return m ? { lat: parseFloat(m[1]), lng: parseFloat(m[2]) } : null;
    }

    if (pegar) {
        pegar.addEventListener('click', function () {
            var c = delEnlace(enlace.value);
            if (!c || !mapa) { decir('No encontré la ubicación en ese enlace. Pega el enlace de Google Maps, o toca el mapa.'); return; }
            poner(L.latLng(c.lat, c.lng), true);
        });
    }

    if (!('geolocation' in navigator) || !window.isSecureContext) {
        gps.hidden = true;
    } else {
        gps.addEventListener('click', function () {
            gps.setAttribute('aria-busy', 'true');
            decir('Buscando dónde estás…');
            navigator.geolocation.getCurrentPosition(function (pos) {
                gps.removeAttribute('aria-busy');
                poner(L.latLng(pos.coords.latitude, pos.coords.longitude), true);
            }, function () {
                gps.removeAttribute('aria-busy');
                decir('No se pudo encontrar tu ubicación. Toca el mapa o pega el enlace.');
            }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 });
        });
    }
})();
