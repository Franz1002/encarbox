/*
 * «Elegir de mis clientes», en los pedidos del vendedor (22 de diciembre, App\Services\ClientesDelVendedor): una ventana
 * con a quienes ya les envió. Al tocar uno se llenan su nombre y su celular, y queda por escribir qué es. La lista se pide
 * al abrirla. Todo se pone con textContent, nunca como HTML.
 *
 * Y al escribir el nombre, sus clientes que coinciden, cada uno con su celular: puede haber dos con el mismo nombre, así
 * que nunca se llena solo, se elige tocándolo (Franz, 22 de diciembre).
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
    var pedidos = null;
    var elegido = false;

    /** Sus clientes, una sola vez por visita. Si falla, se vuelve a pedir la próxima. */
    function traer() {
        if (!pedidos) {
            pedidos = fetch(boton.getAttribute('data-elegir-cliente'), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
                .then(function (datos) { return datos.clientes || []; });
            pedidos.catch(function () { pedidos = null; });
        }

        return pedidos;
    }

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
        llenar(c);
        elegido = true;
        ventana.close();
    }

    function llenar(c) {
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

        traer()
            .then(function (todos) {
                if (ventana.open) {
                    clientes = todos;
                    dibujar();
                }
            })
            .catch(function () {
                if (ventana.open) {
                    decir('No se pudo abrir la lista. Revise su internet e inténtelo de nuevo.');
                }
            });
    }

    // ── Al escribir el nombre ─────────────────────────────────────────────────────────────────────────────────────

    var MAXIMO = 6;
    var campo = form.querySelector('[name="nombre"]');
    var sugeridos = document.createElement('ul');
    var hallados = [];
    var marcado = -1;

    sugeridos.className = 'ven-sugeridos';
    sugeridos.id = 'ven-sugeridos';
    sugeridos.setAttribute('role', 'listbox');
    sugeridos.setAttribute('aria-label', 'Sus clientes con ese nombre');
    sugeridos.hidden = true;
    campo.insertAdjacentElement('afterend', sugeridos);
    campo.setAttribute('role', 'combobox');
    campo.setAttribute('aria-autocomplete', 'list');
    campo.setAttribute('aria-controls', 'ven-sugeridos');
    campo.setAttribute('aria-expanded', 'false');

    function cerrarSugeridos() {
        hallados = [];
        marcado = -1;
        sugeridos.hidden = true;
        campo.setAttribute('aria-expanded', 'false');
        campo.removeAttribute('aria-activedescendant');
    }

    function dibujarSugeridos() {
        sugeridos.textContent = '';
        hallados.forEach(function (c, i) {
            var li = document.createElement('li');
            li.id = 'ven-sugerido-' + i;
            li.className = 'ven-cliente' + (i === marcado ? ' ven-cliente--marcado' : '');
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', i === marcado ? 'true' : 'false');
            li.setAttribute('data-i', String(i));
            li.appendChild(dato('ven-cliente__nombre', c.nombre));
            li.appendChild(dato('ven-cliente__celular', c.celular));
            li.appendChild(dato('ven-cliente__detalle', c.detalle));
            sugeridos.appendChild(li);
        });
        sugeridos.hidden = hallados.length === 0;
        campo.setAttribute('aria-expanded', hallados.length ? 'true' : 'false');

        if (marcado >= 0) {
            campo.setAttribute('aria-activedescendant', 'ven-sugerido-' + marcado);
        } else {
            campo.removeAttribute('aria-activedescendant');
        }
    }

    function elegirSugerido(i) {
        var c = hallados[i];

        if (c) {
            llenar(c);
            cerrarSugeridos();
            form.querySelector('[name="que_es"]').focus();
        }
    }

    campo.addEventListener('input', function (e) {
        // Lo que escribe la persona, no lo que llena esta página
        if (!e.isTrusted) {
            return;
        }

        var texto = compacto(campo.value);

        if (texto.length < 2) {
            cerrarSugeridos();

            return;
        }

        traer().then(function (todos) {
            if (compacto(campo.value) !== texto || document.activeElement !== campo) {
                return;
            }

            // Primero los que empiezan así; de los dos grupos, en orden alfabético, como llegan
            var empiezan = [];
            var tienen = [];

            todos.forEach(function (c) {
                var donde = compacto(c.nombre).indexOf(texto);

                if (donde === 0) {
                    empiezan.push(c);
                } else if (donde > 0) {
                    tienen.push(c);
                }
            });

            hallados = empiezan.concat(tienen).slice(0, MAXIMO);
            marcado = -1;
            dibujarSugeridos();
        }, function () { /* sin la lista, se escribe a mano como siempre */ });
    });

    // En la fase de captura: antes que Enter pase al campo que sigue (public/js/pedidos-vendedor.js)
    form.addEventListener('keydown', function (e) {
        if (e.target !== campo || !hallados.length) {
            return;
        }

        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            marcado = (marcado + (e.key === 'ArrowDown' ? 1 : (marcado < 0 ? 0 : -1)) + hallados.length) % hallados.length;
            dibujarSugeridos();
        } else if (e.key === 'Enter' && marcado >= 0) {
            e.preventDefault();
            e.stopPropagation();
            elegirSugerido(marcado);
        } else if (e.key === 'Escape') {
            cerrarSugeridos();
        }
    }, true);

    // mousedown sacaría el foco del nombre, y la lista se cerraría antes de elegir
    sugeridos.addEventListener('mousedown', function (e) { e.preventDefault(); });
    sugeridos.addEventListener('click', function (e) {
        var li = e.target.closest('li[data-i]');

        if (li) {
            elegirSugerido(Number(li.getAttribute('data-i')));
        }
    });
    campo.addEventListener('blur', function () { window.setTimeout(cerrarSugeridos, 150); });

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
