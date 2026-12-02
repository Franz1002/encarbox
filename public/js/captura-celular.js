/*
 * Registrar con la cámara del celular (resources/views/capturas/celular.blade.php, App\Services\CapturaEtiquetas):
 * la cámara de atrás, el botón grande que toma la foto y la lista de lo que se leyó, con «Deshacer».
 *
 * - Cada foto sale del cuadro de la cámara, achicada a 1568 px de lado y en JPEG (unos 300 KB): se manda al servidor,
 *   que la lee (OCR.space) y la pone en la lista de la PC. Se puede seguir fotografiando mientras se leen las de antes:
 *   van de a dos a la vez, en orden. Si no hay red, cada una se vuelve a intentar sola.
 * - «Galería» manda fotos ya tomadas (también varias), enderezadas y achicadas igual.
 * - Al salir de la pestaña o de la app se suelta la cámara (su luz se apaga) y al volver se abre de nuevo. Mientras se
 *   mira, la pantalla no se apaga sola (si el navegador lo deja).
 * - Lo de cada foto se escribe con textContent: lo leído viene de una etiqueta, nunca se muestra como HTML.
 *
 * Si algo de esto falla, la página sigue andando: sin cámara queda «Galería».
 */
(function () {
    'use strict';

    var LADO = 1568;
    var CALIDAD = 0.85;
    var A_LA_VEZ = 2;
    var REINTENTOS = 4;
    var EN_LISTA = 40;
    var ENTRE_FOTOS_MS = 450;

    var ERRORES = {
        inseguro: ['Aquí la cámara no funciona', 'El navegador solo deja usar la cámara con https. Abre el QR otra vez, o usa «Galería» con fotos tomadas con la cámara del celular.'],
        sin_soporte: ['Este navegador no deja usar la cámara', 'Prueba con Chrome actualizado, o usa «Galería» con fotos tomadas con la cámara del celular.'],
        bloqueada: ['La cámara está bloqueada', 'Abre los permisos del navegador, elige Cámara → Permitir y toca «Volver a intentar». Mientras tanto, «Galería» sirve.'],
        sin_camara: ['No encontramos una cámara', 'Este equipo no tiene cámara. Usa «Galería» para mandar fotos.'],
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

    var flujo = null;
    var abriendo = false;
    var luz = false;
    var ultimaFoto = 0;
    var cola = [];
    var subiendo = 0;
    var mandadas = 0;
    var cerrada = false;
    var despierta = null;

    // ── la cámara ─────────────────────────────────────────────────────────────────────────────────────────────────

    function abrirCamara() {
        if (abriendo || flujo || cerrada || document.hidden) {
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

            // Se fue de la página mientras se abría: se suelta enseguida
            if (document.hidden || cerrada) {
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

    function agregar(foto) {
        var item = modelo.content.firstElementChild.cloneNode(true);
        var url = URL.createObjectURL(foto);
        item.querySelector('.cc-item__foto').src = url;
        item._url = url;
        lista.insertBefore(item, lista.firstChild);

        // Las de más abajo ya no hacen falta a la vista
        while (lista.children.length > EN_LISTA) {
            var vieja = lista.lastElementChild;
            if (vieja._url) URL.revokeObjectURL(vieja._url);
            lista.removeChild(vieja);
        }

        mandadas++;
        contar();
        cola.push({ foto: foto, item: item, intentos: 0 });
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

        fetch(raiz.dataset.subir, {
            method: 'POST',
            body: datos,
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) { return { estado: r.status, d: d || {} }; });
        }).then(function (res) {
            subiendo--;

            if (res.estado === 200 && res.d.ok) {
                pintar(tarea.item, res.d.captura);
                avisar(res.d.pc === false
                    ? 'La PC no está mirando este registro: ábrelo en la PC para ver los paquetes. Las fotos se guardan igual.'
                    : null);
            } else if (res.estado === 410 || res.d.cerrada) {
                fallo(tarea.item, 'No llegó: el registro de la PC ya terminó.');
                terminar(res.d.mensaje);
            } else if (res.estado === 401) {
                fallo(tarea.item, 'No llegó: tu sesión se cerró.');
                sesionCerrada();
            } else if (res.estado === 419) {
                fallo(tarea.item, 'No llegó: la página venció.');
                avisar('La página venció. Recárgala para seguir.', true, 'Recargar', function () { location.reload(); });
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

    // Sin red o con el servidor ocupado: se vuelve a intentar sola, cada vez más espaciado
    function otraVez(tarea, espera) {
        tarea.intentos++;

        if (tarea.intentos > REINTENTOS) {
            fallo(tarea.item, 'No se pudo mandar. Toca «Reintentar».', function () {
                tarea.intentos = 0;
                ponerEstado(tarea.item, 'leyendo', 'Leyendo…', '', '');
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

        if (c.estado === 'deshecha') {
            return ponerEstado(item, 'deshecha', c.nombre || 'Foto deshecha', c.celular || '', 'Deshecho: no va a la lista de la PC.');
        }

        if (c.estado === 'sin_leer' || (!c.nombre && !c.celular)) {
            ponerEstado(item, 'sin_leer', 'No se pudo leer', '', c.motivo || 'Escribe los datos en la PC, mirando la foto.');
        } else {
            var dudas = c.dudas || [];
            var nota = dudas.indexOf('celular') !== -1 && dudas.indexOf('nombre') !== -1
                ? 'En la PC: revisa el nombre y el celular.'
                : dudas.indexOf('celular') !== -1 ? 'En la PC: revisa el celular.'
                : dudas.indexOf('nombre') !== -1 ? 'En la PC: revisa el nombre.'
                : 'En la lista de la PC.';

            ponerEstado(item, dudas.length ? 'duda' : 'leida', c.nombre || 'Sin nombre', c.celular || 'Sin celular', nota);
        }

        boton(item, 'Deshacer', function () { deshacer(item); });
    }

    function ponerEstado(item, estado, nombre, celular, nota) {
        item.dataset.estado = estado;
        item.querySelector('.cc-item__nombre').textContent = nombre;
        item.querySelector('.cc-item__celular').textContent = celular;
        item.querySelector('.cc-item__nota').textContent = nota;
        boton(item, null);
    }

    function fallo(item, nota, reintentar) {
        ponerEstado(item, 'error', 'No llegó', '', nota);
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

        fetch(raiz.dataset.deshacer.replace(/\/0$/, '/' + encodeURIComponent(id)), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) { return { estado: r.status, d: d || {} }; });
        }).then(function (res) {
            if (res.estado === 200 && res.d.ok) {
                ponerEstado(item, 'deshecha', item.querySelector('.cc-item__nombre').textContent, item.querySelector('.cc-item__celular').textContent, 'Deshecho: no va a la lista de la PC.');
                mandadas = Math.max(0, mandadas - 1);
                contar();
            } else {
                b.disabled = false;
                if (res.estado === 410) terminar(res.d.mensaje);
                else if (res.estado === 401) sesionCerrada();
                else item.querySelector('.cc-item__nota').textContent = primerError(res.d) || 'No se pudo deshacer: inténtalo de nuevo.';
            }
        }, function () {
            b.disabled = false;
            item.querySelector('.cc-item__nota').textContent = 'Sin conexión: no se pudo deshacer. Inténtalo de nuevo.';
        });
    }

    function contar() {
        cuentaEl.textContent = mandadas === 1 ? '1 foto' : mandadas + ' fotos';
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

    // El registro de la PC ya terminó: no se manda nada más
    function terminar(mensaje) {
        cerrada = true;
        cola = [];
        cerrarCamara();
        disparo.disabled = true;
        avisar(mensaje || 'El registro de la PC ya terminó.', true);
    }

    function sesionCerrada() {
        cola = [];
        avisar('Tu sesión se cerró.', true, 'Volver a entrar', function () {
            location.href = raiz.dataset.inicio;
        });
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
        }
    });

    window.addEventListener('pagehide', cerrarCamara);

    disparo.disabled = true;
    contar();
    abrirCamara();
    mantenerDespierta();
})();
