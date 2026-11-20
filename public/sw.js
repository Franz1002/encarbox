/*
 * Service worker de Encarbox. Es mínimo a propósito: no guarda páginas del sistema
 * (todo va siempre a la red, así nunca se ve información vieja). Muestra un aviso
 * cuando el celular se queda sin conexión y, desde el 19 de noviembre, los avisos al
 * celular de quienes cobran (App\Services\Avisos\AvisosCelular): llegan aunque la app
 * esté cerrada, y al tocarlos se abre el sistema en esa página.
 */
const CACHE = 'encarbox-v2';
const SIN_CONEXION = '/sin-conexion.html';
const ICONO = '/img/pwa/icono-192.png';
// La figura de la barra de arriba de Android: el cubo en blanco (Android usa solo su silueta)
const INSIGNIA = '/img/pwa/insignia-96.png';

self.addEventListener('install', (evento) => {
    evento.waitUntil(
        caches.open(CACHE)
            // La insignia aparte: si faltara, los avisos salen igual (con la figura de Chrome) y esto no se traba
            .then((cache) => cache.addAll([SIN_CONEXION, ICONO]).then(() => cache.add(INSIGNIA).catch(() => {})))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (evento) => {
    evento.waitUntil(
        caches.keys()
            .then((claves) => Promise.all(claves.filter((c) => c !== CACHE).map((c) => caches.delete(c))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (evento) => {
    const pedido = evento.request;

    // Al abrir una página: siempre de la red; si no hay conexión, el aviso.
    if (pedido.mode === 'navigate') {
        evento.respondWith(fetch(pedido).catch(() => caches.match(SIN_CONEXION)));

        return;
    }

    // El ícono y la insignia de los avisos salen de lo guardado. Todo lo demás va directo a la red.
    const ruta = pedido.method === 'GET' ? new URL(pedido.url).pathname : null;

    if (ruta === ICONO || ruta === INSIGNIA) {
        evento.respondWith(caches.match(ruta).then((guardado) => guardado || fetch(pedido)));
    }
});

// Un aviso que llega (lo manda App\Services\Avisos\WebPush, cifrado: solo este navegador lo puede leer).
// Con la misma etiqueta (el mismo paquete), el nuevo reemplaza al anterior y vuelve a sonar.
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
        data: { url: typeof datos.url === 'string' ? datos.url : '/admin' },
    }));
});

// Al tocar el aviso: si el sistema ya está abierto en esa página, se usa esa ventana (y se abre en el paquete);
// si no, se abre una nueva. Nunca lleva fuera del sistema.
self.addEventListener('notificationclick', (evento) => {
    evento.notification.close();

    const destino = new URL((evento.notification.data && evento.notification.data.url) || '/admin', self.location.origin);

    if (destino.origin !== self.location.origin) {
        return;
    }

    evento.waitUntil((async () => {
        const ventanas = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const misma = ventanas.find((v) => new URL(v.url).pathname === destino.pathname);

        if (misma) {
            try {
                await misma.focus();
            } catch (e) { /* el navegador no dejó traerla al frente: igual se abre en el paquete */ }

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
