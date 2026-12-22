/*
 * «Elegir de mis clientes», en los pedidos del vendedor (22 de diciembre, App\Services\ClientesDelVendedor): una ventana
 * con a quienes ya les envió. Al tocar uno se llenan su nombre y su celular, y queda por escribir qué es. La lista se pide
 * al abrirla. Todo se pone con textContent, nunca como HTML.
 */
(function () {
    'use strict';

    var ventana = document.querySelector('[data-clientes-ventana]');
    var boton = document.querySelector('[data-elegir-cliente]');
    var form = document.getElementById('ped-uno');

    if (!ventana || !boton || !form || typeof ventana.showModal !== 'function' || !window.fetch) {
        if (boton) {
            boton.hidden = true;
        }

        return;
    }

    var buscar = ventana.querySelector('[data-clientes-buscar]');
    var lista = ventana.querySelector('[data-clientes-lista]');
    var mensaje = ventana.querySelector('[data-clientes-mensaje]');
    var clientes = null;
    var elegido = false;

    /** En minúsculas, sin acentos y solo letras y números. */
    function compacto(texto) {
        texto = String(texto || '').toLowerCase();

        if (texto.normalize) {
            texto = texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        }

        return texto.replace(/[^a-z0-9]+/g, '');
    }

    function enHistorial() {
        return !!(window.history.state && window.history.state.clientesAbiertos);
    }

    function decir(texto) {
        mensaje.textContent = texto;
        mensaje.hidden = texto === '';
    }

    function dato(clase, texto) {
        var span = document.createElement('span');
        span.className = clase;
        span.textContent = texto;

        return span;
    }

    function dibujar() {
        var buscado = compacto(buscar.value);
        var hallados = (clientes || []).filter(function (c) {
            return buscado === '' || (compacto(c.nombre) + '|' + compacto(c.celular)).indexOf(buscado) !== -1;
        });

        lista.textContent = '';
        hallados.forEach(function (c) {
            var li = document.createElement('li');
            var b = document.createElement('button');

            b.type = 'button';
            b.className = 'ven-cliente';
            b.appendChild(dato('ven-cliente__nombre', c.nombre));
            b.appendChild(dato('ven-cliente__celular', c.celular));
            b.appendChild(dato('ven-cliente__detalle', c.detalle));
            b.addEventListener('click', function () { elegir(c); });
            li.appendChild(b);
            lista.appendChild(li);
        });

        decir(hallados.length ? '' : (buscado === '' ? 'Todavía no nos dejó paquetes.' : 'Ningún cliente coincide.'));
    }

    function elegir(c) {
        ['nombre', 'celular'].forEach(function (campo) {
            var input = form.querySelector('[name="' + campo + '"]');
            input.value = c[campo];
            input.removeAttribute('aria-invalid');
            // El botón del país sigue al número (public/js/celular-pais.js)
            input.dispatchEvent(new Event('input', { bubbles: true }));

            var error = form.querySelector('[data-error="' + campo + '"]');

            if (error) {
                error.textContent = '';
            }
        });

        elegido = true;
        ventana.close();
    }

    function abrir() {
        elegido = false;
        buscar.value = '';
        lista.textContent = '';
        decir('Un momento…');
        ventana.showModal();

        // «Atrás» del celular cierra la ventana, sin salir de su página
        if (!enHistorial()) {
            window.history.pushState({ clientesAbiertos: true }, '');
        }

        fetch(boton.getAttribute('data-elegir-cliente'), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
            .then(function (datos) {
                if (ventana.open) {
                    clientes = datos.clientes;
                    dibujar();
                }
            })
            .catch(function () {
                if (ventana.open) {
                    decir('No se pudo abrir la lista. Revise su internet e inténtelo de nuevo.');
                }
            });
    }

    boton.addEventListener('click', abrir);
    buscar.addEventListener('input', function () {
        if (clientes) {
            dibujar();
        }
    });
    ventana.querySelector('[data-clientes-cerrar]').addEventListener('click', function () { ventana.close(); });
    ventana.addEventListener('click', function (e) {
        if (e.target === ventana) {
            ventana.close();
        }
    });

    ventana.addEventListener('close', function () {
        // Los celulares no se quedan en la página
        clientes = null;
        lista.textContent = '';

        if (enHistorial()) {
            window.history.back();
        }

        // Lo que falta escribir. Después de que el navegador devuelva el foco al botón
        window.setTimeout(function () {
            (elegido ? form.querySelector('[name="que_es"]') : boton).focus();
        }, 0);
    });

    window.addEventListener('popstate', function () {
        if (ventana.open && !enHistorial()) {
            ventana.close();
        }
    });

    // Se recargó la página con la ventana abierta: ese paso del historial sobra
    if (enHistorial()) {
        window.history.replaceState(null, '');
    }
})();
