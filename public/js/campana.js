/*
 * La campana del panel (App\Services\Avisos\AvisosPanel), en la página: cada 20 segundos pregunta qué hay de nuevo.
 * Si hay, lo muestra flotando en la esquina (con "Ver"), suena, pone al día el número de la campana y lo escribe
 * también en la pestaña: "(2) Mapa de domicilios". Lo arranca PwaServiceProvider, solo para quienes cobran
 * (window.EncarboxCampana.iniciar). Si algo falla, se calla: nunca rompe la página.
 *
 * Con varias pestañas abiertas, cada aviso sale flotando una sola vez (se anota en localStorage cuáles ya salieron).
 * Con la pestaña escondida, suena igual y el aviso sale al volver a ella.
 */
(function () {
    'use strict';

    var cfg = null;
    // Hasta cuándo se miró: lo que llegó después es lo nuevo. Compartido entre pestañas
    var DESDE = 'encarbox-campana-desde';
    // Los últimos avisos que ya salieron flotando, para no repetirlos en otra pestaña ni al cambiar de página
    var MOSTRADOS = 'encarbox-campana-mostrados';
    var reloj = null;
    var detenido = false;
    var titulo = document.title;
    var ultimoSinVer = null;
    var audio = null;
    // Los que llegaron con la pestaña escondida: salen al volver a ella
    var pendientes = [];
    // Este navegador recibe los avisos al celular: esos ya suenan en el celular, la página no suena otra vez
    var conAvisosAlCelular = false;

    function leer(clave) {
        try { return localStorage.getItem(clave); } catch (e) { return null; }
    }

    function anotar(clave, valor) {
        try { localStorage.setItem(clave, valor); } catch (e) { /* sin permiso para guardar: puede repetirse alguno */ }
    }

    function mostrados() {
        try { return JSON.parse(leer(MOSTRADOS) || '[]'); } catch (e) { return []; }
    }

    function marcarMostrados(ids) {
        var lista = mostrados();
        ids.forEach(function (id) { if (lista.indexOf(id) === -1) lista.push(id); });
        anotar(MOSTRADOS, JSON.stringify(lista.slice(-60)));
    }

    // ── El sonido: dos notas cortas, hechas con el navegador (sin archivos de audio) ─────────────────

    // El navegador deja sonar recién después de que la persona toca la página (en la app instalada, desde el principio)
    function prepararSonido() {
        try {
            if (!audio) {
                var Contexto = window.AudioContext || window.webkitAudioContext;
                if (!Contexto) return;
                audio = new Contexto();
            }
            if (audio.state === 'suspended') audio.resume().catch(function () {});
        } catch (e) { /* sin sonido */ }
    }

    function sonar() {
        try {
            prepararSonido();
            if (!audio || audio.state !== 'running') return;
            var inicio = audio.currentTime + 0.02;
            [[880, 0], [1318.5, 0.14]].forEach(function (nota) {
                var oscilador = audio.createOscillator();
                var volumen = audio.createGain();
                var t = inicio + nota[1];
                oscilador.type = 'sine';
                oscilador.frequency.value = nota[0];
                volumen.gain.setValueAtTime(0.0001, t);
                volumen.gain.exponentialRampToValueAtTime(0.28, t + 0.015);
                volumen.gain.exponentialRampToValueAtTime(0.0001, t + 0.6);
                oscilador.connect(volumen);
                volumen.connect(audio.destination);
                oscilador.start(t);
                oscilador.stop(t + 0.65);
            });
        } catch (e) { /* sin sonido */ }
    }

    function vibrar() {
        try { if (navigator.vibrate) navigator.vibrate(200); } catch (e) { /* no vibra */ }
    }

    // ── Mostrar ───────────────────────────────────────────────────────────────────────────────────────

    // El aviso flotante de Filament, el mismo de "Guardado", con "Ver"
    function flotar(aviso) {
        if (!window.FilamentNotification) return;
        var flotante = new window.FilamentNotification()
            .title(aviso.titulo)
            .body(aviso.cuerpo)
            .duration(12000);
        if (aviso.icono) flotante.icon(aviso.icono);
        if (aviso.color) flotante.iconColor(aviso.color);
        if (aviso.url && window.FilamentNotificationAction) {
            flotante.actions([new window.FilamentNotificationAction('ver').label('Ver').url(aviso.url).button()]);
        }
        flotante.send();
    }

    // Quien tiene abierta esa conversación ya ve llegar el mensaje: no hace falta avisarle
    function enEsaConversacion(aviso) {
        if (aviso.tipo !== 'mensaje' || !aviso.telefono) return false;
        try {
            return /\/conversaciones$/.test(location.pathname) && new URLSearchParams(location.search).get('tel') === String(aviso.telefono);
        } catch (e) {
            return false;
        }
    }

    function ponerNumero(sinVer) {
        document.title = (sinVer > 0 ? '(' + sinVer + ') ' : '') + titulo;
    }

    // La campana de Filament se vuelve a dibujar con lo de la base (escucha este evento)
    function refrescarCampana() {
        try { if (window.Livewire) window.Livewire.dispatch('databaseNotificationsSent'); } catch (e) { /* sigue con la suya */ }
    }

    // primeraVez: este navegador todavía no había preguntado. Lo que llega ya estaba en la campana: se anota como
    // mostrado, sin mostrarlo
    function recibir(datos, primeraVez) {
        var ahora = Date.parse(datos.ahora);
        var yaSalieron = mostrados();
        var todos = Array.isArray(datos.nuevos) ? datos.nuevos : [];
        var nuevos = primeraVez ? [] : todos.filter(function (aviso) {
            var creado = Date.parse(aviso.creado);
            return yaSalieron.indexOf(aviso.id) === -1
                && !(creado && ahora - creado > cfg.reciente * 60000)
                && !enEsaConversacion(aviso);
        });

        marcarMostrados(todos.map(function (aviso) { return aviso.id; }));
        anotar(DESDE, datos.ahora);

        if (nuevos.length) {
            // Suena si alguno no sonó ya en este mismo equipo, como aviso al celular
            var suena = nuevos.some(function (aviso) { return !(aviso.alCelular && conAvisosAlCelular); });
            if (suena) {
                sonar();
                vibrar();
            }
            if (document.hidden) {
                pendientes = pendientes.concat(nuevos);
            } else {
                nuevos.forEach(flotar);
            }
        }

        if (nuevos.length || datos.apagados > 0 || (ultimoSinVer !== null && datos.sinVer !== ultimoSinVer)) {
            refrescarCampana();
        }

        ultimoSinVer = datos.sinVer;
        ponerNumero(datos.sinVer);
    }

    // ── Preguntar ─────────────────────────────────────────────────────────────────────────────────────

    function programar(ms) {
        clearTimeout(reloj);
        if (!detenido) reloj = setTimeout(preguntar, ms);
    }

    function detener() {
        detenido = true;
        clearTimeout(reloj);
    }

    function preguntar() {
        clearTimeout(reloj);
        var desde = leer(DESDE);
        var url = cfg.url + (desde ? (cfg.url.indexOf('?') === -1 ? '?' : '&') + 'desde=' + encodeURIComponent(desde) : '');

        fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (r) {
                // Sin sesión (se cerró por no usarla) o sin permiso: no tiene sentido seguir preguntando
                if (r.status === 401 || r.status === 403 || r.status === 419) {
                    detener();
                    return null;
                }
                return r.ok ? r.json() : null;
            })
            .then(function (datos) { if (datos) recibir(datos, !desde); })
            .catch(function () { /* sin conexión: se vuelve a preguntar en un rato */ })
            .then(function () { programar(document.hidden ? cfg.cada * 3000 : cfg.cada * 1000); });
    }

    window.EncarboxCampana = {
        iniciar: function (config) {
            try {
                cfg = config;
                titulo = document.title;

                // El sonido se prepara apenas se puede (en la app instalada, enseguida); si no, con el primer toque
                prepararSonido();
                ['pointerdown', 'keydown', 'touchstart'].forEach(function (evento) {
                    window.addEventListener(evento, prepararSonido, { passive: true, capture: true });
                });

                if (window.EncarboxAvisos && window.EncarboxAvisos.activo()) {
                    window.EncarboxAvisos.estado()
                        .then(function (estado) { conAvisosAlCelular = estado === 'activado'; })
                        .catch(function () {});
                }

                // Al volver a la pestaña: los avisos que esperaban, y se pregunta enseguida
                document.addEventListener('visibilitychange', function () {
                    if (document.hidden || detenido) return;
                    pendientes.splice(0).forEach(flotar);
                    preguntar();
                });

                // La primera pregunta, cuando la página ya cargó
                programar(1500);
            } catch (e) { /* sin campana en vivo: la de Filament sigue preguntando sola */ }
        },
    };
})();
