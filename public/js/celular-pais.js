/*
 * El país de cada celular (27 de noviembre, a pedido de Franz): al lado de cada campo de celular, del panel y del sitio,
 * un botón con la bandera y el código («🇧🇴 +591»; Bolivia si el número va sin código). Al tocarlo se abre la lista de
 * países, con buscador (por nombre o por código), y el elegido pone su código en el campo: «+54 » y el número a
 * continuación. Bolivia lo quita: sus números se escriben con los 8 dígitos. Lo que se guarda es lo del campo, como
 * siempre (App\Support\Telefono lo pasa a +591…).
 *
 * El botón lo dibuja el servidor (Telefono::botonPais) dentro del campo (el prefijo en Filament, o un
 * [data-celular-grupo] en el sitio); el campo lleva [data-celular]. Al escribir en el campo, el botón cambia solo
 * (escribir «+54» muestra Argentina). La lista es una sola para toda la página, puesta en <body>: así Livewire no la
 * toca. Los países se piden una vez a /celular/paises.
 *
 * Si algo falla, el campo sigue como siempre: se puede escribir el número con su código a mano.
 */
(function () {
    'use strict';

    if (window.EncarboxCelular) {
        return;
    }

    var paises = null;        // [[iso, nombre, código, principal]]
    var porCodigo = {};       // '54' → ['AR'] (el principal primero)
    var cargando = null;
    var lista = null;         // el panel con el buscador y los países
    var abiertoPara = null;   // el botón que abrió la lista
    var activo = -1;

    function url() {
        var boton = document.querySelector('[data-celular-pais][data-paises]');

        return boton ? boton.getAttribute('data-paises') : '/celular/paises';
    }

    function cargar() {
        if (paises) {
            return Promise.resolve(paises);
        }

        if (!cargando) {
            cargando = fetch(url(), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
                .then(function (datos) {
                    paises = datos;
                    porCodigo = {};

                    datos.forEach(function (p) {
                        var codigo = String(p[2]);
                        porCodigo[codigo] = porCodigo[codigo] || [];

                        if (p[3]) {
                            porCodigo[codigo].unshift(p[0]);
                        } else {
                            porCodigo[codigo].push(p[0]);
                        }
                    });

                    return paises;
                })
                .catch(function (e) {
                    cargando = null;

                    return Promise.reject(e);
                });
        }

        return cargando;
    }

    function pais(iso) {
        for (var i = 0; paises && i < paises.length; i++) {
            if (paises[i][0] === iso) {
                return paises[i];
            }
        }

        return null;
    }

    function bandera(iso) {
        try {
            return String.fromCodePoint(0x1F1E6 + iso.charCodeAt(0) - 65, 0x1F1E6 + iso.charCodeAt(1) - 65);
        } catch (e) {
            return '';
        }
    }

    function sinAcentos(texto) {
        return String(texto).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    }

    // ------------------------------------------------------------------------------------------------------------
    // El campo y su botón

    function campoDe(boton) {
        var grupo = boton.closest('[data-celular-grupo], .fi-input-wrp');

        return grupo ? grupo.querySelector('input[data-celular]') : null;
    }

    function botonDe(campo) {
        var grupo = campo.closest('[data-celular-grupo], .fi-input-wrp');

        return grupo ? grupo.querySelector('[data-celular-pais]') : null;
    }

    /**
     * El código de país al empezar lo escrito («+54 9 11…» → '54'), y lo que sigue. Null si va sin código.
     * Los códigos no empiezan uno con otro: el primero que existe, de 1 a 3 cifras, es el suyo.
     */
    function partir(valor) {
        var texto = String(valor || '').replace(/^\s+/, '');
        var inicio = texto.charAt(0) === '+' ? 1 : (texto.slice(0, 2) === '00' ? 2 : 0);

        if (!inicio) {
            return null;
        }

        var cifras = '';

        for (var i = inicio; i < texto.length && cifras.length < 3; i++) {
            var c = texto.charAt(i);

            if (c >= '0' && c <= '9') {
                cifras += c;

                if (porCodigo[cifras]) {
                    return { codigo: cifras, resto: texto.slice(i + 1).replace(/^[\s.\-()]+/, '') };
                }
            } else if (!/[\s.\-()]/.test(c)) {
                break;
            }
        }

        return { codigo: null, resto: texto.slice(inicio).replace(/^[\s.\-()]+/, '') };
    }

    /** El país que corresponde a lo escrito: el de su código (el que ya mostraba, si es del mismo código) o Bolivia. */
    function isoPara(valor, actual) {
        var partes = partir(valor);

        if (!partes) {
            return 'BO';
        }

        if (!partes.codigo) {
            return actual;
        }

        var candidatos = porCodigo[partes.codigo];

        return candidatos.indexOf(actual) >= 0 ? actual : candidatos[0];
    }

    function mostrar(boton, iso) {
        var datos = pais(iso);

        if (!boton || !datos) {
            return;
        }

        boton.setAttribute('data-iso', iso);
        boton.setAttribute('aria-label', 'País del celular: ' + datos[1] + ' (+' + datos[2] + '). Toca para cambiarlo');
        var b = boton.querySelector('.eb-pais__bandera');
        var c = boton.querySelector('.eb-pais__codigo');

        if (b) {
            b.textContent = bandera(iso);
        }

        if (c) {
            c.textContent = '+' + datos[2];
        }
    }

    /** Al escribir, el botón dice el país de lo escrito. */
    function sincronizar(campo) {
        var boton = botonDe(campo);

        if (!boton) {
            return;
        }

        var valor = campo.value;

        // Sin código no hace falta la lista: es Bolivia
        if (!partir(valor)) {
            if (boton.getAttribute('data-iso') !== 'BO') {
                cargar().then(function () { mostrar(boton, 'BO'); }, function () {});
            }

            return;
        }

        cargar().then(function () {
            mostrar(boton, isoPara(campo.value, boton.getAttribute('data-iso')));
        }, function () {});
    }

    /** El país elegido: su código va al campo y el número sigue detrás. Bolivia, sin código. */
    function elegir(boton, iso) {
        var campo = campoDe(boton);
        var datos = pais(iso);

        cerrar(false);

        if (!campo || !datos) {
            return;
        }

        var partes = partir(campo.value);
        var resto = partes ? partes.resto : campo.value.trim();

        campo.value = iso === 'BO' ? resto : '+' + datos[2] + ' ' + resto;
        mostrar(boton, iso);
        // Para Livewire (wire:model) y para quien escuche: como si se hubiera escrito
        campo.dispatchEvent(new Event('input', { bubbles: true }));
        campo.dispatchEvent(new Event('change', { bubbles: true }));
        campo.focus();

        try {
            campo.setSelectionRange(campo.value.length, campo.value.length);
        } catch (e) { /* type=tel en algunos navegadores no deja */ }
    }

    // ------------------------------------------------------------------------------------------------------------
    // La lista

    function armarLista() {
        lista = document.createElement('div');
        lista.className = 'eb-pais-lista';
        lista.hidden = true;
        lista.setAttribute('role', 'dialog');
        lista.setAttribute('aria-label', 'País del celular');

        var buscar = document.createElement('input');
        buscar.type = 'search';
        buscar.className = 'eb-pais-lista__buscar';
        buscar.placeholder = 'Busca el país o el código';
        buscar.setAttribute('aria-label', 'Busca el país o el código');
        buscar.setAttribute('aria-controls', 'eb-pais-opciones');
        buscar.autocomplete = 'off';

        var ul = document.createElement('ul');
        ul.id = 'eb-pais-opciones';
        ul.className = 'eb-pais-lista__opciones';
        ul.setAttribute('role', 'listbox');
        ul.tabIndex = -1;

        paises.forEach(function (p, i) {
            var li = document.createElement('li');
            li.id = 'eb-pais-' + p[0];
            li.setAttribute('role', 'option');
            li.setAttribute('data-iso', p[0]);
            li.setAttribute('data-buscar', sinAcentos(p[1]) + ' ' + p[0].toLowerCase() + ' +' + p[2] + ' ' + p[2]);
            // Una raya después de los vecinos: lo de abajo va por nombre
            if (i === 5) {
                li.className = 'eb-pais-lista__ultimo-vecino';
            }

            var b = document.createElement('span');
            b.className = 'eb-pais-lista__bandera';
            b.setAttribute('aria-hidden', 'true');
            b.textContent = bandera(p[0]);
            var n = document.createElement('span');
            n.className = 'eb-pais-lista__nombre';
            n.textContent = p[1];
            var c = document.createElement('span');
            c.className = 'eb-pais-lista__codigo';
            c.textContent = '+' + p[2];
            li.appendChild(b);
            li.appendChild(n);
            li.appendChild(c);
            ul.appendChild(li);
        });

        var vacio = document.createElement('p');
        vacio.className = 'eb-pais-lista__vacio';
        vacio.textContent = 'No encontramos ese país.';
        vacio.hidden = true;

        lista.appendChild(buscar);
        lista.appendChild(ul);
        lista.appendChild(vacio);
        document.body.appendChild(lista);

        buscar.addEventListener('input', function () {
            filtrar(buscar.value);
        });

        buscar.addEventListener('keydown', teclas);
        ul.addEventListener('keydown', teclas);

        // pointerdown y no click: así el buscador no pierde el foco antes de elegir
        ul.addEventListener('pointerdown', function (e) {
            var li = e.target.closest('[role="option"]');

            if (li) {
                e.preventDefault();
                elegir(abiertoPara, li.getAttribute('data-iso'));
            }
        });
    }

    function visibles() {
        return Array.prototype.filter.call(lista.querySelectorAll('[role="option"]'), function (li) { return !li.hidden; });
    }

    function filtrar(texto) {
        var q = sinAcentos(texto).trim().replace(/^\+/, '');
        var hay = 0;

        Array.prototype.forEach.call(lista.querySelectorAll('[role="option"]'), function (li) {
            var datos = li.getAttribute('data-buscar');
            // Con números, por el código (+54); con letras, por el nombre o sus dos letras, al empezar una palabra
            var si = q === '' || (/^\d+$/.test(q)
                ? datos.indexOf(' +' + q) >= 0
                : (' ' + datos).indexOf(' ' + q) >= 0);
            li.hidden = !si;
            hay += si ? 1 : 0;
        });

        lista.querySelector('.eb-pais-lista__vacio').hidden = hay > 0;
        marcar(hay > 0 && q !== '' ? 0 : -1);
    }

    function marcar(indice) {
        var opciones = visibles();
        var buscar = lista.querySelector('.eb-pais-lista__buscar');

        opciones.forEach(function (li, i) {
            li.classList.toggle('eb-pais-lista__activo', i === indice);
        });

        activo = indice;

        if (opciones[indice]) {
            buscar.setAttribute('aria-activedescendant', opciones[indice].id);
            opciones[indice].scrollIntoView({ block: 'nearest' });
        } else {
            buscar.removeAttribute('aria-activedescendant');
        }
    }

    function teclas(e) {
        var opciones = visibles();

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            marcar(Math.min(activo + 1, opciones.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            marcar(Math.max(activo - 1, 0));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            var li = opciones[activo >= 0 ? activo : 0];

            if (li) {
                elegir(abiertoPara, li.getAttribute('data-iso'));
            }
        } else if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            cerrar(true);
        } else if (e.key === 'Tab') {
            cerrar(false);
        }
    }

    function esAngosta() {
        return window.innerWidth < 600;
    }

    function ubicar() {
        if (!lista || lista.hidden || !abiertoPara) {
            return;
        }

        if (esAngosta()) {
            // En el celular, una hoja desde abajo, a todo el ancho
            lista.classList.add('eb-pais-lista--hoja');
            lista.style.left = lista.style.top = lista.style.bottom = lista.style.width = '';

            return;
        }

        lista.classList.remove('eb-pais-lista--hoja');
        var r = abiertoPara.getBoundingClientRect();
        var ancho = Math.min(320, window.innerWidth - 24);
        var alto = Math.min(360, window.innerHeight - 24);
        var abajo = window.innerHeight - r.bottom - 12;
        var arriba = r.top - 12;
        lista.style.width = ancho + 'px';
        lista.style.left = Math.max(12, Math.min(r.left, window.innerWidth - ancho - 12)) + 'px';

        if (abajo >= Math.min(alto, 280) || abajo >= arriba) {
            lista.style.top = (r.bottom + 6) + 'px';
            lista.style.bottom = '';
            lista.style.maxHeight = Math.max(200, Math.min(alto, abajo)) + 'px';
        } else {
            lista.style.top = '';
            lista.style.bottom = (window.innerHeight - r.top + 6) + 'px';
            lista.style.maxHeight = Math.max(200, Math.min(alto, arriba)) + 'px';
        }
    }

    function abrir(boton) {
        cargar().then(function () {
            if (!lista) {
                armarLista();
            }

            abiertoPara = boton;
            boton.setAttribute('aria-expanded', 'true');
            lista.hidden = false;
            var buscar = lista.querySelector('.eb-pais-lista__buscar');
            buscar.value = '';
            filtrar('');

            // El país que tiene, a la vista y marcado
            var iso = boton.getAttribute('data-iso');
            Array.prototype.forEach.call(lista.querySelectorAll('[role="option"]'), function (li) {
                li.setAttribute('aria-selected', li.getAttribute('data-iso') === iso ? 'true' : 'false');
            });
            ubicar();

            var actual = document.getElementById('eb-pais-' + iso);

            if (actual) {
                actual.scrollIntoView({ block: 'nearest' });
            }

            // En el celular, sin abrir el teclado: los vecinos ya están arriba; se busca tocando el buscador
            if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) {
                lista.querySelector('.eb-pais-lista__opciones').focus({ preventScroll: true });
            } else {
                buscar.focus({ preventScroll: true });
            }
        }, function () {
            // Sin la lista: se puede escribir el código a mano
            var campo = campoDe(boton);

            if (campo) {
                campo.focus();
            }
        });
    }

    function cerrar(devolverFoco) {
        if (!lista || lista.hidden) {
            return;
        }

        lista.hidden = true;

        if (abiertoPara) {
            abiertoPara.setAttribute('aria-expanded', 'false');

            if (devolverFoco) {
                abiertoPara.focus();
            }
        }

        abiertoPara = null;
    }

    // ------------------------------------------------------------------------------------------------------------

    document.addEventListener('click', function (e) {
        var boton = e.target.closest && e.target.closest('[data-celular-pais]');

        if (boton) {
            e.preventDefault();

            if (abiertoPara === boton) {
                cerrar(false);
            } else {
                abrir(boton);
            }
        }
    });

    // Tocar fuera la cierra
    document.addEventListener('pointerdown', function (e) {
        if (lista && !lista.hidden && !lista.contains(e.target) && !(e.target.closest && e.target.closest('[data-celular-pais]'))) {
            cerrar(false);
        }
    }, true);

    document.addEventListener('input', function (e) {
        if (e.target && e.target.matches && e.target.matches('input[data-celular]')) {
            sincronizar(e.target);
        }
    });

    // Livewire vuelve a dibujar el botón con el número que tenía el servidor al responder. Si mientras tanto se siguió
    // escribiendo (otro número, otro país), el botón vuelve a decir lo que dice el campo
    function conLivewire() {
        window.Livewire.hook('morphed', function (datos) {
            var raiz = (datos && datos.el) || document;

            Array.prototype.forEach.call(raiz.querySelectorAll('input[data-celular]'), function (campo) {
                var boton = botonDe(campo);

                if (boton && (partir(campo.value) || boton.getAttribute('data-iso') !== 'BO')) {
                    sincronizar(campo);
                }
            });
        });
    }

    if (window.Livewire && window.Livewire.hook) {
        conLivewire();
    } else {
        document.addEventListener('livewire:init', conLivewire);
    }

    window.addEventListener('resize', ubicar);
    window.addEventListener('scroll', function (e) {
        if (lista && !lista.hidden && !lista.contains(e.target)) {
            ubicar();
        }
    }, true);

    window.EncarboxCelular = {
        /**
         * Pone el botón del país a un campo armado desde JavaScript (los pedidos del vendedor, al corregir uno): el
         * campo queda dentro de un [data-celular-grupo] con su botón.
         */
        envolver: function (campo) {
            if (botonDe(campo)) {
                return campo;
            }

            var grupo = document.createElement('span');
            grupo.className = 'eb-celular';
            grupo.setAttribute('data-celular-grupo', '');
            var boton = document.createElement('button');
            boton.type = 'button';
            // Fuera del orden de Tab, como el que dibuja el servidor (Telefono::botonPais)
            boton.tabIndex = -1;
            boton.className = 'eb-pais';
            boton.setAttribute('data-celular-pais', '');
            boton.setAttribute('data-iso', 'BO');
            boton.setAttribute('data-paises', url());
            boton.setAttribute('aria-label', 'País del celular: Bolivia (+591). Toca para cambiarlo');
            boton.title = 'País del celular';
            boton.innerHTML = '<span class="eb-pais__bandera" aria-hidden="true"></span><span class="eb-pais__codigo">+591</span>'
                + '<svg class="eb-pais__flecha" viewBox="0 0 20 20" aria-hidden="true"><path d="M5.5 7.5 10 12l4.5-4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
            boton.querySelector('.eb-pais__bandera').textContent = bandera('BO');

            campo.setAttribute('data-celular', '');

            if (campo.parentNode) {
                campo.parentNode.insertBefore(grupo, campo);
            }

            grupo.appendChild(boton);
            grupo.appendChild(campo);
            sincronizar(campo);

            return campo;
        },
        sincronizar: sincronizar,
    };
})();
