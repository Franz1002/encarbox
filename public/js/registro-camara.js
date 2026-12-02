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
 *
 * Registrar entre varios: pueden ser varios celulares. La barra dice cada uno y cuánto mandó («Ana 12 · Juan 10»), y
 * cada vez que pregunta cuenta lo de este formulario (el remitente que se escribió, cuántos paquetes tiene la lista y
 * cuántos de esos se escribieron aquí), que los celulares muestran arriba («Recibo de Tienda Sol: 32 paquetes»). Lo
 * lee de lo que tiene la página ($wire.get), sin otro pedido a Livewire.
 */
(function () {
    'use strict';

    var CADA_MS = 2000;
    // Livewire no responde nunca si el pedido falla: pasado este rato se vuelve a intentar
    var ESPERA_MS = 15000;

    window.ebCapturaPc = function (cfg) {
        return {
            estado: 'esperando',
            texto: 'Esperando celulares: escanea el QR, o en el celular «Ayudar a registrar».',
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

                var aqui = this.loDeAqui();

                fetch(aqui.url, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Encarbox-Remitente': aqui.remitente },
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

            // Lo de este formulario, para los celulares: el remitente, cuántos paquetes tiene la lista (los que tienen
            // algo) y cuántos de esos se escribieron aquí (sin foto ni nada que venga de un celular). El remitente va en
            // un encabezado y no en la dirección: las direcciones quedan en el registro de accesos del hosting
            loDeAqui: function () {
                var url = cfg.url;

                try {
                    var datos = this.$wire.get('data') || {};
                    var paquetes = datos.paquetes && typeof datos.paquetes === 'object' ? Object.values(datos.paquetes) : [];
                    var lista = 0;
                    var aqui = 0;

                    paquetes.forEach(function (p) {
                        if (!p || typeof p !== 'object') return;
                        var tiene = String(p.destinatario_nombre || '').trim() || String(p.destinatario_telefono || '').trim() || p.captura_id;
                        if (!tiene) return;
                        lista++;
                        if (!p.captura_id) aqui++;
                    });

                    var q = new URLSearchParams();
                    q.set('lista', String(lista));
                    q.set('en_pc', String(aqui));

                    return {
                        url: url + (url.indexOf('?') === -1 ? '?' : '&') + q.toString(),
                        remitente: encodeURIComponent(String(datos.remitente_nombre || '').trim().slice(0, 120)),
                    };
                } catch (e) {
                    return { url: url, remitente: '' };
                }
            },

            pintar: function (d) {
                var partes = [];
                var celulares = d.celulares || [];
                var conectados = celulares.filter(function (c) { return c.conectado; });
                var mandaron = celulares.filter(function (c) { return c.cuantos > 0; });

                if (conectados.length) {
                    this.estado = 'conectado';
                    partes.push(conectados.length === 1 ? 'Celular conectado' : conectados.length + ' celulares conectados');
                } else {
                    this.estado = d.fotos > 0 ? 'quieto' : 'esperando';
                    partes.push(d.fotos > 0
                        ? 'Los celulares no mandaron nada en los últimos minutos'
                        : 'Esperando celulares: escanea el QR, o en el celular «Ayudar a registrar».');
                }

                // Cada uno con lo que mandó: «Ana 12 · Juan 10»; quien solo entró, sin número
                var gente = (mandaron.length ? mandaron : conectados).map(function (c) {
                    return c.cuantos > 0 ? c.nombre + ' ' + c.cuantos : c.nombre;
                });
                conectados.forEach(function (c) {
                    if (c.cuantos === 0 && mandaron.length) gente.push(c.nombre);
                });

                if (gente.length) {
                    partes.push(gente.join(' · '));
                } else if (d.quien) {
                    partes.push(d.quien);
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
