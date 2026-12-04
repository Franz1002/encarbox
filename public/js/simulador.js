/*
 * El simulador del chat de WhatsApp para grabar videos (encarbox.org/simulador, App\Services\SimuladorChat). Se toca
 * como lo haría un cliente y responde con los textos de verdad, que llegan en el guion de la página:
 *
 *   «Quiero domicilio» → el pedido de la ubicación → «Enviar ubicación» → «Gracias…» → la referencia (escrita con el
 *   teclado) → «Listo…» → el cobro con el QR (lo mandaría el personal) → el comprobante (📎 o la cámara → la galería)
 *   → «Recibimos…» → el pago confirmado (también del personal).
 *   «Recoger en oficina» → la dirección y el horario.
 *
 * Nada se guarda ni sale del celular. Para otra toma: mantener apretado «Encarbox» arriba (o tocar ⋮) y «Volver a
 * empezar». El gesto de atrás de Android cierra lo que está abierto encima, como en WhatsApp.
 */
(function () {
    'use strict';

    var raiz = document.querySelector('[data-simulador]');
    var datos = document.querySelector('[data-guion]');
    if (!raiz || !datos) {
        return;
    }

    var guion = JSON.parse(datos.textContent);
    var lista = raiz.querySelector('[data-lista]');
    var chat = raiz.querySelector('[data-chat]');
    var barra = raiz.querySelector('[data-barra]');
    var campo = raiz.querySelector('[data-texto]');
    var RESPUESTA = guion.esperas.respuesta * 1000;
    var PERSONAL = guion.esperas.personal * 1000;
    var CLAVE_AYUDA = 'encarbox-simulador-ayuda';
    var CLAVE_SONIDO = 'encarbox-simulador-sonido';

    // En qué va la toma: inicio, aviso, pidio, ubicacion, referencia, registrado, comprobante, pagando, fin
    var paso = 'inicio';
    var relojes = [];
    var sonido = leer(CLAVE_SONIDO) !== 'no';
    var audio = null;
    var candado = null;
    var foto = null;

    // ── Íconos ────────────────────────────────────────────────────────────────────────────────────────────────────

    var TICKS = '<svg class="sim-ticks sim-ticks--enviado" data-ticks viewBox="0 0 18 11" aria-hidden="true">'
        + '<path d="M1.4 5.9l3.1 3.1 6.9-7.3"/><path class="sim-ticks__otro" d="M8.8 8l1 1 6.9-7.3"/></svg>';
    var RESPONDER = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 9V5.5L3.5 12 10 18.5V15c4.6 0 7.9 1.3 '
        + '10.5 4.5-1-4.6-3.9-9.6-10.5-10.5z" fill="currentColor"/></svg>';
    var PIN = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a6.5 6.5 0 0 0-6.5 6.5c0 4.9 6.5 11.5 6.5 11.5'
        + 's6.5-6.6 6.5-11.5A6.5 6.5 0 0 0 12 3z" fill="none" stroke="currentColor" stroke-width="2"/>'
        + '<circle cx="12" cy="9.5" r="2.3" fill="currentColor"/></svg>';
    var PIN_ROJO = '<svg viewBox="0 0 26 36" aria-hidden="true"><path d="M13 1C6.4 1 1 6.3 1 12.9 1 21.8 13 35 13 35s12-'
        + '13.2 12-22.1C25 6.3 19.6 1 13 1z" fill="#ea4335" stroke="#b3261e"/><circle cx="13" cy="13" r="4.6" '
        + 'fill="#7f1d1d"/></svg>';
    // El botón que abre una página: una flecha que sale de un cuadro, como el de WhatsApp
    var ENLACE = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"'
        + ' fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    var PDF = '<svg class="sim-doc__icono" viewBox="0 0 26 32" aria-hidden="true"><path d="M3 0h14l9 9v20a3 3 0 0 1-3 '
        + '3H3a3 3 0 0 1-3-3V3a3 3 0 0 1 3-3z" fill="#e5483d"/><path d="M17 0v6a3 3 0 0 0 3 3h6z" fill="#f4a29b"/>'
        + '<text x="13" y="25" text-anchor="middle" font-size="7.5" font-weight="700" fill="#fff" '
        + 'font-family="Roboto, Arial, sans-serif">PDF</text></svg>';
    var DOCUMENTO = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3h7l5 5v12a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1'
        + 'V4a1 1 0 0 1 1-1z" fill="#8696a0"/><path d="M14 3v5h5z" fill="#c4ccd1"/></svg>';
    var TIENDA = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9.5V20h16V9.5M3 4h18l1 5c0 1.4-1.1 2.5-2.5 2.5'
        + 'S17 10.4 17 9c0 1.4-1.1 2.5-2.5 2.5S12 10.4 12 9c0 1.4-1.1 2.5-2.5 2.5S7 10.4 7 9c0 1.4-1.1 2.5-2.5 2.5S2 10.4 '
        + '2 9z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>';

    // ── Lo de siempre ─────────────────────────────────────────────────────────────────────────────────────────────

    function leer(clave) {
        try {
            return window.localStorage.getItem(clave);
        } catch (e) {
            return null;
        }
    }

    function guardar(clave, valor) {
        try {
            window.localStorage.setItem(clave, valor);
        } catch (e) {
            // Sin donde guardarlo (incógnito): la próxima vez vuelve a preguntar
        }
    }

    // Todo lo que espera va por aquí, así «Volver a empezar» lo corta
    function despues(ms, accion) {
        var id = window.setTimeout(function () {
            relojes = relojes.filter(function (r) { return r !== id; });
            accion();
        }, ms);
        relojes.push(id);
    }

    function hora() {
        var d = new Date();
        return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }

    function escapar(texto) {
        return String(texto).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // Como lo muestra WhatsApp: *negrita*, y los enlaces y los celulares en azul (tocarlos no hace nada: se graba).
    // El número de paquete, entero en un renglón
    function formatear(texto) {
        var html = escapar(texto)
            .replace(/(^|[\s(«])\*([^*\n]+?)\*(?=$|[\s.,;:!?)»])/g, '$1<strong>$2</strong>')
            .replace(/(https?:\/\/[^\s<]+[^\s<.,;:!?)»])|\b[67]\d{7}\b|\bENB-[A-Z0-9]{6}\b/g, function (todo) {
                return todo.indexOf('ENB-') === 0
                    ? '<span class="sim-codigo">' + todo + '</span>'
                    : '<a href="#" data-enlace>' + todo + '</a>';
            });

        return html.replace(/\n/g, '<br>');
    }

    function fecha() {
        var d = new Date();
        var dos = function (n) { return String(n).padStart(2, '0'); };
        return dos(d.getDate()) + '/' + dos(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + hora();
    }

    function plantilla(nombre) {
        var t = document.querySelector('template[data-plantilla="' + nombre + '"]');
        return t ? t.innerHTML : '';
    }

    function bajar() {
        window.requestAnimationFrame(function () {
            chat.scrollTo({ top: chat.scrollHeight, behavior: 'smooth' });
        });
    }

    // ── Los mensajes ──────────────────────────────────────────────────────────────────────────────────────────────

    // Un mensaje: «entra» lo que manda Encarbox, «sale» lo que manda el cliente. El primero de cada tanda lleva piquito
    function fila(direccion, html, clase) {
        var anterior = lista.lastElementChild;
        var seguido = anterior && anterior.classList.contains('sim-msj--' + direccion);
        var msj = document.createElement('div');
        msj.className = 'sim-msj sim-msj--' + direccion + (seguido ? '' : ' sim-msj--cola');
        msj.innerHTML = '<div class="sim-globo' + (clase ? ' ' + clase : '') + '">' + html + '</div>';
        lista.appendChild(msj);
        bajar();

        return msj;
    }

    function marcaHora(direccion, encima) {
        return '<span class="sim-hora' + (encima ? ' sim-hora--sobre' : '') + '">' + hora()
            + (direccion === 'sale' ? TICKS : '') + '</span>';
    }

    function contenido(direccion, textoHtml) {
        return '<div class="sim-contenido"><div class="sim-texto">' + textoHtml + '<span class="sim-hueco"></span></div>'
            + marcaHora(direccion) + '</div>';
    }

    function entra(html, clase) {
        sonar('entra');
        // Lo que mandó el cliente ya se leyó: sus palomitas, en azul
        lista.querySelectorAll('[data-ticks]').forEach(function (t) {
            t.classList.remove('sim-ticks--enviado');
            t.classList.add('sim-ticks--leido');
        });

        return fila('entra', html, clase);
    }

    function entraTexto(texto) {
        return entra(contenido('entra', formatear(texto)));
    }

    // Un mensaje del sistema con el seguimiento en un botón y, si es la oficina, el pin del mapa debajo (EnlacesWhatsapp)
    function entraConEnlaces(m) {
        var html = contenido('entra', formatear(m.texto));

        if (m.boton) {
            html += '<div class="sim-botones"><button type="button" data-enlace>' + ENLACE + '<span>'
                + escapar(m.boton.texto) + '</span></button></div>';
        }

        entra(html);

        if (m.oficina) {
            despues(900, function () {
                entra('<div class="sim-mapa"><span class="sim-pin">' + PIN_ROJO + '</span></div>'
                    + '<div class="sim-contenido"><div class="sim-texto"><b>Encarbox</b><br>' + escapar(guion.direccion)
                    + '<span class="sim-hueco"></span></div>' + marcaHora('entra') + '</div>', 'sim-globo--mapa');
            });
        }
    }

    function sale(html, clase) {
        sonar('sale');
        var msj = fila('sale', html, clase);
        var ticks = msj.querySelector('[data-ticks]');

        // Enviado (una palomita) y, al rato, entregado (dos)
        despues(700, function () {
            if (ticks) {
                ticks.classList.remove('sim-ticks--enviado');
            }
        });

        return msj;
    }

    // ── La toma ───────────────────────────────────────────────────────────────────────────────────────────────────

    function aviso() {
        var a = guion.aviso;
        var botones = a.botones.map(function (texto, i) {
            return '<button type="button" data-boton="' + i + '">' + RESPONDER + '<span>' + escapar(texto) + '</span></button>';
        }).join('');

        paso = 'aviso';
        entra(
            '<div class="sim-doc">'
                + '<div class="sim-doc__vista" aria-hidden="true">' + plantilla('ticket') + '</div>'
                + '<div class="sim-doc__barra">' + PDF + '<span class="sim-doc__nombre">' + escapar(a.archivo) + '</span></div>'
                + '<div class="sim-doc__datos">1 página · PDF · 52 kB</div>'
            + '</div>'
            + '<div class="sim-contenido">'
                + '<div class="sim-texto">' + formatear(a.texto) + '</div>'
                + '<div class="sim-pie">' + escapar(a.pie) + '<span class="sim-hueco"></span></div>'
                + marcaHora('entra')
            + '</div>'
            + '<div class="sim-botones">' + botones + '</div>',
            'sim-globo--plantilla'
        );
    }

    // Al tocar un botón del aviso, el cliente «responde» citándolo, como en WhatsApp
    function responder(i) {
        if (paso !== 'aviso' || i > 1) {
            // «No deseo avisos» no hace nada aquí, y el aviso se contesta una vez por toma
            return;
        }

        var cita = '<div class="sim-cita"><b>Encarbox</b><span>' + DOCUMENTO + escapar(guion.aviso.archivo) + '</span></div>';
        sale('<div class="sim-contenido">' + cita + '<div class="sim-texto">' + escapar(guion.aviso.botones[i])
            + '<span class="sim-hueco"></span></div>' + marcaHora('sale') + '</div>');

        if (i === 0) {
            paso = 'pidio';
            despues(RESPUESTA, pedirUbicacion);
        } else {
            paso = 'fin';
            despues(RESPUESTA, function () { entraConEnlaces(guion.oficina); });
        }
    }

    function pedirUbicacion() {
        paso = 'ubicacion';
        entra(contenido('entra', formatear(guion.pedirUbicacion))
            + '<div class="sim-botones"><button type="button" data-pedir-ubicacion>' + PIN + '<span>Enviar ubicación</span></button></div>');
    }

    function enviarUbicacion() {
        cerrarTodo();
        sale('<div class="sim-mapa"><span class="sim-pin">' + PIN_ROJO + '</span></div>' + marcaHora('sale', true), 'sim-globo--mapa');

        if (paso === 'ubicacion') {
            paso = 'referencia';
            despues(RESPUESTA, function () { entraTexto(guion.ubicacionRecibida); });
        }
    }

    function enviarTexto(texto) {
        sale(contenido('sale', formatear(texto)));

        if (paso === 'referencia') {
            paso = 'registrado';
            despues(RESPUESTA, function () {
                entraTexto(guion.pedidoRegistrado);
                // Lo que sigue lo manda el personal («Cobrar» en el Mapa de domicilios): aquí llega solo
                despues(PERSONAL, cobro);
            });
        }
    }

    function cobro() {
        paso = 'comprobante';
        entra('<div class="sim-imagen">' + plantilla('qr') + '</div>' + contenido('entra', formatear(guion.cobro)), 'sim-globo--imagen');
    }

    function htmlDeFoto(cual, entera) {
        if (cual === 'comprobante') {
            var svg = plantilla('comprobante').replace('__FECHA__', fecha());
            return entera ? svg.replace('xMidYMin slice', 'xMidYMid meet') : svg;
        }

        return '<img src="' + escapar(cual) + '" alt="">';
    }

    function enviarFoto() {
        if (!foto) {
            return;
        }

        var cual = foto;
        foto = null;
        cerrarTodo();
        sale('<div class="sim-foto">' + htmlDeFoto(cual, false) + '</div>' + marcaHora('sale', true), 'sim-globo--foto');

        if (paso === 'comprobante') {
            paso = 'pagando';
            despues(RESPUESTA, function () {
                entraTexto(guion.comprobanteRecibido);
                // «Confirmar pago», también del personal
                despues(PERSONAL, function () {
                    paso = 'fin';
                    entraConEnlaces(guion.pagoConfirmado);
                });
            });
        }
    }

    function reiniciar(espera) {
        relojes.forEach(window.clearTimeout);
        relojes = [];
        paso = 'inicio';
        foto = null;
        campo.value = '';
        alEscribir();
        lista.innerHTML = '<div class="sim-chip">Hoy</div>'
            + '<div class="sim-meta">' + TIENDA + 'Esta empresa usa un servicio seguro de Meta para administrar este chat. '
            + 'Toca para obtener más información.</div>';
        chat.scrollTop = 0;

        if (espera !== null) {
            despues(espera, aviso);
        }
    }

    // ── Lo que se abre encima, con el gesto de atrás ──────────────────────────────────────────────────────────────

    var pila = [];
    var popsPropios = 0;
    var alCerrar = {
        ayuda: function () {
            guardar(CLAVE_AYUDA, '1');
            reiniciar(1200);
        },
    };

    function pantalla(nombre) {
        return raiz.querySelector('[data-pantalla="' + nombre + '"]');
    }

    function abrir(nombre) {
        if (pila.indexOf(nombre) !== -1 || !pantalla(nombre)) {
            return;
        }

        // Como en WhatsApp: lo que se abre encima cierra el teclado
        if (document.activeElement === campo) {
            campo.blur();
        }

        pantalla(nombre).hidden = false;
        pila.push(nombre);
        window.history.pushState({ simulador: pila.length }, '');
    }

    // Cambia lo de arriba por otra cosa sin tocar el historial (del 📎 a la galería)
    function cambiar(nombre) {
        if (pila.length === 0) {
            abrir(nombre);
            return;
        }

        pantalla(pila[pila.length - 1]).hidden = true;
        pila[pila.length - 1] = nombre;
        pantalla(nombre).hidden = false;
    }

    function ocultarUltima() {
        var nombre = pila.pop();
        if (nombre) {
            pantalla(nombre).hidden = true;
            if (alCerrar[nombre]) {
                alCerrar[nombre]();
            }
        }
    }

    function cerrarUna() {
        if (pila.length === 0) {
            return;
        }
        ocultarUltima();
        popsPropios++;
        window.history.back();
    }

    function cerrarTodo() {
        var cuantas = pila.length;
        if (cuantas === 0) {
            return;
        }
        while (pila.length > 0) {
            ocultarUltima();
        }
        popsPropios++;
        window.history.go(-cuantas);
    }

    window.addEventListener('popstate', function () {
        if (popsPropios > 0) {
            popsPropios--;
            return;
        }
        // El gesto de atrás: cierra lo de arriba
        ocultarUltima();
    });

    // ── El menú del simulador ─────────────────────────────────────────────────────────────────────────────────────

    function textoPrecio() {
        var p = guion.precio;

        if (p.promocion) {
            return 'El cobro va a decir ' + p.total + ': ' + p.domicilio + ' del domicilio con la promoción «' + p.promocion
                + '» (sin ella, ' + p.normal + ') y ' + p.almacenaje + ' de almacenaje.';
        }

        return 'El cobro va a decir ' + p.total + ': ' + p.domicilio + ' del domicilio y ' + p.almacenaje + ' de almacenaje. '
            + 'No hay una promoción encendida: para grabar el precio con descuento, enciéndela en Domicilios → Promociones '
            + 'y vuelve a abrir esta página.';
    }

    raiz.querySelectorAll('[data-precio]').forEach(function (p) {
        p.textContent = textoPrecio();
        p.classList.toggle('sim-menu__precio--sin', !guion.precio.promocion);
    });

    function abrirMenu() {
        raiz.querySelector('[data-sonido]').checked = sonido;
        abrir('menu');
    }

    // Mantener apretado el nombre: invisible en el video, a diferencia de ⋮
    var quien = raiz.querySelector('[data-menu-largo]');
    var apretado = null;

    quien.addEventListener('pointerdown', function () {
        window.clearTimeout(apretado);
        apretado = window.setTimeout(function () {
            apretado = null;
            if (navigator.vibrate) {
                navigator.vibrate(15);
            }
            abrirMenu();
        }, 650);
    });

    ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (evento) {
        quien.addEventListener(evento, function () {
            window.clearTimeout(apretado);
            apretado = null;
        });
    });

    document.addEventListener('contextmenu', function (e) {
        if (e.target !== campo) {
            e.preventDefault();
        }
    });

    raiz.querySelector('[data-abrir-menu]').addEventListener('click', abrirMenu);

    raiz.querySelector('[data-reiniciar]').addEventListener('click', function () {
        cerrarTodo();
        reiniciar(2000);
    });

    raiz.querySelector('[data-sonido]').addEventListener('change', function (e) {
        sonido = e.target.checked;
        guardar(CLAVE_SONIDO, sonido ? 'si' : 'no');
    });

    raiz.querySelector('[data-empezar]').addEventListener('click', cerrarTodo);

    raiz.querySelectorAll('[data-cerrar]').forEach(function (boton) {
        boton.addEventListener('click', cerrarUna);
    });

    // ── Lo que toca el cliente ────────────────────────────────────────────────────────────────────────────────────

    lista.addEventListener('click', function (e) {
        if (e.target.closest('[data-enlace]')) {
            e.preventDefault();
            return;
        }

        var boton = e.target.closest('[data-boton]');
        if (boton) {
            responder(Number(boton.getAttribute('data-boton')));
            return;
        }

        if (e.target.closest('[data-pedir-ubicacion]') && paso === 'ubicacion') {
            abrir('ubicacion');
        }
    });

    raiz.querySelector('[data-enviar-ubicacion]').addEventListener('click', enviarUbicacion);

    function alEscribir() {
        barra.classList.toggle('sim-barra--texto', campo.value.trim() !== '');
    }

    campo.addEventListener('input', alEscribir);
    campo.addEventListener('focus', function () {
        window.setTimeout(bajar, 300);
    });

    // Enviar no cierra el teclado, como en WhatsApp
    var enviar = raiz.querySelector('[data-enviar]');
    enviar.addEventListener('pointerdown', function (e) {
        if (document.activeElement === campo) {
            e.preventDefault();
        }
    });
    enviar.addEventListener('mousedown', function (e) {
        if (document.activeElement === campo) {
            e.preventDefault();
        }
    });

    barra.addEventListener('submit', function (e) {
        e.preventDefault();
        var texto = campo.value.trim();
        if (texto === '') {
            return;
        }
        campo.value = '';
        alEscribir();
        enviarTexto(texto);
    });

    raiz.querySelector('[data-adjuntar]').addEventListener('click', function () {
        if (pila.indexOf('adjuntar') !== -1) {
            cerrarUna();
        } else {
            abrir('adjuntar');
        }
    });

    raiz.querySelector('[data-camara]').addEventListener('click', function () {
        abrir('galeria');
    });

    raiz.querySelectorAll('[data-adjuntar-accion]').forEach(function (boton) {
        boton.addEventListener('click', function () {
            cambiar(boton.getAttribute('data-adjuntar-accion'));
        });
    });

    // La galería: el comprobante de ejemplo va primero
    var miniatura = raiz.querySelector('[data-foto="comprobante"]');
    if (miniatura) {
        miniatura.innerHTML = htmlDeFoto('comprobante', false);
    }

    raiz.querySelectorAll('[data-foto]').forEach(function (boton) {
        boton.addEventListener('click', function () {
            foto = boton.getAttribute('data-foto');
            raiz.querySelector('[data-previa]').innerHTML = htmlDeFoto(foto, true);
            abrir('previa');
        });
    });

    raiz.querySelector('[data-enviar-foto]').addEventListener('click', enviarFoto);

    // Con el teclado abierto el chat se achica: que se siga viendo lo último
    window.addEventListener('resize', function () {
        chat.scrollTop = chat.scrollHeight;
    });

    // ── El sonido de los mensajes y la pantalla encendida ─────────────────────────────────────────────────────────

    // El navegador deja sonar recién después de un toque
    function despertar() {
        if (!audio) {
            var Contexto = window.AudioContext || window.webkitAudioContext;
            if (Contexto) {
                try {
                    audio = new Contexto();
                } catch (e) {
                    audio = null;
                }
            }
        }

        if (audio && audio.state === 'suspended') {
            audio.resume().catch(function () {});
        }

        pantallaEncendida();
    }

    // Un «pop» corto, hecho con el navegador: más agudo al llegar, más grave al salir
    function sonar(tipo) {
        if (!sonido || !audio || audio.state !== 'running') {
            return;
        }

        try {
            var t = audio.currentTime;
            var nota = audio.createOscillator();
            var volumen = audio.createGain();
            nota.type = 'sine';
            nota.frequency.setValueAtTime(tipo === 'entra' ? 620 : 880, t);
            nota.frequency.exponentialRampToValueAtTime(tipo === 'entra' ? 990 : 520, t + 0.08);
            volumen.gain.setValueAtTime(0.0001, t);
            volumen.gain.exponentialRampToValueAtTime(0.16, t + 0.012);
            volumen.gain.exponentialRampToValueAtTime(0.0001, t + 0.17);
            nota.connect(volumen);
            volumen.connect(audio.destination);
            nota.start(t);
            nota.stop(t + 0.19);
        } catch (e) {
            // Sin sonido: el chat sigue igual
        }
    }

    // Que la pantalla no se apague a mitad de una toma
    function pantallaEncendida() {
        if (candado || !('wakeLock' in navigator) || document.visibilityState !== 'visible') {
            return;
        }

        navigator.wakeLock.request('screen').then(function (c) {
            candado = c;
            c.addEventListener('release', function () { candado = null; });
        }).catch(function () {});
    }

    document.addEventListener('pointerdown', despertar, true);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            pantallaEncendida();
        }
    });

    // Para abrirlo como app desde la pantalla de inicio, sin la barra del navegador (public/sw-simulador.js)
    if ('serviceWorker' in navigator && raiz.getAttribute('data-sw')) {
        navigator.serviceWorker.register(raiz.getAttribute('data-sw'), { scope: raiz.getAttribute('data-alcance') || '/simulador' })
            .catch(function () {});
    }

    // ── Al abrir ──────────────────────────────────────────────────────────────────────────────────────────────────

    if (leer(CLAVE_AYUDA)) {
        reiniciar(1500);
    } else {
        // La primera vez, para qué es; el aviso llega al tocar «Empezar»
        reiniciar(null);
        abrir('ayuda');
    }
})();
