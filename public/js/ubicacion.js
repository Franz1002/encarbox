/*
 * Marcar en el mapa dónde recibir el paquete (resources/views/publico/ubicacion.blade.php). El mapa propio
 * (mapa-encarbox.js), un pin que se arrastra o se pone tocando el mapa, y «Usar mi ubicación» con el GPS del
 * celular (solo con https). El lugar va en dos campos escondidos; el servidor lo vuelve a revisar.
 *
 * Desde el 21 de diciembre, como Yango (App\Services\CotizarDomicilio): cada vez que el punto se queda quieto, le pide
 * el precio al servidor (la misma dirección firmada, accion=precio) y lo muestra con la ruta desde la oficina. El
 * precio de verdad lo vuelve a calcular el servidor al confirmar: lo de aquí es solo para que el cliente decida.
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
    var cajaPrecio = document.querySelector('[data-ubi-precio]');
    var montoPrecio = document.querySelector('[data-ubi-precio-monto]');
    var detallePrecio = document.querySelector('[data-ubi-precio-detalle]');
    var botonConfirmar = document.querySelector('[data-ubi-confirmar]');
    var ruta = null, esperaPrecio = null, pedido = 0;

    var PIN = '<svg viewBox="0 0 40 52" aria-hidden="true"><path d="M20 51C20 51 37 31.5 37 19A17 17 0 0 0 3 19C3 31.5 20 51 20 51Z" fill="currentColor" stroke="#fff" stroke-width="2.5"/><circle cx="20" cy="19" r="6.5" fill="#fff"/></svg>';

    var mapa = null, pin = null;

    function decir(texto) { if (ayuda) ayuda.textContent = texto; }

    function guardar(ll) {
        campoLat.value = ll.lat.toFixed(7);
        campoLng.value = ll.lng.toFixed(7);
        cotizar();
    }

    // El precio, recién cuando el punto se queda quieto un momento: así no se pide una ruta por cada movimiento
    function cotizar() {
        if (!form || !cajaPrecio) return;
        clearTimeout(esperaPrecio);
        cajaPrecio.hidden = false;
        cajaPrecio.classList.remove('ubi-precio--sin');
        montoPrecio.textContent = 'Calculando…';
        detallePrecio.textContent = '';
        esperaPrecio = setTimeout(pedirPrecio, 700);
    }

    function pedirPrecio() {
        var numero = ++pedido;
        var datos = new FormData();
        datos.append('_token', form.querySelector('input[name="_token"]').value);
        datos.append('accion', 'precio');
        datos.append('lat', campoLat.value);
        datos.append('lng', campoLng.value);

        fetch(form.getAttribute('action'), { method: 'POST', body: datos, headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (p) {
                // Llegó la respuesta de un punto anterior: ya no vale
                if (numero !== pedido) return;
                mostrarPrecio(p);
            })
            .catch(function () {
                if (numero !== pedido) return;
                cajaPrecio.classList.add('ubi-precio--sin');
                montoPrecio.textContent = 'No pudimos calcular el costo';
                detallePrecio.textContent = 'Revise su conexión y mueva el punto otra vez. Si confirma, igual le enviamos el total por WhatsApp.';
            });
    }

    function mostrarPrecio(p) {
        dibujarRuta(p.recorrido || []);

        if (p.zona === 'ok') {
            montoPrecio.textContent = p.texto;
            detallePrecio.textContent = p.promocion ? 'Con la promoción «' + p.promocion + '»' : '';
            if (botonConfirmar) botonConfirmar.textContent = 'Confirmar la entrega · ' + p.texto;
            return;
        }

        cajaPrecio.classList.add('ubi-precio--sin');
        if (botonConfirmar) botonConfirmar.textContent = 'Confirmar la entrega';
        montoPrecio.textContent = p.zona === 'fuera'
            ? 'Ese lugar queda fuera de Cochabamba'
            : 'Ese lugar queda fuera de nuestras zonas de entrega';
        detallePrecio.textContent = p.zona === 'fuera'
            ? 'Mueva el punto hasta su casa.'
            : 'Si confirma, le escribiremos por WhatsApp para coordinar el costo.';
    }

    // La ruta por las calles desde la oficina ([[lat, lng], …]); sin ruta, nada
    function dibujarRuta(puntos) {
        if (!mapa) return;
        if (ruta) { mapa.removeLayer(ruta); ruta = null; }
        if (!puntos.length) return;
        ruta = L.polyline(puntos, { color: '#0f766e', weight: 5, opacity: 0.85, className: 'ubi-ruta', interactive: false }).addTo(mapa);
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
            // poner() guarda el punto y pide su precio (el de la vez pasada, si ya le llevamos otro)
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

    // Sin punto, no se manda: se le dice qué falta. «Mejor lo recojo en la oficina» no necesita el punto
    if (form) {
        form.addEventListener('submit', function (e) {
            if (e.submitter && e.submitter.hasAttribute('data-ubi-oficina')) {
                e.submitter.disabled = true;
                // El botón deshabilitado no se manda: se agrega a mano qué eligió
                var accion = document.createElement('input');
                accion.type = 'hidden'; accion.name = 'accion'; accion.value = 'oficina';
                form.appendChild(accion);
                return;
            }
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
