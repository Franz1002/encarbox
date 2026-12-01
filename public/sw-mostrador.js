/*
 * La pantalla de la tablet del mostrador (encarbox.org/mostrador). Con esto el navegador la instala como una app en
 * pantalla completa, y si un día se vuelve a abrir sin internet muestra la última que vio en vez del aviso del
 * navegador. Siempre pide primero la de ahora; guarda una copia solo de lo que usa esta pantalla (la página, sus
 * estilos, su guion, la letra y las imágenes). El video no: lo pide por partes y el navegador lo guarda a su manera.
 *
 * Solo atiende la pantalla del mostrador (su alcance es /mostrador). Ojo: el del panel (sw.js), al activarse, borra
 * los guardados que no son suyos; en la tablet no se abre el panel, y si se abriera, esta copia se arma de nuevo.
 */
var GUARDADO = 'encarbox-mostrador-v1';

self.addEventListener('install', function () {
  self.skipWaiting();
});

self.addEventListener('activate', function (evento) {
  evento.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', function (evento) {
  var pedido = evento.request;
  var url = new URL(pedido.url);

  // Solo lo de este sitio, sin lo que cambia siempre (si cambió algo) ni lo que se pide por partes (el video)
  if (pedido.method !== 'GET' || url.origin !== self.location.origin || url.pathname.indexOf('/mostrador/version') === 0 || pedido.headers.has('range')) {
    return;
  }

  evento.respondWith(
    fetch(pedido)
      .then(function (respuesta) {
        if (respuesta.status === 200 && respuesta.type === 'basic') {
          var copia = respuesta.clone();
          caches.open(GUARDADO).then(function (guardado) {
            // Una sola copia de cada archivo: la de antes (otro ?v=) se va
            return guardado.keys().then(function (pedidos) {
              pedidos.forEach(function (viejo) {
                if (new URL(viejo.url).pathname === url.pathname && viejo.url !== pedido.url) {
                  guardado.delete(viejo);
                }
              });
              return guardado.put(pedido, copia);
            });
          }).catch(function () {});
        }
        return respuesta;
      })
      .catch(function () {
        return caches.match(pedido, { ignoreSearch: true }).then(function (guardada) {
          return guardada || Response.error();
        });
      })
  );
});
