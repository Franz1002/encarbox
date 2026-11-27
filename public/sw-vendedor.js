/*
 * Service worker de la página de un vendedor (encarbox.org/v/…), instalada como una app en su celular (27 de
 * noviembre). Lo registra public/js/vendedor-instalar.js con el alcance /v/: nada del panel ni del sitio pasa por aquí.
 *
 * Es mínimo a propósito, como el del panel (public/sw.js): no guarda nada, así su página siempre muestra lo de ahora.
 * Solo, si el celular se queda sin conexión al abrirla, muestra un aviso de «usted» en vez del error del navegador.
 * El aviso va escrito aquí y no en un archivo guardado: el service worker del panel borra los guardados que no son
 * suyos, y en un mismo celular pueden estar los dos.
 *
 * Desde el mismo 27 de noviembre muestra también los avisos de su página (App\Services\Avisos\AvisosVendedor): llegan
 * cifrados, aunque la página esté cerrada, y al tocarlos abren su página. Nunca abren nada fuera de /v/.
 */
const ICONO = '/img/pwa/icono-192.png';
// El cubo en blanco, para la barra de arriba de Android (como los avisos del panel)
const INSIGNIA = '/img/pwa/insignia-96.png';

const SIN_CONEXION = `<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#001147">
    <title>Sin conexión · Encarbox</title>
    <style>
        html, body { height: 100%; margin: 0; }
        body {
            display: grid; place-items: center; box-sizing: border-box; padding: 1.5rem;
            background: #001147; color: #ffffff; text-align: center;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }
        svg { width: 72px; height: 72px; color: #00e0a0; }
        h1 { margin: 1.25rem 0 0.5rem; font-size: 1.375rem; }
        p { margin: 0 auto; max-width: 22rem; line-height: 1.5; color: #c8d2ee; }
        button {
            margin-top: 1.5rem; padding: 0.75rem 1.75rem; border: 0; border-radius: 999px;
            background: #00e0a0; color: #001147; font: inherit; font-weight: 700; cursor: pointer;
        }
    </style>
</head>
<body>
    <main>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M12 3 3.5 7.5v9L12 21l8.5-4.5v-9L12 3z"/>
            <path d="M3.5 7.5 12 12l8.5-4.5M12 12v9"/>
        </svg>
        <h1>Sin conexión</h1>
        <p>No pudimos abrir su página. Revise los datos o el Wi-Fi de su celular y vuelva a intentar.</p>
        <button type="button" onclick="location.reload()">Volver a intentar</button>
    </main>
</body>
</html>`;

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', (evento) => evento.waitUntil(self.clients.claim()));

self.addEventListener('fetch', (evento) => {
    const pedido = evento.request;

    // Solo al abrir la página: siempre de la red; sin conexión, el aviso. Lo demás (sus pedidos, la plantilla, los
    // formularios que se envían) va directo a la red, sin pasar por aquí.
    if (pedido.mode !== 'navigate' || pedido.method !== 'GET') {
        return;
    }

    evento.respondWith(fetch(pedido).catch(() => new Response(SIN_CONEXION, {
        status: 503,
        headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' },
    })));
});

// Un aviso de su página: el servidor lo manda con su título, su texto, a dónde lleva y una etiqueta (con la misma
// etiqueta, el nuevo reemplaza al anterior)
self.addEventListener('push', (evento) => {
    let datos = {};

    try {
        datos = evento.data ? evento.data.json() : {};
    } catch (e) {
        datos = { cuerpo: evento.data ? evento.data.text() : '' };
    }

    const etiqueta = typeof datos.etiqueta === 'string' && datos.etiqueta !== '' ? datos.etiqueta : undefined;

    evento.waitUntil(self.registration.showNotification(datos.titulo || 'Encarbox', {
        body: datos.cuerpo || '',
        icon: ICONO,
        badge: INSIGNIA,
        tag: etiqueta,
        renotify: etiqueta !== undefined,
        lang: 'es',
        data: { url: typeof datos.url === 'string' ? datos.url : '/v/' },
    }));
});

// Al tocar el aviso: si su página ya está abierta, se usa esa ventana; si no, se abre. Solo direcciones de su página
// (/v/…) de este mismo sitio
self.addEventListener('notificationclick', (evento) => {
    evento.notification.close();

    const destino = new URL((evento.notification.data && evento.notification.data.url) || '/v/', self.location.origin);

    if (destino.origin !== self.location.origin || !destino.pathname.startsWith('/v/')) {
        return;
    }

    evento.waitUntil((async () => {
        const ventanas = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const misma = ventanas.find((v) => new URL(v.url).pathname === destino.pathname);

        if (misma) {
            try {
                await misma.focus();
            } catch (e) { /* el navegador no dejó traerla al frente */ }

            if (misma.url !== destino.href && 'navigate' in misma) {
                try {
                    await misma.navigate(destino.href);
                } catch (e) { /* una ventana que este service worker no controla: queda como está, ya al frente */ }
            }

            return;
        }

        if (self.clients.openWindow) {
            await self.clients.openWindow(destino.href);
        }
    })());
});
