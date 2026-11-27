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
