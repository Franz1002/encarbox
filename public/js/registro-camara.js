/*
 * Registrar con la cámara del celular, en la PC (App\Services\CapturaEtiquetas, 2 de diciembre): la barra de arriba de
 * la lista de paquetes (resources/views/filament/paquetes/captura-barra.blade.php).
 *
 * El hosting no deja una conexión abierta con el celular: la barra pregunta cada 2 segundos cómo va, con un pedido
 * liviano (sin Livewire), y solo cuando hay fotos nuevas, o una que el celular deshizo, le pide a la página que las
 * traiga (traerCapturas), que es lo que vuelve a dibujar el formulario. Con la pestaña escondida pregunta cada 8.
 * Preguntar no cuenta como uso de la sesión (lleva X-Requested-With, como lo que se pide solo); que lleguen paquetes
 * del celular sí: alguien está trabajando en este registro.
 *
 * Al llegar paquetes nuevos se pliegan los de antes y se muestra el último, salvo que la persona esté escribiendo en
 * uno: entonces no se le mueve nada.
 */
(function () {
    'use strict';

    var CADA_MS = 2000;
    // Livewire no responde nunca si el pedido falla: pasado este rato se vuelve a intentar
    var ESPERA_MS = 15000;

    window.ebCapturaPc = function (cfg) {
        return {
            estado: 'esperando',
            texto: 'Esperando el celular: escanea el QR con su cámara.',
            reloj: null,
            vueltas: 0,
            preguntando: false,
            trayendo: false,

            init: function () {
                var self = this;

                this.preguntar();
                this.reloj = setInterval(function () {
                    self.vueltas++;

                    if (document.hidden && self.vueltas % 4 !== 0) {
                        return;
                    }

                    self.preguntar();
                }, CADA_MS);
            },

            destroy: function () {
                clearInterval(this.reloj);
            },

            preguntar: function () {
                var self = this;

                if (this.preguntando) {
                    return;
                }

                this.preguntando = true;

                fetch(cfg.url, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                }).then(function (r) {
                    return r.ok ? r.json() : null;
                }).then(function (d) {
                    self.preguntando = false;

                    if (!d) {
                        return;
                    }

                    try {
                        window.dispatchEvent(new CustomEvent('eb-captura-estado', { detail: d }));
                    } catch (e) { /* la ventana del QR no se entera, nada más */ }

                    if (d.cerrada) {
                        clearInterval(self.reloj);
                        self.estado = 'cerrada';
                        self.texto = 'El celular ya no está conectado a este registro.';
                        return;
                    }

                    self.pintar(d);

                    if ((d.nuevas > 0 || d.quitar > 0) && !self.trayendo) {
                        self.traer();
                    }
                }, function () {
                    self.preguntando = false;
                });
            },

            pintar: function (d) {
                var partes = [];

                if (d.celular) {
                    this.estado = 'conectado';
                    partes.push(d.quien ? 'Celular conectado (' + d.quien + ')' : 'Celular conectado');
                } else {
                    this.estado = d.fotos > 0 ? 'quieto' : 'esperando';
                    partes.push(d.fotos > 0 ? 'El celular no mandó nada en los últimos minutos' : 'Esperando el celular: escanea el QR con su cámara.');
                }

                if (d.fotos > 0) {
                    partes.push(d.fotos === 1 ? '1 foto recibida' : d.fotos + ' fotos recibidas');
                }

                if (d.leyendo > 0) {
                    partes.push(d.leyendo === 1 ? 'leyendo 1…' : 'leyendo ' + d.leyendo + '…');
                }

                this.texto = partes.join(' · ');
            },

            traer: function () {
                var self = this;
                this.trayendo = true;

                var reloj = setTimeout(function () { self.trayendo = false; }, ESPERA_MS);

                this.$wire.traerCapturas().then(function () {
                    clearTimeout(reloj);
                    self.trayendo = false;

                    // Llegaron paquetes del celular: alguien está trabajando en este registro
                    try {
                        if (window.EncarboxSesion && window.EncarboxSesion.uso) window.EncarboxSesion.uso();
                    } catch (e) { /* la sesión se cuida igual desde el servidor */ }
                }, function () {
                    clearTimeout(reloj);
                    self.trayendo = false;
                });
            },

            terminar: function () {
                clearInterval(this.reloj);
                this.$wire.terminarCaptura();
            },
        };
    };

    // Paquetes nuevos desde el celular (CreatePackage::traerCapturas): se pliegan los de antes y se muestra el último,
    // salvo que la persona esté escribiendo en uno
    window.addEventListener('registro-capturas-traidas', function () {
        setTimeout(function () {
            try {
                var lista = document.querySelector('.eb-registro-paquetes');
                var activo = document.activeElement;

                if (!lista || (activo && lista.contains(activo) && /^(INPUT|TEXTAREA|SELECT)$/.test(activo.tagName))) {
                    return;
                }

                var items = lista.querySelectorAll('.fi-fo-repeater-item');
                var nuevo = items[items.length - 1];

                window.dispatchEvent(new CustomEvent('repeater-collapse', { detail: 'data.paquetes' }));

                if (nuevo) {
                    nuevo.dispatchEvent(new CustomEvent('expand'));
                    nuevo.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            } catch (e) { /* el formulario sigue como siempre */ }
        }, 30);
    });
})();
