/*
 * "Escanear" en Entregar paquete (App\Filament\Pages\EntregaPaquete): la cámara lee el QR del talón (el adhesivo
 * del paquete, "REF-0457") o el del ticket del destinatario ("ENB-K3A7UV") y abre ese paquete, como al escribirlo.
 *
 * Lo leído se le pasa al servidor (escaneado()), que dice si es de Encarbox (App\Support\CodigoEscaneado::leerQr). Si
 * lo es, la ventana se cierra y la página muestra el paquete; si es otro QR (el enlace de un vendedor, cualquier otro),
 * lo avisa y la cámara sigue mirando. El celular del destinatario se sigue pidiendo para entregar.
 *
 * La lectura la hace qr-scanner 1.4.2 (public/vendor/qr-scanner/, licencia MIT), que se carga recién al tocar
 * "Escanear": usa el lector de QR del navegador si lo trae (Chrome en Android) y, si no (iPhone, Chrome en la
 * computadora), uno propio que corre aparte (un worker). Todo está en el sistema: no le pide nada a otro sitio.
 *
 * Un lector USB escribe en el buscador, como un teclado. Si escribe con esta ventana abierta, lo que escribió se busca
 * igual (tecla()); y al cerrarla, en la computadora, el foco vuelve al buscador y no al botón "Escanear": si no, el
 * Enter del lector apretaría ese botón y volvería a abrir la cámara.
 *
 * El inventario (App\Filament\Pages\Inventario, desde el 28 de noviembre) usa la misma ventana "en continuo"
 * (cfg.continuo): no se cierra al leer un talón, dice qué es cada uno (bien, en otro casillero, para revisar) y se
 * escanea uno detrás de otro. Lo leído va al método cfg.metodo, que devuelve { ok, resultado, mensaje, contexto }; lo
 * que escribe un lector USB va al mismo método, sin cerrar la ventana. "contexto" es el casillero donde se está, con su
 * cuenta y el que sigue ("Listo con B4 · seguir con B5", que llama a cfg.listo sin cerrar la cámara).
 */
(function () {
    'use strict';

    // Un QR que no es de Encarbox no se vuelve a mandar al servidor mientras siga a la vista (la cámara lo lee varias
    // veces por segundo), ni hasta este rato después de dejar de verse
    var REPETIDO_MS = 3000;
    // El aviso de "ese QR no es de Encarbox" vuelve a ser la indicación de siempre este rato después de dejar de verlo
    var AVISO_MS = 4000;
    // Si el servidor no contesta en este rato, la cámara vuelve a mirar. Hace falta: si el pedido falla (sin red, un
    // error del servidor), Livewire nunca resuelve la promesa de $wire.escaneado()
    var ESPERA_MS = 10000;
    var LECTURAS_POR_SEGUNDO = 10;
    // Cuadros seguidos en los que el lector falla por otra cosa que no ver un QR (su worker no cargó): se avisa
    var FALLAS_DEL_LECTOR = 5;
    // Un lector USB escribe cada letra a pocos milisegundos de la anterior; una persona, mucho más despacio
    var ENTRE_TECLAS_MS = 80;
    var LARGO_LECTOR = 6;

    var APUNTA = 'Apunta al QR del talón (el adhesivo del paquete) o al del ticket del destinatario.';
    var BUSCANDO = 'Leído. Buscando el paquete…';
    var AJENO = 'Ese QR no es de un paquete de Encarbox. Apunta al del talón o al del ticket.';
    var SIN_RESPUESTA = 'No se pudo buscar el paquete. Revisa la conexión y vuelve a apuntar al QR.';
    var APUNTA_CONTINUO = 'Apunta al QR del talón: la cámara queda abierta para escanear uno detrás de otro.';

    var ERRORES = {
        inseguro: {
            titulo: 'Aquí la cámara no funciona',
            detalle: 'El navegador solo deja usar la cámara con https. Abre el sistema desde https://encarbox.org/admin, o escribe el número del paquete.',
        },
        sin_soporte: {
            titulo: 'Este navegador no deja usar la cámara',
            detalle: 'Prueba con Chrome o Safari actualizados, o escribe el número del paquete.',
        },
        bloqueada: {
            titulo: 'La cámara está bloqueada',
            detalle: 'Abre los permisos del navegador o de la app, elige Cámara → Permitir y toca "Volver a intentar".',
        },
        sin_camara: {
            titulo: 'No encontramos una cámara',
            detalle: 'Este equipo no tiene cámara, o está desconectada. Escribe el número del paquete o usa un lector de códigos.',
        },
        no_abre: {
            titulo: 'No se pudo abrir la cámara',
            detalle: 'Si el navegador te preguntó, elige Permitir. Si otra aplicación la está usando, ciérrala. Después toca "Volver a intentar".',
        },
        // "Volver a intentar" recarga la página: el navegador recuerda que no pudo bajar la biblioteca (o su worker) y
        // no la vuelve a pedir mientras la página siga abierta
        sin_biblioteca: {
            titulo: 'No se pudo cargar el lector de QR',
            detalle: 'Revisa la conexión a internet y toca "Volver a intentar": se vuelve a cargar la página.',
            recargar: true,
        },
    };

    // La biblioteca, una sola vez por página. Se pide con su dirección completa: así el worker se busca al lado de
    // ella, en public/vendor/qr-scanner/, y no al lado de la página
    var modulo = null;

    function cargar(url) {
        if (!modulo) {
            var pedidos = [import(url)];

            // Sin el lector de QR del navegador, la biblioteca pide su worker recién al leer el primer cuadro, y si no
            // llega se queda mirando sin leer. Se pide ya (es la misma dirección: el navegador no lo baja dos veces)
            if (!('BarcodeDetector' in window)) {
                pedidos.push(import(new URL('qr-scanner-worker.min.js', url).href));
            }

            modulo = Promise.all(pedidos)
                .then(function (m) { return m[0].default; })
                .catch(function (e) {
                    modulo = null; // "Volver a intentar" la vuelve a pedir
                    throw { ebTipo: 'sin_biblioteca', causa: e };
                });
        }

        return modulo;
    }

    // El permiso de la cámara, si el navegador lo dice: 'granted', 'denied', 'prompt' o null
    function permisoCamara() {
        try {
            if (!navigator.permissions || !navigator.permissions.query) return Promise.resolve(null);
            return navigator.permissions.query({ name: 'camera' })
                .then(function (r) { return r.state; }, function () { return null; });
        } catch (e) {
            return Promise.resolve(null);
        }
    }

    // Si el equipo tiene alguna cámara. Ante la duda, sí: el aviso de "no se pudo abrir" sirve igual
    function hayCamara() {
        try {
            return navigator.mediaDevices.enumerateDevices()
                .then(function (lista) {
                    return lista.some(function (d) { return d.kind === 'videoinput'; });
                }, function () { return true; });
        } catch (e) {
            return Promise.resolve(true);
        }
    }

    // Las pistas de la cámara que tiene un video, si las tiene
    function pistas(v) {
        try {
            return v && v.srcObject && v.srcObject.getTracks ? v.srcObject.getTracks() : [];
        } catch (e) {
            return [];
        }
    }

    function vibrar(patron) {
        try {
            if (navigator.vibrate) navigator.vibrate(patron || 60);
        } catch (e) { /* sin vibración */ }
    }

    // Mientras la ventana está abierta, como las ventanas de Filament: la página de atrás no se mueve (sin que salte
    // por la barra de desplazamiento que desaparece) y queda oculta para el lector de pantalla. Devuelve cómo deshacerlo
    function apartarLoDeAtras(caja) {
        var html = document.documentElement;
        var barra = window.innerWidth - html.clientWidth;
        var antes = { overflow: html.style.overflow, padding: html.style.paddingRight };
        html.style.overflow = 'hidden';
        if (barra > 0) html.style.paddingRight = barra + 'px';

        var ocultos = [];
        for (var nodo = caja; nodo && nodo.parentElement && nodo !== document.body; nodo = nodo.parentElement) {
            Array.prototype.forEach.call(nodo.parentElement.children, function (hermano) {
                if (hermano !== nodo && !hermano.hasAttribute('aria-hidden')) {
                    hermano.setAttribute('aria-hidden', 'true');
                    ocultos.push(hermano);
                }
            });
        }

        return function () {
            html.style.overflow = antes.overflow;
            html.style.paddingRight = antes.padding;
            ocultos.forEach(function (h) { h.removeAttribute('aria-hidden'); });
        };
    }

    // En la computadora (con mouse) el foco va al buscador al cerrar, donde escribe el lector USB. En el celular no:
    // ahí abriría el teclado
    function conMouse() {
        try {
            return window.matchMedia('(pointer: fine)').matches;
        } catch (e) {
            return false;
        }
    }

    window.escanearTalon = function (cfg) {
        // Lo de la biblioteca va fuera de los datos de Alpine: así no lo envuelve en los suyos
        var lector = null;          // el QrScanner abierto
        var video = null;           // su <video>: uno nuevo con cada lector
        var turno = 0;              // cambia al abrir, al cerrar y al reiniciar: lo que llega tarde de antes se descarta
        var preferida = 'environment'; // la cámara de atrás; con "Cambiar cámara", la que se eligió
        var ultimo = { texto: null, t: 0, ajeno: false, leido: false };
        var continuo = !!(cfg && cfg.continuo);
        var foco = null;            // dónde estaba el foco al abrir (el botón "Escanear")
        var fallas = 0;             // cuadros seguidos en los que el lector falló (FALLAS_DEL_LECTOR)
        var teclado = { texto: '', t: 0 }; // lo que va escribiendo un lector USB con la ventana abierta
        var alOcultarse = null;     // salir y volver a la pestaña (o a la app) con la ventana abierta
        var pausada = false;        // se soltó la cámara al salir: al volver se abre de nuevo
        var deshacerAtras = null;   // devuelve la página de atrás como estaba (apartarLoDeAtras)
        var relojAviso = null;
        var relojEspera = null;

        return {
            abierto: false,
            // cerrado, cargando, mirando, buscando o error
            estado: 'cerrado',
            aviso: '',
            ajeno: false,      // el aviso es de un QR que no sirve: va en rojo
            tono: '',          // en continuo, qué fue lo último leído (ok, otro, revisar, repetido): el color del aviso
            contexto: null,    // en continuo, el casillero donde se está: { casillero, cuenta, siguiente }
            error: null,       // { titulo, detalle }: por qué no se puede usar la cámara
            linterna: null,    // null si la cámara no tiene; si tiene, si está encendida
            camaras: [],
            ocupado: false,    // prendiendo o apagando la linterna: los botones esperan

            abrir(contexto) {
                if (this.abierto) return;

                foco = document.activeElement;
                this.contexto = continuo && contexto && typeof contexto === 'object' ? contexto : null;
                preferida = 'environment';
                this.abierto = true;

                var self = this;
                var mio = ++turno;
                this.preparar();
                this.vigilarPestana();
                // El video tiene que estar a la vista al crear el lector: oculto, Safari lo pausa y la biblioteca lo esconde.
                // El foco va a la ventana y no a un botón: así el Enter de un lector USB no aprieta nada
                this.$nextTick(function () {
                    if (mio !== turno) return;
                    deshacerAtras = apartarLoDeAtras(self.$refs.caja);
                    try { self.$refs.caja.focus({ preventScroll: true }); } catch (e) { /* sin foco */ }
                    self.encender(mio);
                });
            },

            cerrar() {
                if (!this.abierto) return;

                turno++;
                this.apagar();
                this.dejarDeVigilarPestana();
                this.devolverLoDeAtras();
                this.abierto = false;
                this.estado = 'cerrado';
                this.error = null;

                var antes = foco;
                foco = null;
                try {
                    var buscador = document.querySelector('[data-eb-buscador]');
                    if (conMouse() && buscador) {
                        buscador.focus({ preventScroll: true });
                        buscador.setSelectionRange(buscador.value.length, buscador.value.length);
                    } else if (antes && document.contains(antes) && antes.focus) {
                        antes.focus({ preventScroll: true });
                    }
                } catch (e) { /* sin foco */ }
            },

            // "Volver a intentar": si no cargó la biblioteca, solo recargando la página
            volverAIntentar() {
                if (this.error && this.error.recargar) {
                    window.location.reload();
                    return;
                }
                this.reintentar();
            },

            // Desde cero, con la cámara elegida: "Volver a intentar", "Cambiar cámara" y al volver a la pestaña
            reintentar() {
                if (!this.abierto) return;

                var self = this;
                var mio = ++turno;
                this.apagar();
                this.preparar();
                this.$nextTick(function () {
                    if (mio === turno) self.encender(mio);
                });
            },

            // Todo como recién abierta
            preparar() {
                this.estado = 'cargando';
                this.error = null;
                this.aviso = continuo ? APUNTA_CONTINUO : APUNTA;
                this.ajeno = false;
                this.tono = '';
                this.linterna = null;
                this.camaras = [];
                this.ocupado = false;
                ultimo = { texto: null, t: 0, ajeno: false, leido: false };
                fallas = 0;
            },

            encender(mio) {
                if (window.isSecureContext === false) return this.mostrarError('inseguro');
                if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
                    return this.mostrarError('sin_soporte');
                }

                var self = this;

                cargar(cfg.biblioteca)
                    .then(function (QrScanner) {
                        if (mio !== turno) return; // se cerró mientras cargaba

                        // Un video nuevo con cada lector: el anterior puede tener todavía una pausa de la biblioteca en camino
                        video = document.createElement('video');
                        video.className = 'ebe-video';
                        video.setAttribute('playsinline', '');
                        video.setAttribute('muted', '');
                        video.muted = true;
                        self.$refs.camara.appendChild(video);

                        var este = new QrScanner(video, function (resultado) {
                            self.leido(resultado && resultado.data, mio);
                        }, {
                            returnDetailedScanResult: true,
                            preferredCamera: preferida,
                            maxScansPerSecond: LECTURAS_POR_SEGUNDO,
                            highlightScanRegion: true,
                            highlightCodeOutline: true,
                            // Con el lector de QR del navegador (Chrome en Android) un cuadro sin QR no llega como
                            // NO_QR_CODE_FOUND sino envuelto: "Scanner error: No QR code found"
                            onDecodeError: function (e) {
                                var texto = String((e && e.message) || e);
                                self.fallaDeLectura(texto.indexOf(QrScanner.NO_QR_CODE_FOUND) !== -1, mio);
                            },
                        });
                        lector = este;

                        return este.start().then(function () {
                            if (mio !== turno) return; // se cerró mientras se abría la cámara
                            self.estado = 'mirando';
                            self.extras(este, QrScanner, mio);
                        });
                    })
                    .catch(function (err) {
                        if (mio !== turno) return;
                        self.diagnosticar(err, mio);
                    });
            },

            // La linterna y el botón de cambiar de cámara, si el equipo los tiene
            extras(este, QrScanner, mio) {
                var self = this;

                // El marco de la biblioteca late sin parar: quien pidió menos movimiento en su equipo lo ve quieto
                try {
                    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches && este.$overlay) {
                        este.$overlay.querySelectorAll('svg').forEach(function (svg) {
                            svg.getAnimations().forEach(function (a) { a.cancel(); });
                        });
                    }
                } catch (e) { /* sin animaciones que parar */ }

                este.hasFlash()
                    .then(function (si) { if (mio === turno) self.linterna = si ? false : null; })
                    .catch(function () {});

                QrScanner.listCameras(false)
                    .then(function (lista) { if (mio === turno) self.camaras = lista; })
                    .catch(function () {});
            },

            // Cada cuadro sin QR es un "error" para la biblioteca: eso no se avisa. Otras fallas seguidas son del lector
            // (su worker no cargó): con la cámara funcionando, nunca leería nada
            fallaDeLectura(sinQr, mio) {
                if (mio !== turno || this.estado === 'error') return;

                if (sinQr) {
                    fallas = 0;
                } else if (++fallas >= FALLAS_DEL_LECTOR) {
                    this.mostrarError('sin_biblioteca');
                }
            },

            // Al salir de la pestaña (o de la app) se suelta la cámara, y al volver se abre de nuevo. Lo hace la página y
            // no la biblioteca: la de ella, si se salía y se volvía mientras la cámara se abría, dejaba una encendida, y
            // si al volver la cámara no se podía abrir, no lo decía. Así, si no se puede, lo dice diagnosticar()
            vigilarPestana() {
                var self = this;
                pausada = false;
                alOcultarse = function () {
                    if (!self.abierto) return;

                    if (document.hidden) {
                        if (self.estado === 'error') return;
                        turno++;
                        self.apagar();
                        self.estado = 'cargando';
                        pausada = true;
                    } else if (pausada) {
                        pausada = false;
                        self.reintentar();
                    }
                };
                document.addEventListener('visibilitychange', alOcultarse);
            },

            dejarDeVigilarPestana() {
                if (alOcultarse) {
                    document.removeEventListener('visibilitychange', alOcultarse);
                    alOcultarse = null;
                }
                pausada = false;
            },

            leido(texto, mio) {
                if (mio !== turno || this.estado !== 'mirando' || typeof texto !== 'string' || texto === '') return;

                fallas = 0;
                var ahora = Date.now();

                // El mismo QR otra vez. Si no era de Encarbox, sigue a la vista: se sigue avisando y no se manda. En
                // continuo, uno ya anotado tampoco se manda mientras siga a la vista (la cámara lo lee varias veces por
                // segundo mientras se busca el que sigue)
                if (texto === ultimo.texto && ahora - ultimo.t < REPETIDO_MS) {
                    if (ultimo.ajeno) {
                        ultimo.t = ahora;
                        this.avisarAjeno(mio);
                    } else if (continuo && ultimo.leido) {
                        ultimo.t = ahora;
                    }
                    return;
                }
                ultimo = { texto: texto, t: ahora, ajeno: false, leido: false };

                if (continuo) return this.enviar(texto, false, mio);

                var self = this;
                this.estado = 'buscando';
                this.ajeno = false;
                this.aviso = BUSCANDO;
                clearTimeout(relojAviso);

                // Si el servidor no contesta, la cámara no se queda esperando para siempre. Cada pedido con su reloj:
                // Livewire manda los pedidos de a uno, y la respuesta de uno anterior no puede borrar el de este
                clearTimeout(relojEspera);
                var reloj = setTimeout(function () {
                    if (mio === turno && self.estado === 'buscando') self.sinRespuesta();
                }, ESPERA_MS);
                relojEspera = reloj;

                this.$wire.escaneado(texto).then(function (r) {
                    clearTimeout(reloj);

                    // Es de Encarbox: la página ya muestra el paquete (o el aviso de que no se encontró). Se cierra aunque
                    // la ventana se haya reiniciado mientras tanto (al salir y volver a la pestaña), para no dejar la
                    // cámara encima del paquete
                    if (r && r.ok === true) {
                        if (self.abierto) {
                            vibrar();
                            self.cerrar();
                        }
                        return;
                    }

                    if (mio !== turno) return;

                    // Una respuesta que no es la de escaneado() es un problema del pedido, no un QR ajeno
                    if (!r || typeof r.ok !== 'boolean') {
                        self.sinRespuesta();
                        return;
                    }

                    self.estado = 'mirando';
                    ultimo.ajeno = true;
                    ultimo.t = Date.now();
                    self.avisarAjeno(mio);
                }, function () {
                    clearTimeout(reloj);
                    if (mio === turno) self.sinRespuesta();
                });
            },

            // En continuo: lo leído (con la cámara o con un lector USB) va a cfg.metodo, y la ventana sigue abierta
            enviar(texto, desdeTeclado, mio) {
                var self = this;
                this.estado = 'buscando';
                this.ajeno = false;
                this.tono = '';
                this.aviso = 'Leído. Revisando…';
                clearTimeout(relojAviso);

                clearTimeout(relojEspera);
                var reloj = setTimeout(function () {
                    if (mio === turno && self.estado === 'buscando') self.sinRespuesta();
                }, ESPERA_MS);
                relojEspera = reloj;

                this.$wire.call(cfg.metodo, texto, desdeTeclado).then(function (r) {
                    clearTimeout(reloj);
                    if (mio !== turno) return;

                    if (!r || typeof r.ok !== 'boolean') {
                        self.sinRespuesta();
                        return;
                    }

                    self.estado = 'mirando';
                    if (r.contexto) self.contexto = r.contexto;

                    if (r.ok !== true) {
                        if (!desdeTeclado) {
                            ultimo.ajeno = true;
                            ultimo.t = Date.now();
                        }
                        self.avisarAjeno(mio, r.mensaje);
                        return;
                    }

                    if (!desdeTeclado && ultimo.texto === texto) {
                        ultimo.leido = true;
                        ultimo.t = Date.now();
                    }

                    // Una vibración corta si está bien; dos si hay algo que mirar. Lo repetido, ninguna
                    if (r.resultado === 'ok') vibrar(60);
                    else if (r.resultado !== 'repetido') vibrar([80, 90, 80]);

                    self.tono = typeof r.resultado === 'string' ? r.resultado : '';
                    self.aviso = typeof r.mensaje === 'string' ? r.mensaje : '';
                }, function () {
                    clearTimeout(reloj);
                    if (mio === turno) self.sinRespuesta();
                });
            },

            // "Listo con B4 · seguir con B5", sin cerrar la cámara. Sin otro casillero que revisar, la ventana se cierra
            seguir() {
                if (!continuo || !cfg.listo || this.ocupado || this.estado === 'buscando') return;

                var self = this;
                var mio = turno;
                this.ocupado = true;

                this.$wire.call(cfg.listo).then(function (c) {
                    if (mio !== turno) return;
                    self.ocupado = false;

                    if (!c || !c.casillero || c.terminado) {
                        self.cerrar();
                        return;
                    }

                    self.contexto = c;
                    self.ajeno = false;
                    self.tono = '';
                    self.aviso = 'Ahora en ' + c.casillero + '. Escanea lo que hay ahí.';
                    // Un talón que se vea ahora en el casillero nuevo se anota de nuevo: puede ser el mismo paquete movido
                    ultimo = { texto: null, t: 0, ajeno: false, leido: false };
                }, function () {
                    if (mio !== turno) return;
                    self.ocupado = false;
                    self.sinRespuesta();
                });
            },

            // En rojo mientras ese QR siga a la vista; AVISO_MS después de dejar de verlo, la indicación de siempre
            avisarAjeno(mio, mensaje) {
                var self = this;
                var texto = typeof mensaje === 'string' && mensaje ? mensaje : AJENO;
                this.ajeno = true;
                this.tono = '';
                this.aviso = texto;
                clearTimeout(relojAviso);
                relojAviso = setTimeout(function () {
                    if (mio === turno && self.ajeno && self.aviso === texto) {
                        self.ajeno = false;
                        self.aviso = continuo ? APUNTA_CONTINUO : APUNTA;
                    }
                }, AVISO_MS);
            },

            // Si el QR sigue a la vista se vuelve a mandar, pero no antes de REPETIDO_MS: así el aviso se alcanza a leer
            sinRespuesta() {
                ultimo.t = Date.now();
                ultimo.ajeno = false;
                ultimo.leido = false;
                this.estado = 'mirando';
                this.ajeno = true;
                this.tono = '';
                this.aviso = SIN_RESPUESTA;
            },

            alternarLinterna() {
                if (!lector || this.linterna === null || this.ocupado || this.estado === 'error') return;

                // Apagarla reinicia la cámara dentro de la biblioteca: mientras tanto, los botones esperan
                var self = this;
                var este = lector;
                this.ocupado = true;
                este.toggleFlash()
                    .then(function () { if (lector === este) self.linterna = este.isFlashOn(); })
                    .catch(function () { if (lector === este) self.linterna = null; })
                    .then(function () {
                        if (lector !== este) return;
                        self.ocupado = false;
                        // Si la cámara no volvió (un celular que todavía no la soltó), se avisa en vez de quedarse sin imagen
                        if (!pistas(video).some(function (p) { return p.readyState === 'live'; })) self.mostrarError('no_abre');
                    });
            },

            // Pasa a la cámara que sigue (en el celular, la de adelante y la de atrás; en la computadora, las conectadas).
            // Con un lector nuevo: el cambio de cámara de la biblioteca, repetido rápido, podía dejar una encendida
            cambiarCamara() {
                if (!lector || this.camaras.length < 2 || this.ocupado || this.estado === 'error') return;

                var actual = preferida;
                var enUso = pistas(video).filter(function (p) { return p.kind === 'video'; })[0];
                try {
                    if (enUso) actual = enUso.getSettings().deviceId || actual;
                } catch (e) { /* no se sabe cuál es: va la primera */ }

                var i = -1;
                this.camaras.forEach(function (c, j) { if (c.id === actual) i = j; });
                preferida = this.camaras[(i + 1) % this.camaras.length].id;
                this.reintentar();
            },

            devolverLoDeAtras() {
                if (deshacerAtras) {
                    deshacerAtras();
                    deshacerAtras = null;
                }
            },

            // Con Tab y Shift+Tab el foco da la vuelta dentro de la ventana, sin pasar a lo de atrás
            retenerFoco(e) {
                var caja = this.$refs.caja;
                var botones = Array.prototype.filter.call(
                    caja.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'),
                    function (el) { return !el.disabled && el.getClientRects().length > 0; }
                );
                var activo = document.activeElement;
                var adentro = activo !== caja && caja.contains(activo);

                if (!botones.length) {
                    e.preventDefault();
                    caja.focus();
                } else if (e.shiftKey && (!adentro || activo === botones[0])) {
                    e.preventDefault();
                    botones[botones.length - 1].focus();
                } else if (!e.shiftKey && (!adentro || activo === botones[botones.length - 1])) {
                    e.preventDefault();
                    botones[0].focus();
                }
            },

            // Las teclas con la ventana abierta. Tab no sale de ella. Y un lector USB escribe rápido y termina con Enter:
            // se busca como si lo hubiera escrito en el buscador (que entiende lo que escribe un lector con otro
            // teclado) y la ventana se cierra
            tecla(e) {
                if (e.key === 'Tab') return this.retenerFoco(e);
                if (e.ctrlKey || e.altKey || e.metaKey) return;

                var ahora = Date.now();

                if (e.key === 'Enter') {
                    var texto = teclado.texto;
                    var deLector = texto.length >= LARGO_LECTOR && ahora - teclado.t <= ENTRE_TECLAS_MS * 2;
                    teclado = { texto: '', t: 0 };
                    if (deLector) {
                        e.preventDefault();
                        this.buscarEscrito(texto);
                    }
                    return;
                }

                if (e.key && e.key.length === 1) {
                    if (ahora - teclado.t > ENTRE_TECLAS_MS) teclado.texto = '';
                    teclado.texto += e.key;
                    teclado.t = ahora;
                }
            },

            buscarEscrito(texto) {
                // En continuo se anota como lo de la cámara, y la ventana sigue abierta
                if (continuo) {
                    if (this.estado === 'mirando') {
                        this.enviar(texto, true, turno);
                    } else if (this.estado === 'error') {
                        // Sin cámara la ventana no muestra avisos: se cierra y lo dice la página, como con el buscador
                        this.cerrar();
                        this.$wire.call(cfg.metodo, texto, true);
                    }
                    return;
                }

                this.cerrar();
                // El texto va como dato de "buscar", y no solo en el buscador: si la cámara tenía una lectura en camino,
                // su respuesta pisaría el buscador antes de que salga este pedido. En el buscador se pone para verlo ya
                // (false: sin un pedido aparte)
                this.$wire.$set('busqueda', texto, false);
                this.$wire.buscar(texto);
            },

            // La biblioteca dice "Camera not found." también cuando falta el permiso: se averigua cuál de las dos es
            diagnosticar(err, mio) {
                var self = this;
                var nombre = err && err.name ? err.name : '';

                if (err && err.ebTipo === 'sin_biblioteca') return this.mostrarError('sin_biblioteca');
                if (nombre === 'NotAllowedError' || nombre === 'SecurityError') return this.mostrarError('bloqueada');
                if (nombre === 'NotReadableError' || nombre === 'AbortError') return this.mostrarError('no_abre');

                this.apagar();
                permisoCamara()
                    .then(function (permiso) {
                        if (permiso === 'denied') return 'bloqueada';
                        return hayCamara().then(function (hay) { return hay ? 'no_abre' : 'sin_camara'; });
                    })
                    .then(function (tipo) {
                        if (mio === turno) self.mostrarError(tipo);
                    });
            },

            mostrarError(tipo) {
                this.apagar();
                this.estado = 'error';
                this.error = ERRORES[tipo] || ERRORES.no_abre;
            },

            // Suelta la cámara en el momento (su luz se apaga) y saca el video de la ventana
            apagar() {
                clearTimeout(relojAviso);
                clearTimeout(relojEspera);

                // Primero a mano: si la biblioteca quedó a medio reiniciar, cree que ya no tiene cámara y no la suelta
                pistas(video).forEach(function (p) {
                    try { p.stop(); } catch (e) { /* ya estaba parada */ }
                });

                if (lector) {
                    var este = lector;
                    lector = null;
                    // pause(true) corta la cámara ya; destroy() sola la cortaría recién en 300 ms
                    try {
                        var pausa = este.pause(true);
                        if (pausa && pausa.catch) pausa.catch(function () {});
                    } catch (e) { /* ya estaba parada */ }
                    try { este.destroy(); } catch (e) { /* ya estaba destruida */ }
                }

                video = null;
                this.ocupado = false;
                var camara = this.$refs.camara;
                while (camara && camara.firstChild) camara.removeChild(camara.firstChild);
            },

            // Alpine la llama si la ventana sale de la página
            destroy() {
                turno++;
                this.apagar();
                this.dejarDeVigilarPestana();
                this.devolverLoDeAtras();
            },
        };
    };
})();
