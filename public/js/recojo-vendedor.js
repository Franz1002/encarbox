/*
 * «Pedir un recojo» en la página del vendedor (App\Services\PedirRecojo): «Usar mi ubicación actual» toma la ubicación
 * del GPS del celular y la deja en los campos escondidos (lat y lng). Lo demás del formulario funciona sin esto: si el
 * navegador no da la ubicación (sin permiso, sin https, sin GPS), se pega el enlace de Google Maps o se escribe la
 * dirección. Si pega un enlace, manda el enlace: lo del GPS se olvida.
 */
(function () {
    'use strict';

    function iniciar() {
        document.querySelectorAll('[data-recojo-form]').forEach(function (form) {
            var caja = form.querySelector('[data-recojo-gps-caja]');
            var boton = form.querySelector('[data-recojo-gps]');
            var estado = form.querySelector('[data-recojo-gps-estado]');
            var lat = form.querySelector('[data-recojo-lat]');
            var lng = form.querySelector('[data-recojo-lng]');
            var enlace = form.querySelector('[data-recojo-enlace]');

            if (!caja || !boton || !lat || !lng) {
                return;
            }

            // Solo con https (o en la propia computadora): el navegador no da la ubicación de otro modo
            if (!('geolocation' in navigator) || !window.isSecureContext) {
                caja.hidden = true;
                return;
            }

            function decir(texto, problema) {
                if (!estado) {
                    return;
                }
                estado.textContent = texto;
                estado.classList.toggle('ven-rec-gps-estado--problema', !!problema);
            }

            // Volvió con algo que corregir y ya había tomado su ubicación
            if (lat.value && lng.value) {
                decir('Usaremos su ubicación actual.', false);
            }

            boton.addEventListener('click', function () {
                boton.disabled = true;
                decir('Buscando su ubicación…', false);

                navigator.geolocation.getCurrentPosition(function (posicion) {
                    lat.value = posicion.coords.latitude.toFixed(7);
                    lng.value = posicion.coords.longitude.toFixed(7);

                    if (enlace) {
                        enlace.value = '';
                    }

                    var metros = Math.round(posicion.coords.accuracy || 0);
                    decir('Listo: usaremos su ubicación actual' + (metros > 0 ? ' (con unos ' + metros + ' metros de margen)' : '') + '.', false);
                    boton.disabled = false;
                }, function (error) {
                    boton.disabled = false;
                    decir(error && error.code === 1
                        ? 'No nos dio permiso para ver su ubicación. Pegue el enlace de Google Maps o escriba la dirección.'
                        : 'No pudimos tomar su ubicación. Pegue el enlace de Google Maps o escriba la dirección.', true);
                }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 60000 });
            });

            // Un enlace pegado manda sobre lo del GPS
            if (enlace) {
                enlace.addEventListener('input', function () {
                    if (enlace.value.trim() !== '' && (lat.value || lng.value)) {
                        lat.value = '';
                        lng.value = '';
                        decir('Usaremos el enlace que pegó.', false);
                    }
                });
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', iniciar);
    } else {
        iniciar();
    }
})();
