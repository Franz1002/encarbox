/*
 * Service worker de Encarbox. Es mínimo a propósito: no guarda páginas del sistema
 * (todo va siempre a la red, así nunca se ve información vieja). Solo muestra un aviso
 * cuando el celular se queda sin conexión.
 */
const CACHE = 'encarbox-v1';
const SIN_CONEXION = '/sin-conexion.html';
const ICONO = '/img/pwa/icono-192.png';

self.addEventListener('install', (evento) => {
    evento.waitUntil(
        caches.open(CACHE)
            .then((cache) => cache.addAll([SIN_CONEXION, ICONO]))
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

    // El ícono del aviso sale de lo guardado. Todo lo demás va directo a la red.
    if (pedido.method === 'GET' && new URL(pedido.url).pathname === ICONO) {
        evento.respondWith(caches.match(ICONO).then((guardado) => guardado || fetch(pedido)));
    }
});