/*
 * La página del vendedor como una app (resources/views/publico/vendedor.blade.php, 27 de noviembre, a pedido de Franz):
 *
 * - Las pestañas. Se ve una parte a la vez: «Mis paquetes», «Pedidos», «Recojo» o «Mi mes». La dirección dice cuál
 *   (#pedidos, #recojo, #mes): así, al volver de un formulario (PedidosVendedorController y RecojoVendedorController
 *   vuelven a #pedidos y a #recojo), se abre la que tocó. Sin este guion se ven las cuatro, una debajo de la otra, y las
 *   pestañas son enlaces a cada una.
 * - Los filtros y el buscador de «Mis paquetes». Sin este guion no se muestran (solo-js) y se ven todos los paquetes. El
 *   buscador busca en todos los suyos, de cualquier mes (22 de diciembre): lo hace el sistema, y mientras responde, o sin
 *   internet, se filtran por el nombre y el número los que ya están en la página.
 * - El número de la pestaña «Pedidos», que sigue a public/js/pedidos-vendedor.js al anotar o quitar uno.
 */
(function () {
    'use strict';

    var nav = document.querySelector('[data-pestanas]');
    var contenedor = document.querySelector('[data-paneles]');

    if (!nav || !contenedor) {
        return;
    }

    var pestanas = Array.prototype.slice.call(nav.querySelectorAll('[data-pestana]'));
    var paneles = {};

    Array.prototype.forEach.call(contenedor.querySelectorAll('[data-seccion]'), function (panel) {
        paneles[panel.getAttribute('data-seccion')] = panel;
    });

    var primera = pestanas.length ? pestanas[0].getAttribute('data-pestana') : null;
    var activa = null;

    // ------------------------------------------------------------------------------------------------------------
    // Las pestañas

    /** La pestaña que pide la dirección: la de #pedidos, o la del panel donde está lo que nombra (#ped-uno). */
    function deLaDireccion() {
        var id = decodeURIComponent((window.location.hash || '').replace(/^#/, ''));

        if (id === '') {
            return null;
        }

        if (paneles[id]) {
            return id;
        }

        var elemento = document.getElementById(id);
        var panel = elemento && elemento.closest ? elemento.closest('[data-seccion]') : null;

        return panel ? panel.getAttribute('data-seccion') : null;
    }

    function mostrar(id, opciones) {
        opciones = opciones || {};

        if (!paneles[id]) {
            id = primera;
        }

        activa = id;

        pestanas.forEach(function (pestana) {
            var esta = pestana.getAttribute('data-pestana') === id;
            pestana.setAttribute('aria-selected', esta ? 'true' : 'false');
            pestana.setAttribute('tabindex', esta ? '0' : '-1');
        });

        Object.keys(paneles).forEach(function (clave) {
            paneles[clave].classList.toggle('ven-panel--activa', clave === id);
        });

        if (opciones.direccion) {
            try {
                window.history.replaceState(null, '', id === primera ? window.location.pathname + window.location.search : '#' + id);
            } catch (e) {
                // Sin history (un navegador muy viejo): la pestaña cambia igual
            }
        }

        // Lo de la pestaña, desde su principio: si ya había bajado más allá, se vuelve arriba de las pestañas
        if (opciones.subir) {
            var arriba = contenedor.getBoundingClientRect().top + window.pageYOffset - alturaDeArriba();

            if (window.pageYOffset > arriba) {
                window.scrollTo(0, Math.max(0, arriba));
            }
        }
    }

    /** Lo que tapa la parte de arriba de la pantalla: la cabecera y las pestañas, si van fijas arriba. */
    function alturaDeArriba() {
        var alto = 0;
        var cabecera = document.querySelector('.cabecera');

        [cabecera, nav].forEach(function (el) {
            if (!el) {
                return;
            }

            var estilo = window.getComputedStyle(el);

            if (estilo.position === 'sticky' && parseFloat(estilo.top) < window.innerHeight / 2) {
                alto += el.getBoundingClientRect().height;
            }
        });

        return alto;
    }

    pestanas.forEach(function (pestana, i) {
        pestana.addEventListener('click', function (e) {
            e.preventDefault();
            mostrar(pestana.getAttribute('data-pestana'), { direccion: true, subir: true });
        });

        // Con el teclado, como unas pestañas: las flechas pasan de una a otra, Inicio y Fin a la primera y la última
        pestana.addEventListener('keydown', function (e) {
            var siguiente = null;

            if (e.key === 'ArrowRight') {
                siguiente = pestanas[(i + 1) % pestanas.length];
            } else if (e.key === 'ArrowLeft') {
                siguiente = pestanas[(i - 1 + pestanas.length) % pestanas.length];
            } else if (e.key === 'Home') {
                siguiente = pestanas[0];
            } else if (e.key === 'End') {
                siguiente = pestanas[pestanas.length - 1];
            }

            if (siguiente) {
                e.preventDefault();
                siguiente.focus();
                mostrar(siguiente.getAttribute('data-pestana'), { direccion: true });
            }
        });
    });

    // Un enlace dentro de la página a otra parte (#recojo, desde los pedidos) cambia de pestaña
    contenedor.addEventListener('click', function (e) {
        var enlace = e.target.closest ? e.target.closest('a[href^="#"]') : null;
        var id = enlace ? enlace.getAttribute('href').slice(1) : '';

        if (paneles[id] && id !== activa) {
            e.preventDefault();
            mostrar(id, { direccion: true, subir: true });
        }
    });

    // Atrás y adelante del navegador, o un enlace con #pedidos tocado desde otro lado
    window.addEventListener('hashchange', function () {
        var id = deLaDireccion();

        if (id && id !== activa) {
            mostrar(id, { subir: true });
        }
    });

    var alAbrir = deLaDireccion();
    contenedor.classList.add('ven-paneles--pestanas');
    mostrar(alAbrir || primera);

    // Volvió de un formulario (#recojo): el navegador ya bajó hasta ahí, antes de que se escondieran las otras. Se
    // acomoda para que se vea desde el principio de la pestaña.
    if (alAbrir) {
        window.requestAnimationFrame(function () {
            var arriba = contenedor.getBoundingClientRect().top + window.pageYOffset - alturaDeArriba();
            window.scrollTo(0, Math.max(0, arriba));
        });
    }

    // El número de «Pedidos», al anotar o quitar uno (public/js/pedidos-vendedor.js)
    var numeroPedidos = nav.querySelector('[data-cuantos-pedidos]');

    document.addEventListener('pedidos:cuantos', function (e) {
        if (!numeroPedidos || !e.detail) {
            return;
        }

        var cuantos = Number(e.detail.cuantos) || 0;
        numeroPedidos.textContent = String(cuantos);
        numeroPedidos.hidden = cuantos === 0;
    });

    // ------------------------------------------------------------------------------------------------------------
    // Mis paquetes: los filtros y el buscador

    var filtros = document.querySelector('[data-filtros]');

    if (!filtros) {
        return;
    }

    var botones = Array.prototype.slice.call(filtros.querySelectorAll('button[data-filtro]'));
    var buscar = filtros.querySelector('[data-buscar]');
    var panelPaquetes = paneles.paquetes || document;
    var grupos = Array.prototype.slice.call(panelPaquetes.querySelectorAll('[data-grupo]'));
    var sinResultados = panelPaquetes.querySelector('[data-sin-resultados]');
    var filtro = 'todos';

    /** En minúsculas, sin acentos y solo letras y números: «ENB-K3A7UV» y «enb k3a7uv» son lo mismo. */
    function compacto(texto) {
        texto = String(texto || '').toLowerCase();

        if (texto.normalize) {
            texto = texto.normalize('NFD').replace(/[̀-ͯ]/g, '');
        }

        return texto.replace(/[^a-z0-9]+/g, '');
    }

    function aplicar() {
        var buscado = compacto(buscar ? buscar.value : '');
        var visibles = 0;

        grupos.forEach(function (grupo) {
            var enGrupo = 0;

            Array.prototype.forEach.call(grupo.querySelectorAll('[data-texto]'), function (paquete) {
                var pasa = (filtro === 'todos' || paquete.getAttribute('data-filtro') === filtro
                    || (filtro === 'atender' && paquete.hasAttribute('data-atender')))
                    && (buscado === '' || compacto(paquete.getAttribute('data-texto')).indexOf(buscado) !== -1);

                paquete.hidden = !pasa;

                if (pasa) {
                    enGrupo++;
                }
            });

            grupo.hidden = enGrupo === 0;

            var cuenta = grupo.querySelector('.ven-grupo__titulo span');

            if (cuenta) {
                cuenta.textContent = String(enGrupo);
            }

            visibles += enGrupo;
        });

        if (sinResultados) {
            sinResultados.hidden = visibles > 0;
        }
    }

    botones.forEach(function (boton) {
        boton.addEventListener('click', function () {
            filtro = boton.getAttribute('data-filtro');

            botones.forEach(function (b) {
                b.setAttribute('aria-pressed', b === boton ? 'true' : 'false');
            });

            aplicar();
        });
    });

    // Buscar en todo: la respuesta del sistema va en lugar de la lista
    var ESPERA = 350; // milisegundos sin escribir antes de preguntar
    var resultados = panelPaquetes.querySelector('[data-resultados]');
    var recientes = panelPaquetes.querySelector('[data-recientes]');
    var chips = filtros.querySelector('[data-chips]');
    var turno = 0;
    var espera = null;

    function mostrarResultados(html) {
        var hay = html !== null;

        resultados.innerHTML = hay ? html : '';
        resultados.hidden = !hay;
        recientes.hidden = hay;

        // Los filtros son de la lista: con resultados, sus números no serían los de ellos
        if (chips) {
            chips.hidden = hay;
        }
    }

    function buscarEnTodo() {
        var texto = buscar.value.trim();
        var este = ++turno;

        window.clearTimeout(espera);
        aplicar();

        if (compacto(texto).length < 2 || !window.fetch || !resultados || !recientes) {
            if (resultados && recientes) {
                mostrarResultados(null);
            }

            return;
        }

        // Todavía no se sabe si no hay ninguno: se está buscando
        if (sinResultados && !sinResultados.hidden) {
            sinResultados.hidden = true;
        }

        espera = window.setTimeout(function () {
            window.fetch(buscar.getAttribute('data-buscar') + '?q=' + encodeURIComponent(texto), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store'
            }).then(function (respuesta) {
                if (respuesta.status !== 200) {
                    throw new Error(String(respuesta.status));
                }

                return respuesta.text();
            }).then(function (html) {
                // Siguió escribiendo: vale la última
                if (este === turno) {
                    mostrarResultados(html);
                }
            }).catch(function () {
                // Sin internet: queda lo que se encuentra en la página
                if (este === turno) {
                    mostrarResultados(null);
                    aplicar();
                }
            });
        }, ESPERA);
    }

    if (buscar) {
        buscar.addEventListener('input', buscarEnTodo);

        buscar.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && buscar.value !== '') {
                // Escape borra lo buscado
                buscar.value = '';
                buscarEnTodo();
            } else if (e.key === 'Enter') {
                // «Buscar» del teclado del celular: lo esconde, para ver los resultados
                buscar.blur();
            }
        });
    }

    // Si el navegador dejó escrito lo de antes (al volver atrás), se aplica
    if (buscar && buscar.value !== '') {
        buscarEnTodo();
    } else {
        aplicar();
    }
})();
