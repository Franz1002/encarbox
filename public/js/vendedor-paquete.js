/*
 * El detalle de un paquete en la página del vendedor (22 de diciembre, a pedido de Franz): al tocar una tarjeta de «Mis
 * paquetes» se abre una ventana con su camino y lo que puede hacer (resources/views/publico/parciales/paquete-vendedor).
 * Se pide recién al tocarla. Cada tarjeta es un enlace a su propia página: sin este guion, o si algo falla, se abre esa.
 */
(function () {
    'use strict';

    // «Compartir seguimiento»: el menú de compartir del celular, si lo tiene; si no, el enlace de WhatsApp de siempre
    document.addEventListener('click', function (e) {
        var boton = e.target.closest ? e.target.closest('[data-compartir]') : null;

        if (!boton || !navigator.share) {
            return;
        }

        e.preventDefault();
        navigator.share({ text: boton.getAttribute('data-compartir') }).catch(function (error) {
            // Lo cerró sin elegir: no pasa nada. Si el celular no pudo, WhatsApp
            if (!error || error.name !== 'AbortError') {
                window.open(boton.href, '_blank', 'noopener');
            }
        });
    });

    var ventana = document.querySelector('[data-paquete-ventana]');

    if (!ventana || typeof ventana.showModal !== 'function' || !window.fetch) {
        return;
    }

    var contenido = ventana.querySelector('[data-paquete-contenido]');
    var pedido = 0;
    var desde = null;

    function enHistorial() {
        return !!(window.history.state && window.history.state.paqueteAbierto);
    }

    function abrir(enlace) {
        var este = ++pedido;

        desde = enlace;
        contenido.innerHTML = '<p class="ven-avisos__nota" role="status">Un momento…</p>';
        ventana.showModal();

        // «Atrás» del celular cierra la ventana, como en cualquier app, en vez de salir de su página
        if (!enHistorial()) {
            window.history.pushState({ paqueteAbierto: true }, '');
        }

        fetch(enlace.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (respuesta) {
                if (!respuesta.ok) {
                    throw new Error(String(respuesta.status));
                }

                return respuesta.text();
            })
            .then(function (html) {
                // Ya cerró esta, o tocó otra
                if (este !== pedido || !ventana.open) {
                    return;
                }

                contenido.innerHTML = html;
                ventana.scrollTop = 0;

                var titulo = contenido.querySelector('#ven-detalle-nombre');

                if (titulo) {
                    titulo.focus({ preventScroll: true });
                }
            })
            .catch(function () {
                if (este === pedido && ventana.open) {
                    contenido.innerHTML = '<p>No se pudo abrir el paquete. Revise su internet y vuelva a tocarlo.</p>';
                }
            });
    }

    document.addEventListener('click', function (e) {
        var enlace = e.target.closest ? e.target.closest('a[data-abrir-paquete]') : null;

        // Con Ctrl o la rueda se abre en otra pestaña, como cualquier enlace
        if (!enlace || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) {
            return;
        }

        e.preventDefault();
        abrir(enlace);
    });

    // «El celular está mal» y «Quiero que me lo devuelvan»: se mandan sin salir de la ventana, y vuelve el detalle con lo
    // que pasó
    contenido.addEventListener('submit', function (e) {
        var form = e.target.closest ? e.target.closest('form[data-solicitud]') : null;

        if (!form) {
            return;
        }

        e.preventDefault();

        var este = pedido;
        var boton = form.querySelector('button[type="submit"]');
        boton.disabled = true;

        fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (respuesta) {
                if (!respuesta.ok) {
                    throw new Error(String(respuesta.status));
                }

                return respuesta.text();
            })
            .then(function (html) {
                if (este !== pedido || !ventana.open) {
                    return;
                }

                contenido.innerHTML = html;

                var dicho = contenido.querySelector('.ven-pide__mensaje, .ven-pide__error');

                if (dicho) {
                    dicho.scrollIntoView({ block: 'center' });
                }
            })
            .catch(function (error) {
                if (este !== pedido || !ventana.open) {
                    return;
                }

                var aviso = form.querySelector('.ven-pide__error') || form.appendChild(document.createElement('p'));
                aviso.className = 'ven-pide__error';
                aviso.setAttribute('role', 'alert');
                aviso.textContent = error.message === '419'
                    ? 'La página estuvo abierta mucho tiempo: vuelva a cargarla e inténtelo de nuevo.'
                    : (error.message === '429' ? 'Fueron muchos seguidos: espere un minuto.' : 'No se pudo enviar. Revise su internet e inténtelo de nuevo.');
                boton.disabled = false;
            });
    });

    ventana.querySelector('[data-paquete-cerrar]').addEventListener('click', function () {
        ventana.close();
    });

    // Tocar afuera
    ventana.addEventListener('click', function (e) {
        if (e.target === ventana) {
            ventana.close();
        }
    });

    ventana.addEventListener('close', function () {
        pedido++;
        contenido.innerHTML = '';

        if (enHistorial()) {
            window.history.back();
        }

        if (desde) {
            desde.focus({ preventScroll: true });
        }
    });

    window.addEventListener('popstate', function () {
        if (ventana.open && !enHistorial()) {
            ventana.close();
        }
    });

    // Se recargó la página con la ventana abierta: ya no está, y ese paso del historial sobra
    if (enHistorial()) {
        window.history.replaceState(null, '');
    }
})();
