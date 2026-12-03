/*
 * Los efectos del panel (3 de diciembre, a pedido de Franz). Son adornos: si algo falla, el panel sigue igual.
 *
 *   1. El check verde de «salió bien», al entregar un paquete y al registrar un recibo (App\Support\Exito). Llega como
 *      evento del navegador (eb-exito) o, si la pantalla se fue a otra, anotado en window.EncarboxExitoPendiente por
 *      PwaServiceProvider. Se dibuja solo encima de todo, por menos de un segundo, sin tapar ningún toque, y el celular
 *      vibra corto. El aviso de siempre sigue diciendo lo que pasó.
 *   2. Los números de los tableros (Inicio, el reporte de domicilios, las visitas) cuentan rápido hasta su valor la
 *      primera vez que se ven. Una sola vez por número: lo que cambia después se ve tal cual.
 *   3. Los toques en el celular van en public/css/efectos.css.
 *
 * Quien tiene activado en su celular reducir el movimiento ve el check quieto y los números tal cual.
 */
(function () {
    'use strict';

    var quieto = false;
    try {
        quieto = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    } catch (e) { /* navegador viejo: con movimiento */ }

    /* ---------- 1. El check de «salió bien» ---------- */

    var reloj = null;

    function exito(texto) {
        try {
            var viejo = document.querySelector('.eb-exito');
            if (viejo) viejo.remove();
            clearTimeout(reloj);

            var caja = document.createElement('div');
            caja.className = 'eb-exito' + (quieto ? ' eb-exito--quieto' : '');
            // El aviso de Filament ya lo dice para el lector de pantalla: esto no se repite
            caja.setAttribute('aria-hidden', 'true');
            caja.innerHTML =
                '<div class="eb-exito__tarjeta">' +
                    '<svg class="eb-exito__dibujo" viewBox="0 0 52 52">' +
                        '<circle class="eb-exito__circulo" cx="26" cy="26" r="23" fill="none"/>' +
                        '<path class="eb-exito__check" fill="none" d="M15 27 l7.5 7.5 L37.5 19"/>' +
                    '</svg>' +
                    '<span class="eb-exito__texto"></span>' +
                '</div>';
            caja.querySelector('.eb-exito__texto').textContent = String(texto || 'Listo');
            document.body.appendChild(caja);

            if (navigator.vibrate) {
                try { navigator.vibrate(quieto ? 0 : [35, 60, 35]); } catch (e) { /* sin permiso para vibrar */ }
            }

            reloj = setTimeout(function () {
                caja.classList.add('eb-exito--sale');
                setTimeout(function () { caja.remove(); }, 260);
            }, quieto ? 900 : 1100);
        } catch (e) { /* es un adorno */ }
    }

    window.addEventListener('eb-exito', function (evento) {
        var d = evento.detail || {};
        // Livewire puede mandar los datos sueltos o en una lista
        if (Array.isArray(d)) d = d[0] || {};
        exito(d.texto);
    });

    /* ---------- 2. Los números que suben ---------- */

    var contados = typeof WeakSet === 'function' ? new WeakSet() : null;
    var NUMERO = /^(\D*?)(-?\d[\d,]*(?:\.\d+)?)(.*)$/;

    function contar(el) {
        if (!contados || contados.has(el)) return;
        contados.add(el);

        var original = el.textContent;
        var partes = NUMERO.exec(original.trim());
        if (!partes) return;

        var crudo = partes[2];
        var final = parseFloat(crudo.replace(/,/g, ''));
        if (!isFinite(final) || final === 0) return;

        var decimales = crudo.indexOf('.') >= 0 ? crudo.split('.')[1].length : 0;
        var conComas = crudo.indexOf(',') >= 0 || Math.abs(final) >= 1000;
        var antes = partes[1], despues = partes[3];
        var espacioIzq = original.match(/^\s*/)[0], espacioDer = original.match(/\s*$/)[0];

        function escribir(valor) {
            var texto = conComas
                ? valor.toLocaleString('en-US', { minimumFractionDigits: decimales, maximumFractionDigits: decimales })
                : valor.toFixed(decimales);
            return espacioIzq + antes + texto + despues + espacioDer;
        }

        var DURA = 800, inicio = null, escrito = null;

        function paso(t) {
            // Si el número cambió por su cuenta (se actualizó el tablero), se deja como llegó
            if (escrito !== null && el.textContent !== escrito) return;
            if (inicio === null) inicio = t;
            var avance = Math.min(1, (t - inicio) / DURA);
            var suave = 1 - Math.pow(1 - avance, 3);
            escrito = avance >= 1 ? original : escribir(final * suave);
            el.textContent = escrito;
            if (avance < 1) requestAnimationFrame(paso);
        }

        el.textContent = escrito = escribir(0);
        requestAnimationFrame(paso);
    }

    function iniciarNumeros() {
        if (quieto || !contados || !window.requestAnimationFrame || !('IntersectionObserver' in window)) return;

        var mirador = new IntersectionObserver(function (entradas) {
            entradas.forEach(function (entrada) {
                if (!entrada.isIntersecting) return;
                mirador.unobserve(entrada.target);
                contar(entrada.target);
            });
        }, { threshold: 0.4 });

        function buscar(raiz) {
            if (!raiz.querySelectorAll) return;
            raiz.querySelectorAll('.fi-wi-stats-overview-stat-value').forEach(function (el) {
                if (!contados.has(el)) mirador.observe(el);
            });
        }

        buscar(document);
        // Los bloques de los tableros llegan después de abrir la página, y los de abajo recién al bajar
        new MutationObserver(function (cambios) {
            cambios.forEach(function (c) {
                c.addedNodes.forEach(function (n) { if (n.nodeType === 1) buscar(n); });
            });
        }).observe(document.body, { childList: true, subtree: true });
    }

    function arrancar() {
        if (window.EncarboxExitoPendiente) {
            exito(window.EncarboxExitoPendiente);
            window.EncarboxExitoPendiente = null;
        }
        try { iniciarNumeros(); } catch (e) { /* es un adorno */ }
    }

    window.EncarboxEfectos = { exito: exito };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', arrancar);
    else arrancar();
})();
