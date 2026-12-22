/*
 * La nieve (Navidad) y los fuegos artificiales (Año Nuevo) de la portada del inicio. Sin dependencias.
 * Se dibujan en un lienzo detrás del texto. Para no gastar el celular: pocas piezas, 30 cuadros por segundo, y se
 * detiene si la portada no está a la vista o se cambia de pestaña. Con «reducir movimiento» o el ahorro de datos
 * encendido no hace nada.
 */
(function () {
    'use strict';

    var portada = document.querySelector('[data-portada]');
    var fiesta = document.body.getAttribute('data-fiesta');
    var quieto = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var ahorra = navigator.connection && navigator.connection.saveData;

    if (!portada || !fiesta || quieto || ahorra || !('IntersectionObserver' in window)) {
        return;
    }

    var lienzo = document.createElement('canvas');
    var ctx = lienzo.getContext('2d');
    if (!ctx) {
        return;
    }
    lienzo.className = 'fiesta-cielo';
    lienzo.setAttribute('aria-hidden', 'true');
    portada.appendChild(lienzo);

    var CUADRO = 1000 / 30;
    var ancho = 0;
    var alto = 0;
    var aLaVista = false;
    var pedido = null;
    var antes = 0;

    function azar(a, b) {
        return a + Math.random() * (b - a);
    }

    function medir() {
        // Más de 1,5 puntos por píxel no se nota en copos y chispas, y cuesta el doble
        var densidad = Math.min(window.devicePixelRatio || 1, 1.5);
        var w = portada.clientWidth;
        var h = portada.clientHeight;
        if (w === ancho && h === alto) {
            return;
        }
        ancho = w;
        alto = h;
        lienzo.width = Math.round(w * densidad);
        lienzo.height = Math.round(h * densidad);
        ctx.setTransform(densidad, 0, 0, densidad, 0, 0);
    }

    // ---- La nieve
    var copos = [];

    function nuevoCopo(y) {
        var r = azar(1.4, 4.2);
        return { x: azar(0, ancho), y: y, r: r, cae: 16 + r * 11, vaiven: azar(6, 20), fase: azar(0, 6.28), luz: azar(0.45, 0.95) };
    }

    function nevar(seg, ahora) {
        ctx.fillStyle = '#fff';
        copos.forEach(function (c, i) {
            c.y += c.cae * seg;
            if (c.y > alto + 6) {
                copos[i] = c = nuevoCopo(-6);
            }
            ctx.globalAlpha = c.luz;
            ctx.beginPath();
            ctx.arc(c.x + Math.sin(ahora / 1400 + c.fase) * c.vaiven, c.y, c.r, 0, 6.2832);
            ctx.fill();
        });
        ctx.globalAlpha = 1;
        return true;
    }

    // ---- Los fuegos: unos cuantos al abrir la página y termina, para que no cansen
    var COLORES = ['#00e0a0', '#ffd24a', '#fff3c4', '#7df5d0'];
    var porLanzar = 18;
    var espera = 0.3;
    var cohetes = [];
    var chispas = [];

    function lanzar() {
        // En el celular la portada es más alta que la pantalla: estallan donde se está mirando
        var visible = Math.min(alto, window.innerHeight);
        cohetes.push({ x: azar(0.1, 0.9) * ancho, y: visible, meta: azar(0.1, 0.55) * visible, color: COLORES[porLanzar % COLORES.length] });
        porLanzar--;
        espera = azar(0.35, 0.8);
    }

    function estallar(c) {
        var n = ancho < 700 ? 44 : 72;
        // Con el freno, una chispa llega a unas 0,8 veces su fuerza: que el fuego se vea grande también en la computadora
        var fuerza = ancho < 700 ? azar(130, 200) : azar(200, 320);
        for (var i = 0; i < n; i++) {
            var angulo = (i / n) * 6.2832;
            var v = fuerza * azar(0.55, 1);
            chispas.push({ x: c.x, y: c.y, vx: Math.cos(angulo) * v, vy: Math.sin(angulo) * v, vida: 1, dura: azar(1.4, 2.2), color: c.color });
        }
    }

    function fuegos(seg) {
        espera -= seg;
        if (porLanzar > 0 && espera <= 0) {
            lanzar();
        }

        cohetes = cohetes.filter(function (c) {
            c.y -= 520 * seg;
            if (c.y <= c.meta) {
                estallar(c);
                return false;
            }
            ctx.globalAlpha = 0.8;
            ctx.fillStyle = c.color;
            ctx.fillRect(c.x - 1, c.y, 2, 14);
            return true;
        });

        ctx.lineWidth = 2.6;
        ctx.lineCap = 'round';
        var freno = Math.pow(0.3, seg);
        chispas = chispas.filter(function (p) {
            p.vida -= seg / p.dura;
            if (p.vida <= 0) {
                return false;
            }
            p.vx *= freno;
            p.vy = p.vy * freno + 46 * seg;
            p.x += p.vx * seg;
            p.y += p.vy * seg;
            // Brilla casi todo el rato y se apaga al final
            ctx.globalAlpha = Math.min(1, p.vida * 1.8);
            ctx.strokeStyle = p.color;
            ctx.beginPath();
            ctx.moveTo(p.x, p.y);
            ctx.lineTo(p.x - p.vx * 0.09, p.y - p.vy * 0.09);
            ctx.stroke();
            return true;
        });
        ctx.globalAlpha = 1;
        return porLanzar > 0 || cohetes.length > 0 || chispas.length > 0;
    }

    var dibujar = fiesta === 'navidad' ? nevar : fuegos;

    function cuadro(ahora) {
        pedido = null;
        var sigue = true;
        if (ahora - antes >= CUADRO - 2) {
            // Al volver de otra pestaña pasó mucho rato: que no salte todo de golpe
            var seg = Math.min((ahora - antes) / 1000, 0.08);
            antes = ahora;
            ctx.clearRect(0, 0, ancho, alto);
            sigue = dibujar(seg, ahora);
        }
        if (sigue) {
            seguir();
        } else {
            mirador.disconnect();
            document.removeEventListener('visibilitychange', seguir);
            lienzo.remove();
        }
    }

    function seguir() {
        if (aLaVista && !document.hidden && pedido === null) {
            pedido = requestAnimationFrame(cuadro);
        } else if ((!aLaVista || document.hidden) && pedido !== null) {
            cancelAnimationFrame(pedido);
            pedido = null;
        }
    }

    var mirador = new IntersectionObserver(function (entradas) {
        aLaVista = entradas[entradas.length - 1].isIntersecting;
        seguir();
    });

    medir();
    if (fiesta === 'navidad') {
        var cuantos = Math.min(130, Math.round(ancho * alto / 8500));
        for (var i = 0; i < cuantos; i++) {
            copos.push(nuevoCopo(azar(0, alto)));
        }
    }
    window.addEventListener('resize', medir);
    document.addEventListener('visibilitychange', seguir);
    mirador.observe(portada);
})();
