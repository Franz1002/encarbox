/*
 * Sitio público de Encarbox. Sin dependencias.
 *   1. El menú del celular: abrir, cerrar y avisar su estado a los lectores de pantalla.
 *   2. Marcar en el menú la sección que se está viendo.
 * Sin JavaScript el sitio se lee igual: el menú queda desplegado bajo la marca.
 */
(function () {
    'use strict';

    var boton = document.querySelector('[data-menu-boton]');
    var menu = document.querySelector('[data-menu]');

    function abierto() {
        return menu.hasAttribute('data-abierto');
    }

    function abrir(si) {
        menu.toggleAttribute('data-abierto', si);
        boton.setAttribute('aria-expanded', si ? 'true' : 'false');
    }

    if (boton && menu) {
        boton.addEventListener('click', function () {
            abrir(!abierto());
        });

        // Al elegir una sección, el menú se pliega para dejar ver la página
        menu.addEventListener('click', function (e) {
            if (e.target.closest('a')) {
                abrir(false);
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && abierto()) {
                abrir(false);
                boton.focus();
            }
        });
    }

    // La sección a la vista se marca en el menú (solo en el inicio, donde están las secciones)
    var enlaces = {};
    document.querySelectorAll('[data-seccion]').forEach(function (a) {
        enlaces[a.getAttribute('data-seccion')] = a;
    });

    var secciones = Object.keys(enlaces)
        .map(function (id) { return document.getElementById(id); })
        .filter(Boolean);

    if (!secciones.length || !('IntersectionObserver' in window)) {
        return;
    }

    var vistas = {};
    var observador = new IntersectionObserver(function (entradas) {
        entradas.forEach(function (e) {
            vistas[e.target.id] = e.isIntersecting;
        });

        // Gana la primera sección visible, de arriba hacia abajo
        var actual = null;
        secciones.forEach(function (s) {
            if (!actual && vistas[s.id]) {
                actual = s.id;
            }
        });

        Object.keys(enlaces).forEach(function (id) {
            if (id === actual) {
                enlaces[id].setAttribute('aria-current', 'true');
            } else {
                enlaces[id].removeAttribute('aria-current');
            }
        });
    }, { rootMargin: '-35% 0px -55% 0px' });

    secciones.forEach(function (s) {
        observador.observe(s);
    });
})();
