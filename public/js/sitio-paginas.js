/*
 * Movimiento de las páginas del sitio público. Sin dependencias.
 *   1. Lo que entra al bajar por la página (data-aparece).
 *   2. El recorrido de un paquete (data-recorrido): avanza solo, paso a paso, y vuelve a empezar.
 *      En "Cómo funciona" cada paso de la lista se puede tocar.
 * Con "reducir movimiento" no hace nada: el CSS ya muestra todo quieto.
 */
(function () {
    'use strict';

    var quieto = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // 1. Aparecer al entrar en la pantalla
    var piezas = document.querySelectorAll('[data-aparece]');

    if (quieto || !('IntersectionObserver' in window)) {
        piezas.forEach(function (p) { p.classList.add('visto'); });
    } else {
        var mirador = new IntersectionObserver(function (entradas) {
            entradas.forEach(function (e) {
                if (e.isIntersecting) {
                    e.target.classList.add('visto');
                    mirador.unobserve(e.target);
                }
            });
        }, { rootMargin: '0px 0px -8% 0px' });

        piezas.forEach(function (p) { mirador.observe(p); });
    }

    // 2. El recorrido
    var PASOS = 6;
    var ESPERA = 2600;      // milisegundos en cada paso
    var PAUSA_FINAL = 4200; // el último se queda un poco más antes de volver a empezar

    document.querySelectorAll('[data-recorrido]').forEach(function (recorrido) {
        var partes = recorrido.querySelectorAll('[data-desde]');
        var botones = recorrido.querySelectorAll('[data-recorrido-paso]');
        var paso = 0;
        var reloj = null;
        var aLaVista = false;

        function mostrar(n) {
            paso = n;

            partes.forEach(function (p) {
                p.classList.toggle('visto', Number(p.getAttribute('data-desde')) <= n);
            });

            botones.forEach(function (b) {
                if (Number(b.getAttribute('data-recorrido-paso')) === n) {
                    b.setAttribute('aria-current', 'step');
                } else {
                    b.removeAttribute('aria-current');
                }
            });
        }

        function seguir() {
            clearTimeout(reloj);

            if (!aLaVista || quieto) {
                return;
            }

            reloj = setTimeout(function () {
                mostrar(paso >= PASOS ? 1 : paso + 1);
                seguir();
            }, paso >= PASOS ? PAUSA_FINAL : ESPERA);
        }

        if (quieto) {
            mostrar(PASOS);
        }

        botones.forEach(function (b) {
            b.addEventListener('click', function () {
                mostrar(Number(b.getAttribute('data-recorrido-paso')));
                seguir();
            });
        });

        // Solo avanza mientras se ve: fuera de la pantalla no gasta nada
        if ('IntersectionObserver' in window) {
            new IntersectionObserver(function (entradas) {
                aLaVista = entradas[0].isIntersecting;

                if (aLaVista && paso === 0) {
                    mostrar(1);
                }

                seguir();
            }, { threshold: 0.25 }).observe(recorrido);
        } else {
            mostrar(PASOS);
        }
    });
})();
