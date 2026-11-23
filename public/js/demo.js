/*
 * La demo de Encarbox (App\Support\Demo). En la demo, los enlaces que saldrían del sistema hacia un cliente
 * (WhatsApp con el mensaje ya escrito, una llamada) no se abren: los celulares son inventados y podrían ser de alguien
 * de verdad. En su lugar, una ventana dice a quién iría y qué diría. Lo mismo con lo que se abre desde el código
 * (window.open), como hace el Mapa de domicilios.
 *
 * Solo se carga con DEMO=true. Si algo falla, el enlace queda como estaba: nunca rompe la página.
 */
(function () {
    'use strict';

    // ¿Sale a WhatsApp o a una llamada? Devuelve qué mostrar, o null si es otro enlace
    function deAfuera(url) {
        var u;

        try {
            u = new URL(url, window.location.href);
        } catch (e) {
            return null;
        }

        if (u.protocol === 'tel:') {
            return { tipo: 'llamada', numero: decodeURIComponent(u.pathname || ''), texto: '' };
        }

        var esWhatsapp = u.hostname === 'wa.me' || u.hostname === 'api.whatsapp.com' || u.hostname === 'web.whatsapp.com'
            || u.protocol === 'whatsapp:';

        if (!esWhatsapp) {
            return null;
        }

        var numero = u.hostname === 'wa.me' ? u.pathname.replace(/\//g, '') : (u.searchParams.get('phone') || '');

        return { tipo: 'whatsapp', numero: numero, texto: u.searchParams.get('text') || '' };
    }

    // "59170000001" → "7000 0001", como lo dice el personal
    function corto(numero) {
        var d = String(numero || '').replace(/\D+/g, '');

        if (d.length === 11 && d.indexOf('591') === 0) {
            d = d.slice(3);
        }

        return d.length === 8 ? d.slice(0, 4) + ' ' + d.slice(4) : d;
    }

    var ventana = null;

    function mostrar(destino) {
        if (!ventana) {
            ventana = document.createElement('dialog');
            ventana.className = 'eb-demo-ventana';
            ventana.setAttribute('aria-labelledby', 'eb-demo-ventana-titulo');
            ventana.innerHTML = '<h2 id="eb-demo-ventana-titulo"></h2><p class="eb-demo-ventana__nota"></p>'
                + '<pre class="eb-demo-ventana__texto"></pre>'
                + '<form method="dialog"><button type="submit" class="eb-demo-ventana__boton">Entendido</button></form>';
            ventana.addEventListener('click', function (e) {
                if (e.target === ventana) ventana.close();
            });
            document.body.appendChild(ventana);
        }

        var numero = corto(destino.numero);
        var titulo = destino.tipo === 'llamada'
            ? 'Demo · Llamaría a ' + (numero || 'este número')
            : 'Demo · Se abriría WhatsApp' + (numero ? ' con ' + numero : '');

        ventana.querySelector('h2').textContent = titulo;
        ventana.querySelector('.eb-demo-ventana__nota').textContent = destino.tipo === 'llamada'
            ? 'En la demo no se llama a nadie: los celulares son inventados. En el sistema de verdad, aquí se llama al cliente.'
            : 'En la demo no se abre WhatsApp: los celulares son inventados. En el sistema de verdad se abre con este mensaje ya escrito, para enviarlo desde el WhatsApp de la oficina:';

        var texto = ventana.querySelector('.eb-demo-ventana__texto');
        texto.textContent = destino.texto;
        texto.hidden = destino.texto === '';

        if (typeof ventana.showModal === 'function') {
            ventana.showModal();
        } else {
            window.alert(titulo + (destino.texto ? '\n\n' + destino.texto : ''));
        }
    }

    // Los enlaces: se mira al hacer clic (también los que dibuja el mapa después de cargar)
    document.addEventListener('click', function (e) {
        try {
            var enlace = e.target && e.target.closest ? e.target.closest('a[href]') : null;
            var destino = enlace ? deAfuera(enlace.getAttribute('href')) : null;

            if (destino) {
                e.preventDefault();
                e.stopPropagation();
                mostrar(destino);
            }
        } catch (error) { /* el enlace sigue como siempre */ }
    }, true);

    // Lo que se abre desde el código (window.open con un enlace de WhatsApp)
    var abrir = window.open;
    window.open = function (url) {
        try {
            var destino = url ? deAfuera(String(url)) : null;

            if (destino) {
                mostrar(destino);

                return null;
            }
        } catch (error) { /* sigue como siempre */ }

        return abrir.apply(window, arguments);
    };
})();
