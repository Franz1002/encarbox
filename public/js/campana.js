/*
 * La campana del panel (App\Services\Avisos\AvisosPanel), en la página: cada 20 segundos pregunta qué tiene sin ver de
 * los últimos minutos. Lo nuevo suena, sale flotando en la esquina (con "Ver"), pone al día el número de la campana y
 * lo escribe también en la pestaña: "(2) Mapa de domicilios". Lo arranca PwaServiceProvider, solo para quienes cobran
 * (window.EncarboxCampana.iniciar). Si algo falla, se calla: nunca rompe la página.
 *
 * Con varias pestañas abiertas, cada aviso suena una sola vez en el navegador, aunque llegue a una pestaña escondida, y
 * sale flotando en la que se está mirando (si no se mira ninguna, en la primera a la que se vuelve, si sigue sin ver).
 * Las dos cuentas, qué sonó y qué salió, se guardan en localStorage, compartidas entre las pestañas.
 *
 * A quien ve la impresora de la oficina, la respuesta le trae además cómo está ("impresora"), y el ícono de arriba
 * (resources/views/filament/impresora/icono.blade.php) cambia de color sin recargar la página.
 */
(function () {
    'use strict';

    var cfg = null;
    // Los últimos avisos que ya sonaron en este navegador, y los que ya salieron flotando
    var SONADOS = 'encarbox-campana-sonados';
    var MOSTRADOS = 'encarbox-campana-mostrados';
    var reloj = null;
    var detenido = false;
    var titulo = document.title;
    var ultimoSinVer = null;
    var audio = null;
    // Este navegador recibe los avisos al celular: esos ya suenan en el celular, la página no suena otra vez
    var conAvisosAlCelular = false;

    // ── Lo que ya sonó y lo que ya salió (compartido entre las pestañas) ───────────────────────────────────

    // También en memoria: si el navegador no deja guardar, por lo menos esta página no repite nada
    var memoria = {};

    function guardada(clave) {
        try {
            var valor = JSON.parse(localStorage.getItem(clave) || '[]');
            return Array.isArray(valor) ? valor : [];
        } catch (e) {
            return [];
        }
    }

    function lista(clave) {
        return (memoria[clave] || []).concat(guardada(clave));
    }

    function anotar(clave, nuevos) {
        if (!nuevos.length) return;
        memoria[clave] = (memoria[clave] || []).concat(nuevos).slice(-60);
        var hay = guardada(clave);
        nuevos.forEach(function (id) { if (hay.indexOf(id) === -1) hay.push(id); });
        try { localStorage.setItem(clave, JSON.stringify(hay.slice(-60))); } catch (e) { /* sin permiso: vale la memoria */ }
    }

    function ids(avisos) {
        return avisos.map(function (aviso) { return aviso.id; });
    }

    // ── El sonido: dos notas cortas, hechas con el navegador (sin archivos de audio) ─────────────────

    // El navegador deja sonar recién después de que la persona toca la página o escribe (en la app instalada, desde el
    // principio). En el celular cuenta el toque al soltar el dedo, no al apoyarlo: por eso se escuchan varios eventos
    function prepararSonido() {
        try {
            if (audio && audio.state === 'running') return;
            if (!audio) {
                var Contexto = window.AudioContext || window.webkitAudioContext;
                if (!Contexto) return;
                audio = new Contexto();
            }
            if (audio.state === 'suspended') audio.resume().catch(function () {});
        } catch (e) { /* sin sonido */ }
    }

    function tocar() {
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
    }

    function sonar() {
        try {
            prepararSonido();
            if (!audio) return;
            if (audio.state === 'running') {
                tocar();
                return;
            }
            // Todavía sin permiso para sonar: si el navegador lo da enseguida, suena; si lo da recién con el próximo toque,
            // ya no (sonaría a destiempo)
            var pedido = Date.now();
            audio.resume().then(function () {
                if (audio.state === 'running' && Date.now() - pedido < 1500) tocar();
            }).catch(function () {});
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

    // Quien tiene a la vista esa conversación ya ve llegar el mensaje: no hace falta avisarle
    function enEsaConversacion(aviso) {
        if (document.hidden || aviso.tipo !== 'mensaje' || !aviso.telefono) return false;
        try {
            return /\/conversaciones$/.test(location.pathname) && new URLSearchParams(location.search).get('tel') === String(aviso.telefono);
        } catch (e) {
            return false;
        }
    }

    // El ícono de la impresora de arriba: el punto (verde, rojo o gris) y lo que lee el lector de pantalla
    function ponerImpresora(impresora) {
        try {
            var icono = document.querySelector('.eb-impresora');
            if (!icono || !impresora) return;
            icono.setAttribute('data-color', impresora.color);
            icono.setAttribute('title', impresora.texto);
            var texto = icono.querySelector('.sr-only');
            if (texto) texto.textContent = impresora.texto;
        } catch (e) { /* queda como estaba */ }
    }

    function ponerNumero(sinVer) {
        document.title = (sinVer > 0 ? '(' + sinVer + ') ' : '') + titulo;
    }

    // La campana de Filament se vuelve a dibujar con lo de la base (escucha este evento)
    function refrescarCampana() {
        try { if (window.Livewire) window.Livewire.dispatch('databaseNotificationsSent'); } catch (e) { /* sigue con la suya */ }
    }

    function recibir(datos) {
        // Los más viejos primero: así el último en salir es el más nuevo
        var todos = (Array.isArray(datos.nuevos) ? datos.nuevos : []).slice().reverse();
        var aLaVista = todos.filter(enEsaConversacion);

        // La conversación a la vista: ya se ve, ni suena ni sale flotando (tampoco después, en otra página)
        anotar(SONADOS, ids(aLaVista));
        anotar(MOSTRADOS, ids(aLaVista));

        var sonados = lista(SONADOS);
        var porSonar = todos.filter(function (aviso) { return sonados.indexOf(aviso.id) === -1; });

        // Suena una vez en el navegador, aunque esta pestaña esté escondida: si no, nadie se entera. Salvo los que ya
        // sonaron en este mismo equipo como aviso al celular
        if (porSonar.length) {
            anotar(SONADOS, ids(porSonar));
            // Sin sonido si la persona lo apagó en Mi cuenta (datos.sonido): igual sale flotando
            if (datos.sonido !== false && porSonar.some(function (aviso) { return !(aviso.alCelular && conAvisosAlCelular); })) {
                sonar();
                vibrar();
            }
        }

        // Flota solo en la pestaña que se está mirando: la escondida lo deja para la que se mire
        var nuevos = false;
        if (!document.hidden) {
            var mostrados = lista(MOSTRADOS);
            var porMostrar = todos.filter(function (aviso) { return mostrados.indexOf(aviso.id) === -1; });
            anotar(MOSTRADOS, ids(porMostrar));
            porMostrar.forEach(flotar);
            nuevos = porMostrar.length > 0;
        }

        if (nuevos || porSonar.length || datos.apagados > 0 || (ultimoSinVer !== null && datos.sinVer !== ultimoSinVer)) {
            refrescarCampana();
        }

        ultimoSinVer = datos.sinVer;
        ponerNumero(datos.sinVer);
        if (datos.impresora) ponerImpresora(datos.impresora);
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

        fetch(cfg.url, {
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
            .then(function (datos) { if (datos) recibir(datos); })
            .catch(function () { /* sin conexión: se vuelve a preguntar en un rato */ })
            .then(function () { programar(document.hidden ? cfg.cada * 3000 : cfg.cada * 1000); });
    }

    window.EncarboxCampana = {
        iniciar: function (config) {
            try {
                if (cfg || !config) return;
                cfg = config;
                titulo = document.title;

                // El sonido se prepara apenas se puede (en la app instalada, enseguida); si no, con el primer toque
                prepararSonido();
                ['pointerdown', 'pointerup', 'touchend', 'click', 'keydown'].forEach(function (evento) {
                    window.addEventListener(evento, prepararSonido, { passive: true, capture: true });
                });

                if (window.EncarboxAvisos && window.EncarboxAvisos.activo()) {
                    window.EncarboxAvisos.estado()
                        .then(function (estado) { conAvisosAlCelular = estado === 'activado'; })
                        .catch(function () {});
                }

                // Al volver a la pestaña se pregunta enseguida: lo que llegó mientras tanto, y sigue sin ver, sale ahí
                document.addEventListener('visibilitychange', function () {
                    if (!document.hidden && !detenido) preguntar();
                });

                // La primera pregunta, cuando la página ya cargó
                programar(1500);
            } catch (e) { /* sin campana en vivo: la de Filament sigue preguntando sola */ }
        },
    };
})();
