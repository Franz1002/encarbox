/*
 * Registrar paquetes: "agregar rápido" (25 de noviembre, a pedido de Franz). Al agregar un paquete (con el botón de la
 * lista o el de la barra de abajo), el servidor avisa con "registro-paquete-agregado" (PackageResource, addAction): la
 * página pliega los paquetes de antes, deja abierto el nuevo y lleva el cursor a su nombre. Uno plegado se abre tocando
 * su título; si al registrar uno plegado tiene un error, Filament lo abre solo.
 *
 * Y la barra de los botones (public/css/registro.css): mientras está pegada al pie, en el celular lleva solo
 * "Registrar" y "Agregar paquete". Se sabe que está pegada porque queda más arriba de su lugar, que es el final del
 * formulario. La marca va en <html>, que Livewire no vuelve a dibujar.
 *
 * Y lo escrito mientras el servidor responde no se pierde. Al salir de un campo que el servidor corrige (las
 * mayúsculas del nombre, la tarifa, el casillero), Livewire 3 reemplaza todos los datos del formulario por los de su
 * respuesta, y lo que se escribió mientras tanto en el campo siguiente se borraba: escribiendo rápido el celular
 * después del nombre, «70008000» quedaba «000» (lo vio Claude el 25 de noviembre; pasaba desde el 20, con las
 * mayúsculas). Aquí se anota lo escrito mientras la página espera, y apenas llega la respuesta se vuelve a poner en
 * los datos (sin otro pedido al servidor), antes de que la pantalla se redibuje.
 *
 * Y con muchos paquetes (28 de noviembre: Franz registró 45 de una vendedora), cada ida y vuelta al servidor redibuja
 * todo el formulario y tarda segundos. Por eso:
 * - Las mayúsculas del nombre y de la descripción las pone la página al salir del campo, con la misma regla que el
 *   servidor (App\Support\Mayusculas), que las vuelve a poner al guardar. Antes cada salida era una ida y vuelta.
 * - Salir de un campo que avisa al servidor (la tarifa, el celular con el casillero automático) sin haberlo cambiado no
 *   lo avisa: Livewire avisaba igual, y pasar con Tab por la tarifa costaba una vuelta en cada paquete.
 *
 * Si algo falla, el formulario sigue como siempre.
 */
(function () {
    'use strict';

    var LISTA = 'data.paquetes';

    window.addEventListener('registro-paquete-agregado', function () {
        // Después de que Livewire dibuja el paquete nuevo
        setTimeout(function () {
            try {
                var items = document.querySelectorAll('.eb-registro-paquetes .fi-fo-repeater-item');
                var nuevo = items[items.length - 1];

                if (!nuevo) {
                    return;
                }

                window.dispatchEvent(new CustomEvent('repeater-collapse', { detail: LISTA }));
                nuevo.dispatchEvent(new CustomEvent('expand'));

                setTimeout(function () {
                    var campo = nuevo.querySelector('input[type="text"], input:not([type])');

                    nuevo.scrollIntoView({ behavior: 'smooth', block: 'center' });

                    if (campo) {
                        campo.focus({ preventScroll: true });
                    }
                }, 60);
            } catch (e) { /* el formulario sigue como siempre */ }
        }, 30);
    });

    // «Traer pedidos de un vendedor» y «Subir Excel» (CreatePackage): con muchos paquetes de una vez, todos plegados, para
    // revisarlos por su título («Paquete 3 de 30 · María Fernández») y quitar los que no llegaron
    window.addEventListener('registro-pedidos-traidos', function () {
        setTimeout(function () {
            try {
                window.dispatchEvent(new CustomEvent('repeater-collapse', { detail: LISTA }));

                var lista = document.querySelector('.eb-registro-paquetes');

                if (lista) {
                    lista.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            } catch (e) { /* el formulario sigue como siempre */ }
        }, 30);
    });

    var esperando = false;

    function revisarBarra() {
        esperando = false;

        try {
            var barra = document.querySelector('.fi-form-actions');
            var formulario = barra && barra.closest('form');

            if (!formulario) {
                return;
            }

            var pegada = formulario.getBoundingClientRect().bottom - barra.getBoundingClientRect().bottom > 4;
            document.documentElement.classList.toggle('eb-registro-barra-pegada', pegada);
        } catch (e) { /* el formulario sigue como siempre */ }
    }

    function pedirRevision() {
        if (!esperando) {
            esperando = true;
            window.requestAnimationFrame(revisarBarra);
        }
    }

    window.addEventListener('scroll', pedirRevision, { passive: true });
    window.addEventListener('resize', pedirRevision);
    document.addEventListener('DOMContentLoaded', pedirRevision);
    var CAMPOS = 'input:not([type="checkbox"]):not([type="radio"]):not([type="file"]):not([type="hidden"]), textarea';

    // La propiedad de Livewire de un campo: "data.paquetes.….destinatario_telefono", de su wire:model (con o sin .blur)
    function propiedadDe(campo) {
        var nombres = campo.getAttributeNames();

        for (var i = 0; i < nombres.length; i++) {
            if (nombres[i].indexOf('wire:model') === 0) {
                return campo.getAttribute(nombres[i]);
            }
        }

        return null;
    }

    function cuidarLoEscrito(c) {
        var raiz = c.component && c.component.el;

        if (!raiz || !raiz.querySelector('form')) {
            return;
        }

        var escrito = {};
        var anotar = function (e) {
            var campo = e.target;

            if (campo && campo.matches && campo.matches(CAMPOS) && raiz.contains(campo)) {
                var propiedad = propiedadDe(campo);

                if (propiedad) {
                    escrito[propiedad] = campo.value;
                }
            }
        };
        var soltar = function () {
            document.removeEventListener('input', anotar, true);
        };

        document.addEventListener('input', anotar, true);
        c.fail(soltar);
        c.succeed(function () {
            soltar();

            Object.keys(escrito).forEach(function (propiedad) {
                try {
                    if (c.component.$wire.$get(propiedad) !== escrito[propiedad]) {
                        c.component.$wire.$set(propiedad, escrito[propiedad], false);
                    }
                } catch (e) { /* ese campo sigue como lo dejó el servidor */ }
            });
        });
    }

    // ── Las mayúsculas (la misma regla que App\Support\Mayusculas) ──
    var PARTICULAS = ['de', 'del', 'la', 'las', 'los', 'y', 'e'];
    var LETRAS_SIGLA = 4;

    function primeraMayuscula(texto) {
        return texto.replace(/^([^\p{L}\p{N}]*)(\p{L})/u, function (todo, antes, letra) {
            return antes + letra.toUpperCase();
        });
    }

    function esSigla(palabra) {
        var letras = palabra.replace(/[^\p{L}]/gu, '');
        var largo = Array.from(letras).length;

        return largo >= 2 && largo <= LETRAS_SIGLA && !/\p{Ll}/u.test(letras);
    }

    function mayusculaEnMedio(palabra) {
        return /\p{L}.*\p{Lu}/u.test(palabra) && /\p{Ll}/u.test(palabra);
    }

    function nombre(texto) {
        var palabras = texto.trim().split(/\s+/u).filter(Boolean);
        // Escrito todo en minúsculas o todo en mayúsculas: se arregla cada palabra. Si no, puede ser a propósito
        var parejo = !/\p{Ll}/u.test(texto) || !/\p{Lu}/u.test(texto);

        return palabras.map(function (palabra, i) {
            var minuscula = palabra.toLowerCase();

            if (i > 0 && PARTICULAS.indexOf(minuscula) !== -1) {
                return minuscula;
            }
            if (!parejo && esSigla(palabra)) {
                return palabra;
            }
            if (!parejo && mayusculaEnMedio(palabra)) {
                return primeraMayuscula(palabra);
            }

            return minuscula.split('-').map(primeraMayuscula).join('-');
        }).join(' ');
    }

    function descripcion(texto) {
        var todoMayusculas = !/\p{Ll}/u.test(texto) && /\p{Lu}/u.test(texto);

        return texto.split(';')
            .map(function (parte) { return parte.replace(/\s+/gu, ' ').trim(); })
            .filter(Boolean)
            .map(function (parte) { return primeraMayuscula(todoMayusculas ? parte.toLowerCase() : parte); })
            .join('; ');
    }

    window.EncarboxMayusculas = { nombre: nombre, descripcion: descripcion };

    // Las tarifas de un toque (Bs 2, 3, 5, 7: PackageResource::tarifasRapidas). Escribe el precio en el campo de la
    // tarifa y sale de él, como si lo hubieran tecleado: Livewire avisa al servidor igual que siempre (los casilleros, lo
    // que paga el remitente). Con el mismo precio no hace nada
    window.EncarboxTarifaRapida = function (boton) {
        try {
            var caja = boton.closest('.fi-fo-field-wrp');
            var campo = caja && caja.querySelector('input');
            var monto = boton.getAttribute('data-tarifa');

            if (!campo || campo.disabled || monto === null) return;
            if (campo.value !== '' && Number(campo.value) === Number(monto)) return;

            // Al entrar podía tener este mismo precio, y al salir parecería que no cambió
            alEntrar.delete(campo);
            campo.value = monto;
            campo.dispatchEvent(new Event('input', { bubbles: true }));
            campo.dispatchEvent(new Event('change', { bubbles: true }));
            campo.dispatchEvent(new Event('blur'));
        } catch (e) { /* el campo se sigue escribiendo a mano */ }
    };

    // Las descripciones de un toque («Varios»…: PackageResource::descripcionesRapidas). Con «camisa;» ya escrito, se suma
    // como el segundo bulto; si no, queda en lugar de lo que había
    window.EncarboxDescripcionRapida = function (boton) {
        try {
            var caja = boton.closest('.fi-fo-field-wrp');
            var campo = caja && caja.querySelector('input');
            var texto = boton.getAttribute('data-descripcion');

            if (!campo || campo.disabled || !texto) return;

            var antes = campo.value.trim();
            campo.value = /;$/.test(antes) ? antes + ' ' + texto : texto;
            campo.dispatchEvent(new Event('input', { bubbles: true }));
            campo.dispatchEvent(new Event('change', { bubbles: true }));
            campo.dispatchEvent(new Event('blur'));
        } catch (e) { /* el campo se sigue escribiendo a mano */ }
    };

    // ── El remitente: sugerencias de vendedores al escribir su nombre (RemitentesController) ──
    // Y el destinatario (22 de diciembre, DestinatariosController): los clientes de ese remitente primero, cada uno con su
    // celular, porque puede haber dos con el mismo nombre. data-eb-de es el campo del remitente y data-eb-sigue, a dónde
    // pasa el cursor al elegir.
    // La lista va en <body>, fuera de lo que Livewire vuelve a dibujar. Al elegir uno se escriben su nombre y su
    // celular, como si se hubieran tecleado; el celular sale del campo para que se ofrezcan sus pedidos anotados.
    // Lo que no está en la lista se sigue escribiendo a mano.
    var sugerencias = (function () {
        var lista = null, campo = null, items = [], elegido = -1, reloj = null, ultimo = '', pedido = 0;

        function caja() {
            if (lista) return lista;
            lista = document.createElement('ul');
            lista.className = 'eb-remitentes';
            lista.setAttribute('role', 'listbox');
            lista.hidden = true;
            // mousedown y no click: el clic sacaría el foco del nombre antes, y la lista se cerraría
            lista.addEventListener('mousedown', function (e) {
                var li = e.target.closest('li[data-i]');
                if (!li) return;
                e.preventDefault();
                elegir(Number(li.getAttribute('data-i')));
            });
            document.body.appendChild(lista);
            return lista;
        }

        function cerrar() {
            if (lista) lista.hidden = true;
            items = [];
            elegido = -1;
            if (campo) campo.removeAttribute('aria-activedescendant');
        }

        function ubicar() {
            if (!lista || lista.hidden || !campo) return;
            var r = campo.getBoundingClientRect();
            lista.style.left = (r.left + window.scrollX) + 'px';
            lista.style.top = (r.bottom + window.scrollY + 4) + 'px';
            lista.style.width = Math.max(r.width, 260) + 'px';
        }

        function dibujar() {
            var ul = caja();
            ul.innerHTML = '';
            items.forEach(function (v, i) {
                var li = document.createElement('li');
                li.setAttribute('data-i', String(i));
                li.setAttribute('role', 'option');
                li.id = 'eb-remitente-' + i;
                if (i === elegido) li.className = 'eb-remitente--elegido';
                var nombre = document.createElement('span');
                nombre.className = 'eb-remitente__nombre';
                nombre.textContent = v.nombre;
                var cel = document.createElement('span');
                cel.className = 'eb-remitente__celular';
                cel.textContent = v.celular;
                li.appendChild(nombre);
                li.appendChild(cel);
                if (v.detalle) {
                    var detalle = document.createElement('span');
                    detalle.className = 'eb-remitente__detalle';
                    detalle.textContent = v.detalle;
                    li.appendChild(detalle);
                }
                ul.appendChild(li);
            });
            ul.hidden = items.length === 0;
            if (campo) {
                if (elegido >= 0) campo.setAttribute('aria-activedescendant', 'eb-remitente-' + elegido);
                else campo.removeAttribute('aria-activedescendant');
            }
            ubicar();
        }

        function escribir(input, valor) {
            input.value = valor;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }

        function elegir(i) {
            var v = items[i];
            if (!v || !campo) return;
            // El celular de al lado: el del remitente o, en una devolución, el de la vendedora de ese paquete
            var sufijo = campo.getAttribute('data-eb-celular') || 'remitente_telefono';
            var caja = campo.closest('.fi-fo-repeater-item') || campo.closest('form') || document;
            var celular = caja.querySelector('input[id$="' + sufijo + '"]');
            escribir(campo, v.nombre);
            ultimo = v.nombre;
            if (celular) {
                escribir(celular, v.celular);
                // Sale del celular como al teclearlo: así se ofrece «Traer sus pedidos anotados» y el país se pone al día
                celular.dispatchEvent(new Event('blur'));
            }
            cerrar();
            var sigue = campo.getAttribute('data-eb-sigue');
            var siguiente = sigue ? caja.querySelector('input[id$="' + sigue + '"]') : null;
            if (siguiente) siguiente.focus();
        }

        function buscar(input) {
            campo = input;
            var q = input.value.trim();
            if (q === ultimo) return;
            ultimo = q;
            clearTimeout(reloj);
            if (q.length < 2) { cerrar(); return; }
            reloj = setTimeout(function () {
                var este = ++pedido;
                var de = input.getAttribute('data-eb-de');
                var remitente = de ? document.querySelector('input[id$="' + de + '"]') : null;
                fetch(input.getAttribute('data-eb-remitente') + '?q=' + encodeURIComponent(q)
                    + (remitente && remitente.value ? '&de=' + encodeURIComponent(remitente.value) : ''), {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin'
                }).then(function (r) { return r.ok ? r.json() : { vendedores: [] }; })
                    .then(function (d) {
                        // Solo la respuesta de lo último escrito, y si el campo sigue con el foco
                        if (este !== pedido || document.activeElement !== input) return;
                        items = (d && d.vendedores) || [];
                        elegido = -1;
                        dibujar();
                    })
                    .catch(function () { cerrar(); });
            }, 180);
        }

        document.addEventListener('input', function (e) {
            var t = e.target;
            if (t && t.matches && t.matches('input[data-eb-remitente]') && e.isTrusted) buscar(t);
        });

        document.addEventListener('keydown', function (e) {
            var t = e.target;
            if (!t || !t.matches || !t.matches('input[data-eb-remitente]') || !lista || lista.hidden || !items.length) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); elegido = (elegido + 1) % items.length; dibujar(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); elegido = (elegido - 1 + items.length) % items.length; dibujar(); }
            else if (e.key === 'Enter' && elegido >= 0) { e.preventDefault(); e.stopPropagation(); elegir(elegido); }
            else if (e.key === 'Escape') { e.preventDefault(); cerrar(); }
        }, true);

        document.addEventListener('focusout', function (e) {
            if (e.target && e.target.matches && e.target.matches('input[data-eb-remitente]')) {
                setTimeout(cerrar, 120);
                ultimo = '';
            }
        });

        window.addEventListener('resize', ubicar);
        window.addEventListener('scroll', ubicar, { passive: true, capture: true });

        return { cerrar: cerrar };
    })();

    var alEntrar = new WeakMap();

    // En el celular (23 de diciembre), «Siguiente» del teclado pasa al campo que sigue: con Enter el formulario se enviaría a
    // medio llenar. Después de las sugerencias, que con uno elegido usan Enter para ponerlo
    document.addEventListener('keydown', function (e) {
        try {
            var campo = e.target;

            if (e.key !== 'Enter' || e.defaultPrevented || e.isComposing || !window.matchMedia('(max-width: 767px)').matches
                || !campo.matches || !campo.matches(CAMPOS) || campo.tagName === 'TEXTAREA'
                || !campo.closest('.eb-r-remitente, .eb-registro-paquetes')) {
                return;
            }

            e.preventDefault();

            var campos = Array.prototype.filter.call(document.querySelectorAll('.eb-r-remitente ' + CAMPOS.split(', ')[0] + ', .eb-registro-paquetes ' + CAMPOS.split(', ')[0]), function (c) {
                return c.offsetParent !== null && !c.disabled && !c.closest('.fi-collapsed');
            });
            var siguiente = campos[campos.indexOf(campo) + 1];

            if (siguiente) {
                siguiente.focus();
            } else {
                campo.blur();
            }
        } catch (err) { /* el formulario sigue como siempre */ }
    });

    // Lo que tenía el campo al entrar, para saber al salir si cambió
    document.addEventListener('focusin', function (e) {
        var campo = e.target;

        if (campo && campo.matches && campo.matches(CAMPOS) && campo.closest('.eb-registro-paquetes')) {
            alEntrar.set(campo, campo.value);
        }
    }, true);

    // En la fase de captura, antes que Livewire (que escucha en el mismo campo)
    document.addEventListener('blur', function (e) {
        try {
            var campo = e.target;

            if (!campo || !campo.matches || !campo.matches(CAMPOS) || !campo.closest('.eb-registro-paquetes')) {
                return;
            }

            var propiedad = propiedadDe(campo) || '';
            var arreglo = /\.destinatario_nombre$/.test(propiedad) ? nombre
                : (/\.descripcion$/.test(propiedad) ? descripcion : null);

            if (arreglo) {
                var arreglado = arreglo(campo.value);

                if (arreglado !== campo.value) {
                    campo.value = arreglado;
                    // Para Livewire (wire:model): como si se hubiera escrito. No va al servidor: se manda con lo que siga
                    campo.dispatchEvent(new Event('input', { bubbles: true }));
                }
            }

            // Sin cambios: Livewire no tiene nada que avisar
            if (campo.hasAttribute('wire:model.blur') && alEntrar.has(campo) && alEntrar.get(campo) === campo.value) {
                e.stopImmediatePropagation();
            }
        } catch (err) { /* el formulario sigue como siempre */ }
    }, true);

    document.addEventListener('livewire:initialized', function () {
        try {
            window.Livewire.hook('commit', cuidarLoEscrito);
        } catch (e) { /* el formulario sigue como siempre */ }

        try {
            // Cada respuesta del servidor puede cambiar el alto del formulario (un paquete nuevo, uno plegado)
            window.Livewire.hook('commit', function (c) {
                c.succeed(function () { setTimeout(pedirRevision, 0); });
            });
        } catch (e) { /* el formulario sigue como siempre */ }
        pedirRevision();
    });
})();
