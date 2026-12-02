/*
 * Registrar con la cámara del celular (resources/views/capturas/celular.blade.php, App\Services\CapturaEtiquetas):
 * la cámara de atrás, el botón grande que toma la foto, «Escribir» para mandar un paquete a mano y la lista de lo que
 * se mandó, con «Deshacer».
 *
 * - Cada foto sale del cuadro de la cámara, achicada a 1568 px de lado y en JPEG (unos 300 KB): se manda al servidor,
 *   que la lee (OCR.space) y la pone en la lista de la PC. Se puede seguir fotografiando mientras se leen las de antes:
 *   van de a dos a la vez, en orden. Si no hay red, cada una se vuelve a intentar sola.
 * - «Galería» manda fotos ya tomadas (también varias), enderezadas y achicadas igual.
 * - «Escribir» (Registrar entre varios) abre un formulario corto: el nombre, el celular, qué es y el tamaño. Se queda
 *   abierto para escribir uno detrás de otro; mientras tanto se suelta la cámara.
 * - El tamaño elegido (la tarifa: Bs 3, 5 o 7) va con cada foto y con lo escrito. Se recuerda en este celular.
 * - Cada 5 segundos pregunta cómo va el recibo: arriba, «Recibo de Tienda Sol: 32 paquetes · Ana 12 · tú 10». Al
 *   volver a abrir la página trae lo que ya había mandado. Preguntar no cuenta como uso de la sesión.
 * - Al salir de la pestaña o de la app se suelta la cámara (su luz se apaga) y al volver se abre de nuevo. Mientras se
 *   mira, la pantalla no se apaga sola (si el navegador lo deja).
 * - Lo de cada paquete se escribe con textContent: lo leído viene de una etiqueta, nunca se muestra como HTML.
 *
 * Si algo de esto falla, la página sigue andando: sin cámara quedan «Galería» y «Escribir».
 */
(function () {
    'use strict';

    var LADO = 1568;
    var CALIDAD = 0.85;
    var A_LA_VEZ = 2;
    var REINTENTOS = 4;
    var EN_LISTA = 40;
    var ENTRE_FOTOS_MS = 450;
    var ESTADO_MS = 5000;
    var CLAVE_TAMANO = 'encarbox-captura-tamano';

    var ERRORES = {
        inseguro: ['Aquí la cámara no funciona', 'El navegador solo deja usar la cámara con https. Abre el registro otra vez, o usa «Galería» o «Escribir».'],
        sin_soporte: ['Este navegador no deja usar la cámara', 'Prueba con Chrome actualizado, o usa «Galería» o «Escribir».'],
        bloqueada: ['La cámara está bloqueada', 'Abre los permisos del navegador, elige Cámara → Permitir y toca «Volver a intentar». Mientras tanto, «Galería» y «Escribir» sirven.'],
        sin_camara: ['No encontramos una cámara', 'Este equipo no tiene cámara. Usa «Galería» o «Escribir».'],
        no_abre: ['No se pudo abrir la cámara', 'Si el navegador te preguntó, elige Permitir. Si otra aplicación la está usando, ciérrala. Después toca «Volver a intentar».'],
    };

    var raiz = document.querySelector('.cc');

    if (!raiz || !raiz.dataset.subir) {
        return;
    }

    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var video = raiz.querySelector('.cc-video');
    var caja = raiz.querySelector('.cc-error');
    var disparo = raiz.querySelector('.cc-disparo');
    var linterna = raiz.querySelector('.cc-linterna');
    var galeria = raiz.querySelector('.cc-galeria input');
    var destello = raiz.querySelector('.cc-destello');
    var aviso = raiz.querySelector('.cc-aviso');
    var lista = raiz.querySelector('.cc-lista');
    var modelo = raiz.querySelector('.cc-modelo');
    var cuentaEl = raiz.querySelector('.cc-cuenta');
    var resumen = raiz.querySelector('.cc-resumen');
    var hoja = raiz.querySelector('.cc-escribir');
    var formulario = hoja ? hoja.querySelector('form') : null;

    var flujo = null;
    var abriendo = false;
    var luz = false;
    var ultimaFoto = 0;
    var cola = [];
    var subiendo = 0;
    var mandadas = 0;
    var cerrada = false;
    var despierta = null;
    var escribiendo = false;
    var tamano = null;
    var reloj = null;
    var preguntando = false;
    var restaurado = false;
    var avisoPc = false;

    // ── el tamaño ─────────────────────────────────────────────────────────────────────────────────────────────────

    // El que se eligió la última vez en este celular, si sigue en la lista; si no, el de siempre
    function tamanoInicial() {
        var guardado = null;
        try { guardado = window.localStorage.getItem(CLAVE_TAMANO); } catch (e) { /* sin guardado */ }

        var opciones = Array.prototype.map.call(raiz.querySelectorAll('.cc-tamano__opcion'), function (b) { return b.dataset.bs; });

        return guardado && opciones.indexOf(guardado) !== -1 ? guardado : (raiz.dataset.tamano || opciones[0] || null);
    }

    function elegirTamano(bs, guardar) {
        tamano = bs;

        Array.prototype.forEach.call(raiz.querySelectorAll('.cc-tamano'), function (grupo) {
            var detalle = '';

            Array.prototype.forEach.call(grupo.querySelectorAll('.cc-tamano__opcion'), function (b) {
                var es = Number(b.dataset.bs) === Number(bs);
                b.setAttribute('aria-checked', es ? 'true' : 'false');
                b.tabIndex = es ? 0 : -1;
                if (es) detalle = b.dataset.detalle || '';
            });

            var texto = grupo.querySelector('.cc-tamano__detalle');
            if (texto) texto.textContent = detalle;
        });

        if (guardar) {
            try { window.localStorage.setItem(CLAVE_TAMANO, String(bs)); } catch (e) { /* no se recuerda, nada más */ }
        }
    }

    Array.prototype.forEach.call(raiz.querySelectorAll('.cc-tamano__opciones'), function (grupo) {
        grupo.addEventListener('click', function (e) {
            var b = e.target.closest('.cc-tamano__opcion');
            if (b) elegirTamano(b.dataset.bs, true);
        });

        // Con el teclado, las flechas pasan de uno a otro, como un grupo de radios
        grupo.addEventListener('keydown', function (e) {
            if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].indexOf(e.key) === -1) return;
            var botones = Array.prototype.slice.call(grupo.querySelectorAll('.cc-tamano__opcion'));
            var i = botones.indexOf(document.activeElement);
            if (i === -1) return;
            e.preventDefault();
            var j = (i + (e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 1) + botones.length) % botones.length;
            elegirTamano(botones[j].dataset.bs, true);
            botones[j].focus();
        });
    });

    // ── la cámara ─────────────────────────────────────────────────────────────────────────────────────────────────

    function abrirCamara() {
        if (abriendo || flujo || cerrada || escribiendo || document.hidden) {
            return;
        }

        if (window.isSecureContext === false) {
            return mostrarError('inseguro');
        }

        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            return mostrarError('sin_soporte');
        }

        abriendo = true;

        navigator.mediaDevices.getUserMedia({
            audio: false,
            video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } },
        }).then(function (s) {
            abriendo = false;

            // Se fue de la página (o abrió «Escribir») mientras se abría: se suelta enseguida
            if (document.hidden || cerrada || escribiendo) {
                s.getTracks().forEach(function (p) { p.stop(); });
                return;
            }

            flujo = s;
            video.srcObject = s;
            var juego = video.play();
            if (juego && juego.catch) juego.catch(function () {});
            caja.hidden = true;
            disparo.disabled = false;
            mirarLinterna();
        }, function (err) {
            abriendo = false;
            diagnosticar(err);
        });
    }

    function cerrarCamara() {
        if (flujo) {
            flujo.getTracks().forEach(function (p) {
                try { p.stop(); } catch (e) { /* ya estaba parada */ }
            });
        }

        flujo = null;
        luz = false;
        video.srcObject = null;
        linterna.hidden = true;
        linterna.setAttribute('aria-pressed', 'false');
    }

    // «NotFoundError» sale también cuando falta el permiso: se averigua cuál de las dos es
    function diagnosticar(err) {
        var nombre = err && err.name ? err.name : '';

        if (nombre === 'NotAllowedError' || nombre === 'SecurityError') return mostrarError('bloqueada');
        if (nombre === 'NotReadableError' || nombre === 'AbortError') return mostrarError('no_abre');

        var permiso = navigator.permissions && navigator.permissions.query
            ? navigator.permissions.query({ name: 'camera' }).then(function (r) { return r.state; }, function () { return null; })
            : Promise.resolve(null);

        permiso.then(function (estado) {
            if (estado === 'denied') return mostrarError('bloqueada');

            var hay = navigator.mediaDevices && navigator.mediaDevices.enumerateDevices
                ? navigator.mediaDevices.enumerateDevices().then(function (l) {
                    return l.some(function (d) { return d.kind === 'videoinput'; });
                }, function () { return true; })
                : Promise.resolve(true);

            return hay.then(function (si) { mostrarError(si ? 'no_abre' : 'sin_camara'); });
        });
    }

    function mostrarError(tipo) {
        cerrarCamara();
        var texto = ERRORES[tipo] || ERRORES.no_abre;
        caja.querySelector('.cc-error__titulo').textContent = texto[0];
        caja.querySelector('.cc-error__detalle').textContent = texto[1];
        caja.hidden = false;
        disparo.disabled = true;
    }

    function mirarLinterna() {
        try {
            var pista = flujo && flujo.getVideoTracks()[0];
            var puede = pista && pista.getCapabilities && pista.getCapabilities().torch;
            linterna.hidden = !puede;
        } catch (e) {
            linterna.hidden = true;
        }
    }

    linterna.addEventListener('click', function () {
        var pista = flujo && flujo.getVideoTracks()[0];

        if (!pista) return;

        var quiere = !luz;
        pista.applyConstraints({ advanced: [{ torch: quiere }] }).then(function () {
            luz = quiere;
            linterna.setAttribute('aria-pressed', luz ? 'true' : 'false');
        }, function () { /* este celular no la deja prender */ });
    });

    raiz.querySelector('.cc-reintentar').addEventListener('click', function () {
        caja.hidden = true;
        abrirCamara();
    });

    // ── tomar la foto ─────────────────────────────────────────────────────────────────────────────────────────────

    disparo.addEventListener('click', function () {
        var ahora = Date.now();

        if (!flujo || !video.videoWidth || ahora - ultimaFoto < ENTRE_FOTOS_MS || cerrada) {
            return;
        }

        ultimaFoto = ahora;
        var lienzo = achicado(video, video.videoWidth, video.videoHeight);

        destello.classList.remove('cc-destello--ya');
        void destello.offsetWidth;
        destello.classList.add('cc-destello--ya');

        try { if (navigator.vibrate) navigator.vibrate(30); } catch (e) { /* sin vibración */ }

        lienzo.toBlob(function (foto) {
            if (foto) agregar(foto);
        }, 'image/jpeg', CALIDAD);
    });

    // Fotos ya tomadas: enderezadas (createImageBitmap lee el giro que guardó la cámara) y achicadas igual
    galeria.addEventListener('change', function () {
        var archivos = Array.prototype.slice.call(galeria.files || []);
        galeria.value = '';

        archivos.forEach(function (archivo) {
            if (!/^image\//.test(archivo.type || '') || cerrada) return;

            var leer = window.createImageBitmap ? window.createImageBitmap(archivo) : Promise.reject(new Error('sin createImageBitmap'));

            leer.then(function (imagen) {
                achicado(imagen, imagen.width, imagen.height).toBlob(function (foto) {
                    agregar(foto || archivo);
                }, 'image/jpeg', CALIDAD);
            }, function () {
                agregar(archivo);
            });
        });
    });

    function achicado(origen, ancho, alto) {
        var escala = Math.min(1, LADO / Math.max(ancho, alto, 1));
        var lienzo = document.createElement('canvas');
        lienzo.width = Math.max(1, Math.round(ancho * escala));
        lienzo.height = Math.max(1, Math.round(alto * escala));
        lienzo.getContext('2d').drawImage(origen, 0, 0, lienzo.width, lienzo.height);

        return lienzo;
    }

    // ── mandarla y mostrar lo que se leyó ─────────────────────────────────────────────────────────────────────────

    function nuevoItem() {
        var item = modelo.content.firstElementChild.cloneNode(true);
        lista.insertBefore(item, lista.firstChild);

        // Los de más abajo ya no hacen falta a la vista
        while (lista.children.length > EN_LISTA) {
            var viejo = lista.lastElementChild;
            if (viejo._url) URL.revokeObjectURL(viejo._url);
            lista.removeChild(viejo);
        }

        return item;
    }

    function agregar(foto) {
        var item = nuevoItem();
        var url = URL.createObjectURL(foto);
        item.querySelector('.cc-item__foto').src = url;
        item._url = url;

        mandadas++;
        contar();
        cola.push({ foto: foto, item: item, intentos: 0, tamano: tamano });
        siguiente();
    }

    function siguiente() {
        while (subiendo < A_LA_VEZ && cola.length) {
            subir(cola.shift());
        }
    }

    function subir(tarea) {
        subiendo++;

        var datos = new FormData();
        datos.append('foto', tarea.foto, 'etiqueta.jpg');
        if (tarea.tamano) datos.append('tarifa', tarea.tamano);

        mandar(raiz.dataset.subir, datos).then(function (res) {
            subiendo--;

            if (res.estado === 200 && res.d.ok) {
                pintar(tarea.item, res.d.captura);
                avisarPc(res.d.pc);
                pedirEstadoPronto();
            } else if (res.estado === 410 || res.d.cerrada) {
                fallo(tarea.item, 'No llegó: el registro de la PC ya terminó.');
                terminar(res.d.mensaje);
            } else if (res.estado === 401) {
                fallo(tarea.item, 'No llegó: tu sesión se cerró.');
                sesionCerrada();
            } else if (res.estado === 419) {
                fallo(tarea.item, 'No llegó: la página venció.');
                paginaVencida();
            } else if (res.estado === 422 || res.estado === 403) {
                fallo(tarea.item, primerError(res.d) || 'No se pudo mandar esta foto.');
            } else {
                otraVez(tarea, res.estado === 429 ? 8000 : null);
            }

            siguiente();
        }, function () {
            subiendo--;
            otraVez(tarea, null);
            siguiente();
        });
    }

    function mandar(url, datos) {
        return fetch(url, {
            method: 'POST',
            body: datos,
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) { return { estado: r.status, d: d || {} }; });
        });
    }

    // Sin red o con el servidor ocupado: se vuelve a intentar sola, cada vez más espaciado
    function otraVez(tarea, espera) {
        tarea.intentos++;

        if (tarea.intentos > REINTENTOS) {
            fallo(tarea.item, 'No se pudo mandar. Toca «Reintentar».', function () {
                tarea.intentos = 0;
                ponerEstado(tarea.item, 'leyendo', 'Leyendo…', '', '', '');
                cola.push(tarea);
                siguiente();
            });
            return;
        }

        tarea.item.querySelector('.cc-item__nota').textContent = 'Sin conexión: se vuelve a intentar…';
        setTimeout(function () {
            cola.unshift(tarea);
            siguiente();
        }, espera || 2000 * tarea.intentos);
    }

    function primerError(d) {
        if (d && d.errors) {
            for (var campo in d.errors) {
                if (d.errors[campo] && d.errors[campo][0]) return d.errors[campo][0];
            }
        }

        return d && (d.mensaje || d.message) ? (d.mensaje || d.message) : null;
    }

    function pintar(item, c) {
        item.dataset.id = c.id;

        // Escrito a mano: sin foto, la mano en su lugar
        var mano = !!c.a_mano;
        item.querySelector('.cc-item__mano').hidden = !mano;
        var img = item.querySelector('.cc-item__foto');
        img.hidden = mano;
        if (!mano && !img.getAttribute('src') && c.foto) img.src = c.foto;

        var detalle = c.detalle || '';

        if (c.estado === 'deshecha') {
            return ponerEstado(item, 'deshecha', c.nombre || 'Deshecho', c.celular || '', detalle, 'Deshecho: no va a la lista de la PC.');
        }

        if (c.estado === 'leyendo') {
            ponerEstado(item, 'leyendo', 'Leyendo…', '', detalle, '');
        } else if (c.estado === 'sin_leer' || (!c.nombre && !c.celular)) {
            ponerEstado(item, 'sin_leer', 'No se pudo leer', '', detalle, c.motivo || 'Escribe los datos en la PC, mirando la foto.');
        } else {
            var dudas = c.dudas || [];
            var nota = dudas.indexOf('celular') !== -1 && dudas.indexOf('nombre') !== -1
                ? 'En la PC: revisa el nombre y el celular.'
                : dudas.indexOf('celular') !== -1 ? 'En la PC: revisa el celular.'
                : dudas.indexOf('nombre') !== -1 ? 'En la PC: revisa el nombre.'
                : 'En la lista de la PC.';

            ponerEstado(item, dudas.length ? 'duda' : 'leida', c.nombre || 'Sin nombre', c.celular || 'Sin celular', detalle, nota);
        }

        boton(item, 'Deshacer', function () { deshacer(item); });
    }

    function ponerEstado(item, estado, nombre, celular, detalle, nota) {
        item.dataset.estado = estado;
        item.querySelector('.cc-item__nombre').textContent = nombre;
        item.querySelector('.cc-item__celular').textContent = celular;
        item.querySelector('.cc-item__detalle').textContent = detalle || '';
        item.querySelector('.cc-item__nota').textContent = nota;
        boton(item, null);
    }

    function fallo(item, nota, reintentar) {
        ponerEstado(item, 'error', 'No llegó', '', '', nota);
        mandadas = Math.max(0, mandadas - 1);
        contar();

        if (reintentar) {
            boton(item, 'Reintentar', function () {
                mandadas++;
                contar();
                reintentar();
            });
        }
    }

    function boton(item, texto, alTocar) {
        var b = item.querySelector('.cc-item__boton');
        b.hidden = !texto;
        b.disabled = false;
        b.textContent = texto || '';
        b.onclick = alTocar || null;
    }

    function deshacer(item) {
        var id = item.dataset.id;
        var b = item.querySelector('.cc-item__boton');

        if (!id) return;

        b.disabled = true;

        mandar(raiz.dataset.deshacer.replace(/\/0$/, '/' + encodeURIComponent(id)), null).then(function (res) {
            if (res.estado === 200 && res.d.ok) {
                ponerEstado(item, 'deshecha', item.querySelector('.cc-item__nombre').textContent, item.querySelector('.cc-item__celular').textContent, item.querySelector('.cc-item__detalle').textContent, 'Deshecho: no va a la lista de la PC.');
                mandadas = Math.max(0, mandadas - 1);
                contar();
                pedirEstadoPronto();
            } else {
                b.disabled = false;
                if (res.estado === 410) terminar(res.d.mensaje);
                else if (res.estado === 401) sesionCerrada();
                else if (res.estado === 419) paginaVencida();
                else item.querySelector('.cc-item__nota').textContent = primerError(res.d) || 'No se pudo deshacer: inténtalo de nuevo.';
            }
        }, function () {
            b.disabled = false;
            item.querySelector('.cc-item__nota').textContent = 'Sin conexión: no se pudo deshacer. Inténtalo de nuevo.';
        });
    }

    function contar() {
        cuentaEl.textContent = mandadas === 1 ? '1 tuyo' : mandadas + ' tuyos';
    }

    function avisar(texto, esError, accion, alTocar) {
        if (!texto) {
            aviso.hidden = true;
            return;
        }

        aviso.textContent = texto + (accion ? ' ' : '');
        aviso.dataset.tipo = esError ? 'error' : '';

        if (accion) {
            var b = document.createElement('button');
            b.type = 'button';
            b.textContent = accion;
            b.addEventListener('click', alTocar);
            aviso.appendChild(b);
        }

        aviso.hidden = false;
    }

    // Si la PC no está mirando el registro, se dice; cuando vuelve, el aviso se va (si era ese)
    function avisarPc(mirando) {
        if (cerrada) return;

        if (mirando === false) {
            avisoPc = true;
            avisar('La PC no está mirando este registro: ábrelo en la PC para ver los paquetes. Lo que mandes se guarda igual.');
        } else if (mirando === true && avisoPc) {
            avisoPc = false;
            avisar(null);
        }
    }

    // El registro de la PC ya terminó: no se manda nada más
    function terminar(mensaje) {
        cerrada = true;
        cola = [];
        clearInterval(reloj);
        cerrarCamara();
        cerrarEscribir();
        disparo.disabled = true;
        raiz.classList.add('cc--terminado');
        avisar(mensaje || 'El registro de la PC ya terminó.', true);
    }

    function sesionCerrada() {
        cola = [];
        avisar('Tu sesión se cerró.', true, 'Volver a entrar', function () {
            location.href = raiz.dataset.inicio;
        });
    }

    function paginaVencida() {
        avisar('La página venció. Recárgala para seguir.', true, 'Recargar', function () { location.reload(); });
    }

    // ── «Escribir»: un paquete a mano ─────────────────────────────────────────────────────────────────────────────

    var botonAgregar = formulario ? formulario.querySelector('.cc-escribir__agregar') : null;
    var hecho = formulario ? formulario.querySelector('.cc-escribir__hecho') : null;

    function abrirEscribir() {
        if (!hoja || cerrada) return;

        escribiendo = true;
        // Con el formulario a la vista no hace falta la cámara: se suelta (y su luz se apaga)
        cerrarCamara();
        hoja.hidden = false;
        document.documentElement.classList.add('cc-con-hoja');
        limpiarErrores();
        hecho.hidden = true;

        try { formulario.elements.nombre.focus(); } catch (e) { /* sin foco */ }
    }

    function cerrarEscribir() {
        if (!hoja || hoja.hidden) return;

        escribiendo = false;
        hoja.hidden = true;
        document.documentElement.classList.remove('cc-con-hoja');
        abrirCamara();
        try { raiz.querySelector('.cc-abrir-escribir').focus(); } catch (e) { /* sin foco */ }
    }

    function limpiarErrores() {
        Array.prototype.forEach.call(formulario.querySelectorAll('[data-error]'), function (el) {
            el.hidden = true;
            el.textContent = '';
        });
        Array.prototype.forEach.call(formulario.querySelectorAll('[aria-invalid]'), function (el) {
            el.removeAttribute('aria-invalid');
        });
    }

    function mostrarErrores(errores) {
        var primero = null;

        Object.keys(errores || {}).forEach(function (campo) {
            var el = formulario.querySelector('[data-error="' + campo + '"]');
            var entrada = formulario.elements[campo];

            if (el && errores[campo] && errores[campo][0]) {
                el.textContent = errores[campo][0];
                el.hidden = false;
            }

            if (entrada && entrada.setAttribute) {
                entrada.setAttribute('aria-invalid', 'true');
                primero = primero || entrada;
            }
        });

        if (primero) primero.focus();
    }

    if (formulario) {
        raiz.querySelector('.cc-abrir-escribir').addEventListener('click', abrirEscribir);

        Array.prototype.forEach.call(hoja.querySelectorAll('[data-cerrar]'), function (b) {
            b.addEventListener('click', cerrarEscribir);
        });

        hoja.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') cerrarEscribir();
        });

        // Enter en el nombre o el celular pasa al que sigue; en qué es, agrega
        formulario.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || !e.target.name) return;

            if (e.target.name === 'nombre') {
                e.preventDefault();
                formulario.elements.celular.focus();
            } else if (e.target.name === 'celular') {
                e.preventDefault();
                formulario.elements.descripcion.focus();
            }
        });

        formulario.addEventListener('submit', function (e) {
            e.preventDefault();

            if (cerrada || botonAgregar.disabled) return;

            limpiarErrores();

            var nombre = formulario.elements.nombre.value.trim();
            var celular = formulario.elements.celular.value.trim();
            var faltan = {};

            if (!nombre) faltan.nombre = ['Escribe el nombre del destinatario.'];
            if (!celular) faltan.celular = ['Escribe el celular del destinatario.'];

            if (faltan.nombre || faltan.celular) {
                return mostrarErrores(faltan);
            }

            var datos = new FormData();
            datos.append('nombre', nombre);
            datos.append('celular', celular);
            datos.append('descripcion', formulario.elements.descripcion.value.trim());
            if (tamano) datos.append('tarifa', tamano);

            botonAgregar.disabled = true;
            botonAgregar.textContent = 'Agregando…';

            mandar(raiz.dataset.escribir, datos).then(function (res) {
                botonAgregar.disabled = false;
                botonAgregar.textContent = 'Agregar';

                if (res.estado === 200 && res.d.ok) {
                    var item = nuevoItem();
                    pintar(item, res.d.captura);
                    mandadas++;
                    contar();
                    avisarPc(res.d.pc);
                    pedirEstadoPronto();

                    // Listo para el siguiente: el tamaño se queda, lo demás se borra
                    formulario.elements.nombre.value = '';
                    formulario.elements.celular.value = '';
                    formulario.elements.descripcion.value = '';
                    hecho.textContent = '✓ Agregado: ' + (res.d.captura.nombre || nombre) + '. Escribe el siguiente.';
                    hecho.hidden = false;
                    formulario.elements.nombre.focus();
                } else if (res.estado === 422) {
                    mostrarErrores(res.d.errors || {});
                } else if (res.estado === 410 || res.d.cerrada) {
                    terminar(res.d.mensaje);
                } else if (res.estado === 401) {
                    cerrarEscribir();
                    sesionCerrada();
                } else if (res.estado === 419) {
                    cerrarEscribir();
                    paginaVencida();
                } else {
                    hecho.textContent = primerError(res.d) || 'No se pudo agregar. Inténtalo de nuevo.';
                    hecho.hidden = false;
                }
            }, function () {
                botonAgregar.disabled = false;
                botonAgregar.textContent = 'Agregar';
                hecho.textContent = 'Sin conexión: no se agregó. Inténtalo de nuevo.';
                hecho.hidden = false;
            });
        });
    }

    // ── cómo va el recibo ─────────────────────────────────────────────────────────────────────────────────────────

    var pronto = null;

    function pedirEstadoPronto() {
        clearTimeout(pronto);
        pronto = setTimeout(preguntarEstado, 400);
    }

    function preguntarEstado() {
        if (preguntando || cerrada || !raiz.dataset.estado) return;

        preguntando = true;

        fetch(raiz.dataset.estado, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) {
            return r.ok ? r.json() : (r.status === 401 ? { sesion: false } : null);
        }).then(function (d) {
            preguntando = false;

            if (!d) return;
            if (d.sesion === false) return sesionCerrada();
            if (d.cerrada) return terminar(d.mensaje);

            pintarResumen(d);
            avisarPc(d.pc_mirando);

            // Al volver a abrir la página: lo que ya había mandado
            if (!restaurado) {
                restaurado = true;

                if (!lista.children.length && d.mias && d.mias.length) {
                    d.mias.slice().reverse().forEach(function (c) {
                        pintar(nuevoItem(), c);
                    });
                    mandadas = d.mias.filter(function (c) { return c.estado !== 'deshecha'; }).length;
                    contar();
                }
            }
        }, function () {
            preguntando = false;
        });
    }

    // «Recibo de Tienda Sol: 32 paquetes» y debajo «tú 10 · Ana 12 · Juan 10»
    function pintarResumen(d) {
        var total = Number(d.total) || 0;
        var de = d.remitente ? 'Recibo de ' + d.remitente : (d.pc ? 'Registro de ' + d.pc : 'Este registro');
        var personas = (d.personas || []).map(function (p) {
            return (p.tu ? 'tú' : p.nombre) + ' ' + p.cuantos;
        });

        resumen.querySelector('.cc-resumen__total').textContent = de + ': ' + (total === 1 ? '1 paquete' : total + ' paquetes');
        resumen.querySelector('.cc-resumen__personas').textContent = personas.join(' · ');
        resumen.hidden = false;
    }

    function vigilarEstado() {
        clearInterval(reloj);
        if (cerrada) return;
        reloj = setInterval(function () {
            if (!document.hidden) preguntarEstado();
        }, ESTADO_MS);
    }

    // ── la pantalla encendida y la pestaña ────────────────────────────────────────────────────────────────────────

    function mantenerDespierta() {
        try {
            if (!navigator.wakeLock || despierta || document.hidden) return;
            navigator.wakeLock.request('screen').then(function (b) {
                despierta = b;
                b.addEventListener('release', function () { despierta = null; });
            }, function () { /* el navegador no lo deja */ });
        } catch (e) { /* sin esto la pantalla se apaga como siempre */ }
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            cerrarCamara();
        } else {
            abrirCamara();
            mantenerDespierta();
            preguntarEstado();
        }
    });

    window.addEventListener('pagehide', cerrarCamara);

    disparo.disabled = true;
    elegirTamano(tamanoInicial(), false);
    contar();
    abrirCamara();
    mantenerDespierta();
    preguntarEstado();
    vigilarEstado();
})();
