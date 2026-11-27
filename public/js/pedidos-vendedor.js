/*
 * Los pedidos por traer en la página del vendedor (resources/views/publico/vendedor.blade.php, App\Services\PedidosVendedor).
 * Anota, corrige y quita sin recargar la página: cada formulario se manda con fetch y el servidor responde en JSON
 * (PedidosVendedorController). Sin este guion, los formularios igual guardan y la página vuelve con lo que pasó.
 *
 * Lo que escribió el vendedor (o sus clientes) se pone siempre con textContent, nunca como HTML.
 */
(function () {
    'use strict';

    var raiz = document.querySelector('[data-pedidos]');

    if (!raiz || !window.fetch || !window.FormData) {
        return;
    }

    var base = raiz.getAttribute('data-base');
    var token = raiz.getAttribute('data-token');
    var lista = raiz.querySelector('[data-lista]');
    var plantilla = raiz.querySelector('[data-plantilla]');
    var vacio = raiz.querySelector('[data-vacio]');
    var cuenta = raiz.querySelector('[data-cuantos]');
    var quitarTodos = raiz.querySelector('[data-quitar-todos]');
    var resultado = raiz.querySelector('[data-resultado]');
    var errorGeneral = raiz.querySelector('.ven-ped-error--general');
    var formas = Array.prototype.slice.call(raiz.querySelectorAll('[data-forma]'));
    var paneles = {};

    Array.prototype.forEach.call(raiz.querySelectorAll('[data-panel]'), function (panel) {
        paneles[panel.getAttribute('data-panel')] = panel;
    });

    // ------------------------------------------------------------------------------------------------------------
    // Pedir al servidor

    /** Manda un pedido y devuelve {estado, datos}. Nunca falla: sin conexión, estado 0. */
    function pedir(url, metodo, cuerpo) {
        return fetch(url, {
            method: metodo,
            body: cuerpo || null,
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (datos) {
                return { estado: r.status, datos: datos || {} };
            });
        }).catch(function () {
            return { estado: 0, datos: {} };
        });
    }

    /** Lo que se le dice cuando el servidor no pudo atender. Null si respondió con lo suyo. */
    function problema(r) {
        if (r.estado === 0) {
            return 'No se pudo guardar: revise su conexión a internet e inténtelo de nuevo.';
        }

        if (r.estado === 419) {
            return 'La página estuvo abierta mucho tiempo. Vuelva a cargarla (lo anotado no se pierde) e inténtelo de nuevo.';
        }

        if (r.estado === 429) {
            return 'Fueron muchos seguidos: espere un minuto e inténtelo de nuevo.';
        }

        if (r.estado >= 500) {
            return 'Algo falló de nuestro lado. Inténtelo de nuevo en un momento.';
        }

        return null;
    }

    function datosDe(nombre, celular, queEs) {
        var cuerpo = new FormData();
        cuerpo.append('nombre', nombre);
        cuerpo.append('celular', celular);
        cuerpo.append('que_es', queEs);

        return cuerpo;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Lo que se ve

    function avisar(texto, tono, detalles, accion) {
        resultado.hidden = false;
        resultado.className = 'ven-ped-resultado' + (tono === 'aviso' ? ' ven-ped-resultado--aviso' : '');
        resultado.textContent = texto;

        if (accion) {
            var boton = document.createElement('button');
            boton.type = 'button';
            boton.textContent = accion.texto;
            boton.addEventListener('click', accion.hacer, { once: true });
            resultado.appendChild(boton);
        }

        if (detalles && detalles.length) {
            var ul = document.createElement('ul');

            detalles.forEach(function (d) {
                var li = document.createElement('li');
                li.textContent = d;
                ul.appendChild(li);
            });

            resultado.appendChild(ul);
        }
    }

    function errorArriba(texto) {
        errorGeneral.textContent = texto || '';
    }

    function limpiarAvisos() {
        errorArriba('');
        resultado.hidden = true;
        resultado.textContent = '';
    }

    function alDia(cuantos) {
        var hay = lista.children.length;

        if (typeof cuantos === 'number') {
            cuenta.textContent = String(cuantos);
        } else {
            cuenta.textContent = String(hay);
        }

        vacio.hidden = hay > 0;
        quitarTodos.hidden = hay === 0;

        // El número de la pestaña «Pedidos» (public/js/vendedor-pagina.js) sigue a este
        try {
            raiz.dispatchEvent(new CustomEvent('pedidos:cuantos', { bubbles: true, detail: { cuantos: Number(cuenta.textContent) || 0 } }));
        } catch (e) {
            // Un navegador muy viejo sin CustomEvent: la pestaña se pone al día al recargar
        }
    }

    function fila(pedido, nuevo) {
        var li = plantilla.content.firstElementChild.cloneNode(true);
        llenar(li, pedido);
        li.querySelector('[data-quitar]').setAttribute('action', base + '/' + pedido.id);

        if (nuevo) {
            li.classList.add('ven-ped--nuevo');
        }

        return li;
    }

    function llenar(li, pedido) {
        li.setAttribute('data-pedido', String(pedido.id));
        li.querySelector('[data-campo="nombre"]').textContent = pedido.nombre;
        li.querySelector('[data-campo="celular"]').textContent = pedido.celular;
        li.querySelector('[data-campo="que_es"]').textContent = pedido.que_es;
    }

    function agregarFilas(pedidos) {
        pedidos.forEach(function (p) {
            lista.appendChild(fila(p, true));
        });
    }

    /** Los errores de un formulario de tres campos: debajo de cada uno, y el foco en el primero que falló. */
    function mostrarErrores(form, errores) {
        var primero = null;

        ['nombre', 'celular', 'que_es'].forEach(function (campo) {
            var input = form.querySelector('[name="' + campo + '"]');
            var lugar = form.querySelector('[data-error="' + campo + '"]');
            var texto = errores[campo] || '';

            if (lugar) {
                lugar.textContent = texto;
            }

            if (input) {
                if (texto) {
                    input.setAttribute('aria-invalid', 'true');
                    primero = primero || input;
                } else {
                    input.removeAttribute('aria-invalid');
                }
            }
        });

        errorArriba(errores.general || '');

        if (primero) {
            primero.focus();
        }
    }

    function ocupado(form, si, texto) {
        var boton = form.querySelector('button[type="submit"]');

        form.setAttribute('aria-busy', si ? 'true' : 'false');

        if (boton) {
            if (si) {
                boton.setAttribute('data-texto', boton.textContent);
                boton.textContent = texto || 'Guardando…';
            } else if (boton.hasAttribute('data-texto')) {
                boton.textContent = boton.getAttribute('data-texto');
            }

            boton.disabled = si;
        }
    }

    function estaOcupado(form) {
        return form.getAttribute('aria-busy') === 'true';
    }

    // ------------------------------------------------------------------------------------------------------------
    // Las tres formas

    function elegir(forma, conFoco) {
        formas.forEach(function (b) {
            var esta = b.getAttribute('data-forma') === forma;
            b.setAttribute('aria-selected', esta ? 'true' : 'false');
            b.tabIndex = esta ? 0 : -1;

            if (esta && conFoco) {
                b.focus();
            }
        });

        Object.keys(paneles).forEach(function (clave) {
            paneles[clave].hidden = clave !== forma;
        });

        try {
            localStorage.setItem('encarbox-pedidos-forma', forma);
        } catch (e) { /* sin guardar: la próxima vez abre en «Uno por uno» */ }
    }

    formas.forEach(function (boton, i) {
        boton.addEventListener('click', function () {
            limpiarAvisos();
            elegir(boton.getAttribute('data-forma'), false);
        });

        // Con las flechas, de una pestaña a la otra
        boton.addEventListener('keydown', function (e) {
            var salto = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;

            if (salto) {
                e.preventDefault();
                elegir(formas[(i + salto + formas.length) % formas.length].getAttribute('data-forma'), true);
            }
        });
    });

    // La que usó la última vez (si la página no volvió con algo de otra)
    try {
        var guardada = localStorage.getItem('encarbox-pedidos-forma');

        if (guardada && paneles[guardada] && !raiz.querySelector('[data-panel] textarea').value) {
            elegir(guardada, false);
        }
    } catch (e) { /* nada */ }

    if (raiz.querySelector('[data-panel="lista"] textarea').value) {
        elegir('lista', false);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Uno por uno

    var uno = paneles.uno;
    var camposUno = ['nombre', 'celular', 'que_es'].map(function (n) { return uno.querySelector('[name="' + n + '"]'); });

    camposUno.forEach(function (input, i) {
        input.addEventListener('input', function () {
            input.removeAttribute('aria-invalid');
            var lugar = uno.querySelector('[data-error="' + input.name + '"]');

            if (lugar) {
                lugar.textContent = '';
            }
        });

        // Enter en el nombre o el celular pasa al que sigue, si está vacío: así se llena de corrido en el celular
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && i < camposUno.length - 1 && camposUno[i + 1].value.trim() === '') {
                e.preventDefault();
                camposUno[i + 1].focus();
            }
        });
    });

    uno.addEventListener('submit', function (e) {
        e.preventDefault();

        if (estaOcupado(uno)) {
            return;
        }

        limpiarAvisos();
        ocupado(uno, true);

        pedir(uno.action, 'POST', datosDe(camposUno[0].value, camposUno[1].value, camposUno[2].value)).then(function (r) {
            ocupado(uno, false);
            var falla = problema(r);

            if (falla) {
                errorArriba(falla);

                return;
            }

            if (r.estado !== 201 || !r.datos.pedido) {
                mostrarErrores(uno, r.datos.errores || { general: 'No se pudo guardar. Inténtelo de nuevo.' });

                return;
            }

            mostrarErrores(uno, {});
            agregarFilas([r.datos.pedido]);
            alDia(r.datos.cuantos);
            avisar('Anotado: ' + r.datos.pedido.nombre + ', ' + r.datos.pedido.que_es + '.');
            camposUno.forEach(function (input) { input.value = ''; });

            // El país vuelve a Bolivia, como el campo vacío
            if (window.EncarboxCelular) {
                window.EncarboxCelular.sincronizar(camposUno[1]);
            }

            camposUno[0].focus();
        });
    });

    // ------------------------------------------------------------------------------------------------------------
    // Pegar una lista

    var pegar = paneles.lista;
    var texto = pegar.querySelector('textarea');
    var contador = pegar.querySelector('[data-contador]');

    function contar() {
        var renglones = texto.value.split(/\r?\n/).filter(function (r) { return r.trim() !== ''; }).length;
        contador.textContent = renglones === 0 ? '' : (renglones === 1 ? '1 renglón con algo' : renglones + ' renglones con algo');
    }

    texto.addEventListener('input', contar);
    contar();

    /** Lo que no se pudo anotar, en una línea cada uno: «Renglón 4: Falta el celular. (Juan Pérez, zapatos)». */
    function detallesDe(errores) {
        return (errores || []).map(function (e) {
            return e.donde + ': ' + e.error + (e.texto ? ' (' + e.texto + ')' : '');
        });
    }

    function contarAnotados(n) {
        return n === 1 ? 'Se anotó 1 pedido.' : 'Se anotaron ' + n + ' pedidos.';
    }

    function mostrarVarios(r, queda) {
        var guardados = r.datos.guardados || [];
        var errores = r.datos.errores || [];

        agregarFilas(guardados);
        alDia(r.datos.cuantos);

        if (!errores.length) {
            avisar(contarAnotados(guardados.length));

            return;
        }

        avisar(
            (guardados.length ? contarAnotados(guardados.length) + ' ' : '')
                + (errores.length === 1 ? 'Falta corregir 1: ' : 'Faltan corregir ' + errores.length + ': ')
                + queda(errores.length === 1) + '.',
            'aviso',
            detallesDe(errores)
        );
    }

    pegar.addEventListener('submit', function (e) {
        e.preventDefault();

        if (estaOcupado(pegar)) {
            return;
        }

        limpiarAvisos();
        ocupado(pegar, true, 'Revisando…');

        var cuerpo = new FormData();
        cuerpo.append('texto', texto.value);

        pedir(pegar.action, 'POST', cuerpo).then(function (r) {
            ocupado(pegar, false);
            var falla = problema(r);

            if (falla || r.estado !== 200) {
                errorArriba(falla || (r.datos.errores && r.datos.errores.general) || 'No se pudo guardar. Inténtelo de nuevo.');

                return;
            }

            // En el cuadro queda solo lo que falta corregir
            texto.value = r.datos.sobrante || '';
            contar();
            mostrarVarios(r, function (uno) {
                return uno ? 'quedó en el cuadro, corríjalo y vuelva a agregarlo' : 'quedaron en el cuadro, corríjalos y vuelva a agregarlos';
            });

            if (texto.value) {
                texto.focus();
            }
        });
    });

    // ------------------------------------------------------------------------------------------------------------
    // Subir Excel

    var excel = paneles.excel;
    var archivo = excel.querySelector('[data-archivo]');
    var nombreArchivo = excel.querySelector('[data-archivo-nombre]');
    var marco = excel.querySelector('.ven-ped-archivo');

    archivo.addEventListener('change', function () {
        var elegido = archivo.files && archivo.files[0];
        nombreArchivo.textContent = elegido ? elegido.name : 'Elegir el archivo';
        marco.classList.toggle('ven-ped-archivo--elegido', !!elegido);
        errorArriba('');
    });

    excel.addEventListener('submit', function (e) {
        e.preventDefault();

        if (estaOcupado(excel)) {
            return;
        }

        limpiarAvisos();

        if (!archivo.files || !archivo.files[0]) {
            errorArriba('Elija el archivo de Excel.');
            archivo.focus();

            return;
        }

        ocupado(excel, true, 'Subiendo…');

        pedir(excel.action, 'POST', new FormData(excel)).then(function (r) {
            ocupado(excel, false);
            var falla = problema(r);

            if (falla || r.estado !== 200) {
                errorArriba(falla || (r.datos.errores && r.datos.errores.general) || 'No se pudo leer el archivo. Inténtelo de nuevo.');

                return;
            }

            archivo.value = '';
            nombreArchivo.textContent = 'Elegir el archivo';
            marco.classList.remove('ven-ped-archivo--elegido');
            mostrarVarios(r, function (uno) {
                return (uno ? 'corríjalo en el Excel y súbalo de nuevo, o anótelo uno por uno' : 'corríjalos en el Excel y súbalo de nuevo, o anótelos uno por uno')
                    + ' (los que ya se anotaron no se repiten)';
            });
        });
    });

    // ------------------------------------------------------------------------------------------------------------
    // Corregir y quitar

    function corregir(li) {
        if (li.classList.contains('ven-ped--editando')) {
            return;
        }

        var antes = {
            nombre: li.querySelector('[data-campo="nombre"]').textContent,
            celular: li.querySelector('[data-campo="celular"]').textContent,
            que_es: li.querySelector('[data-campo="que_es"]').textContent,
        };
        var datos = li.querySelector('.ven-ped__datos');
        var acciones = li.querySelector('.ven-ped__acciones');
        var formEdicion = document.createElement('form');
        var etiquetas = { nombre: 'Nombre del destinatario', celular: 'Celular', que_es: 'Qué es' };
        var inputs = {};

        datos.hidden = true;
        acciones.hidden = true;
        li.classList.add('ven-ped--editando');
        formEdicion.className = 'ven-ped__datos';
        formEdicion.noValidate = true;

        Object.keys(etiquetas).forEach(function (campo) {
            var input = document.createElement('input');
            input.type = campo === 'celular' ? 'tel' : 'text';
            input.name = campo;
            input.value = antes[campo];
            input.maxLength = campo === 'celular' ? 20 : 120;
            input.setAttribute('aria-label', etiquetas[campo]);
            input.autocomplete = 'off';
            inputs[campo] = input;
            formEdicion.appendChild(input);

            // El celular, con su país a la izquierda (public/js/celular-pais.js)
            if (campo === 'celular' && window.EncarboxCelular) {
                window.EncarboxCelular.envolver(input);
            }
        });

        var error = document.createElement('p');
        error.className = 'ven-ped-error ven-ped__error';
        error.setAttribute('role', 'alert');
        formEdicion.appendChild(error);

        var botones = document.createElement('div');
        botones.className = 'ven-ped__acciones';
        var guardar = document.createElement('button');
        guardar.type = 'submit';
        guardar.className = 'ven-ped__boton ven-ped__boton--guardar';
        guardar.textContent = 'Guardar';
        var cancelar = document.createElement('button');
        cancelar.type = 'button';
        cancelar.className = 'ven-ped__boton';
        cancelar.textContent = 'Cancelar';
        botones.appendChild(guardar);
        botones.appendChild(cancelar);

        li.appendChild(formEdicion);
        li.appendChild(botones);

        function terminar() {
            formEdicion.remove();
            botones.remove();
            datos.hidden = false;
            acciones.hidden = false;
            li.classList.remove('ven-ped--editando');
            li.querySelector('[data-corregir]').focus();
        }

        function enviar(e) {
            if (e) {
                e.preventDefault();
            }

            if (guardar.disabled) {
                return;
            }

            guardar.disabled = true;
            guardar.textContent = 'Guardando…';

            pedir(base + '/' + li.getAttribute('data-pedido'), 'POST',
                datosDe(inputs.nombre.value, inputs.celular.value, inputs.que_es.value)).then(function (r) {
                guardar.disabled = false;
                guardar.textContent = 'Guardar';
                var falla = problema(r);

                if (falla) {
                    error.textContent = falla;

                    return;
                }

                if (r.estado === 404) {
                    li.remove();
                    alDia();
                    avisar((r.datos.errores && r.datos.errores.general) || 'Ese pedido ya no está.', 'aviso');

                    return;
                }

                if (r.estado !== 200 || !r.datos.pedido) {
                    var errores = r.datos.errores || {};
                    error.textContent = [errores.nombre, errores.celular, errores.que_es, errores.general].filter(Boolean).join(' ');
                    Object.keys(inputs).forEach(function (campo) {
                        if (errores[campo]) {
                            inputs[campo].setAttribute('aria-invalid', 'true');
                        } else {
                            inputs[campo].removeAttribute('aria-invalid');
                        }
                    });

                    return;
                }

                llenar(li, r.datos.pedido);
                terminar();
                avisar('Corregido: ' + r.datos.pedido.nombre + '.');
            });
        }

        formEdicion.addEventListener('submit', enviar);
        guardar.addEventListener('click', enviar);
        cancelar.addEventListener('click', terminar);
        formEdicion.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                terminar();
            } else if (e.key === 'Enter') {
                enviar(e);
            }
        });

        inputs.nombre.focus();
    }

    function quitar(li) {
        var pedido = {
            nombre: li.querySelector('[data-campo="nombre"]').textContent,
            celular: li.querySelector('[data-campo="celular"]').textContent,
            que_es: li.querySelector('[data-campo="que_es"]').textContent,
        };
        var siguiente = li.nextElementSibling;

        li.hidden = true;
        limpiarAvisos();

        pedir(base + '/' + li.getAttribute('data-pedido'), 'DELETE').then(function (r) {
            var falla = problema(r);

            if (falla) {
                li.hidden = false;
                errorArriba(falla);

                return;
            }

            li.remove();
            alDia(r.datos.cuantos);

            if (r.estado === 404) {
                avisar('Ese pedido ya no estaba: puede que ya lo hayamos registrado.', 'aviso');

                return;
            }

            // «Deshacer»: lo anota de nuevo, en el mismo lugar de la lista
            avisar('Quitó a ' + pedido.nombre + '.', null, null, {
                texto: 'Deshacer',
                hacer: function () {
                    pedir(base, 'POST', datosDe(pedido.nombre, pedido.celular, pedido.que_es)).then(function (r2) {
                        if (r2.estado === 201 && r2.datos.pedido) {
                            var nueva = fila(r2.datos.pedido, true);
                            lista.insertBefore(nueva, siguiente && siguiente.parentNode === lista ? siguiente : null);
                            alDia(r2.datos.cuantos);
                            avisar('Volvió a la lista: ' + r2.datos.pedido.nombre + '.');
                        } else {
                            errorArriba(problema(r2) || 'No se pudo volver a anotar. Anótelo de nuevo, uno por uno.');
                        }
                    });
                },
            });
        });
    }

    lista.addEventListener('click', function (e) {
        var li = e.target.closest('.ven-ped');

        if (li && e.target.closest('[data-corregir]')) {
            corregir(li);
        }
    });

    lista.addEventListener('submit', function (e) {
        var form = e.target.closest('[data-quitar]');

        if (form) {
            e.preventDefault();
            quitar(form.closest('.ven-ped'));
        }
    });

    quitarTodos.addEventListener('submit', function (e) {
        e.preventDefault();
        var cuantos = lista.children.length;

        if (!window.confirm(cuantos === 1 ? '¿Quitar el pedido por traer?' : '¿Quitar los ' + cuantos + ' pedidos por traer? No se puede deshacer.')) {
            return;
        }

        limpiarAvisos();

        pedir(base, 'DELETE').then(function (r) {
            var falla = problema(r);

            if (falla) {
                errorArriba(falla);

                return;
            }

            lista.textContent = '';
            alDia(0);
            avisar(r.datos.quitados === 1 ? 'Quitó 1 pedido.' : 'Quitó ' + (r.datos.quitados || 0) + ' pedidos.');
        });
    });
})();
