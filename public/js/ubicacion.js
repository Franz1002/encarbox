/*
 * Marcar en el mapa dónde recibir el paquete (resources/views/publico/ubicacion.blade.php). El mapa propio
 * (mapa-encarbox.js), un pin que se arrastra o se pone tocando el mapa, y «Usar mi ubicación» con el GPS del
 * celular (solo con https). El lugar va en dos campos escondidos; el servidor lo vuelve a revisar.
 */
(function () {
    'use strict';

    var nodo = document.getElementById('ubi-datos');
    var lienzo = document.querySelector('[data-ubi-mapa]');
    if (!nodo || !lienzo) return;

    var D;
    try { D = JSON.parse(nodo.textContent); } catch (e) { return; }

    var campoLat = document.querySelector('[data-ubi-lat]');
    var campoLng = document.querySelector('[data-ubi-lng]');
    var ayuda = document.querySelector('[data-ubi-ayuda]');
    var gps = document.querySelector('[data-ubi-gps]');
    var form = document.querySelector('[data-ubi-form]');

    var PIN = '<svg viewBox="0 0 40 52" aria-hidden="true"><path d="M20 51C20 51 37 31.5 37 19A17 17 0 0 0 3 19C3 31.5 20 51 20 51Z" fill="currentColor" stroke="#fff" stroke-width="2.5"/><circle cx="20" cy="19" r="6.5" fill="#fff"/></svg>';

    var mapa = null, pin = null;

    function decir(texto) { if (ayuda) ayuda.textContent = texto; }

    function guardar(ll) {
        campoLat.value = ll.lat.toFixed(7);
        campoLng.value = ll.lng.toFixed(7);
    }

    function poner(ll, acercar) {
        if (!mapa) return;
        if (!pin) {
            pin = L.marker(ll, {
                draggable: true,
                autoPan: true,
                keyboard: true,
                title: 'Lugar de entrega',
                icon: L.divIcon({ className: 'ubi-pin', html: PIN, iconSize: [40, 52], iconAnchor: [20, 51] }),
                pane: mapa.getPane('marcas') ? 'marcas' : 'markerPane',
                zIndexOffset: 1000
            }).addTo(mapa);
            pin.on('dragend', function () {
                guardar(pin.getLatLng());
                decir('Listo: el punto quedó ahí. Escriba la referencia y confirme.');
            });
        } else {
            pin.setLatLng(ll);
        }
        guardar(L.latLng(ll));
        if (acercar) mapa.setView(ll, Math.max(mapa.getZoom(), 17));
    }

    window.MapaEncarbox.crear(lienzo, { oficina: D.oficina, radio: 3 }).then(function (m) {
        mapa = m.map;

        if (D.punto) {
            poner([D.punto.lat, D.punto.lng], false);
            mapa.setView([D.punto.lat, D.punto.lng], 17, { animate: false });
        } else {
            mapa.setView([D.oficina.lat, D.oficina.lng], 14, { animate: false });
        }

        // Tocar el mapa pone el punto ahí
        mapa.on('click', function (e) {
            poner(e.latlng, false);
            decir('Listo: el punto quedó ahí. Si no es exacto, arrástrelo. Después escriba la referencia.');
        });
    }, function () {
        decir('No se pudo cargar el mapa. Toque «Usar mi ubicación», o escríbanos por WhatsApp.');
    });

    // El GPS del celular
    if (gps) {
        if (!('geolocation' in navigator) || !window.isSecureContext) {
            gps.hidden = true;
        } else {
            gps.addEventListener('click', function () {
                gps.setAttribute('aria-busy', 'true');
                decir('Buscando dónde está…');
                navigator.geolocation.getCurrentPosition(function (pos) {
                    gps.removeAttribute('aria-busy');
                    poner([pos.coords.latitude, pos.coords.longitude], true);
                    decir(pos.coords.accuracy > 100
                        ? 'Lo ubicamos, pero con poca precisión: revise que el punto esté en su casa y arrástrelo si hace falta.'
                        : 'Lo ubicamos. Si no es exacto, arrastre el punto hasta su casa.');
                }, function (err) {
                    gps.removeAttribute('aria-busy');
                    decir(err && err.code === 1
                        ? 'Su celular no dejó ver la ubicación. Mueva el mapa y toque donde está su casa.'
                        : 'No pudimos encontrar su ubicación. Mueva el mapa y toque donde está su casa.');
                }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 });
            });
        }
    }

    // Sin punto, no se manda: se le dice qué falta
    if (form) {
        form.addEventListener('submit', function (e) {
            if (!campoLat.value || !campoLng.value) {
                e.preventDefault();
                decir('Primero toque el mapa donde quiere recibir su paquete.');
                lienzo.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            var boton = form.querySelector('[data-ubi-confirmar]');
            if (boton) boton.disabled = true;
        });
    }
})();
