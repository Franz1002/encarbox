/*
 * Service worker de la página de un vendedor (encarbox.org/v/…), instalada como una app en su celular (27 de
 * noviembre). Lo registra public/js/vendedor-instalar.js con el alcance /v/: nada del panel ni del sitio pasa por aquí.
 *
 * Es mínimo a propósito, como el del panel (public/sw.js): no guarda nada, así su página siempre muestra lo de ahora.
 * Solo, si el celular se queda sin conexión al abrirla, muestra un aviso de «usted» en vez del error del navegador.
 * El aviso va escrito aquí y no en un archivo guardado: el service worker del panel borra los guardados que no son
 * suyos, y en un mismo celular pueden estar los dos.
 */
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
