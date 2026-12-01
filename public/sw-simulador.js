/*
 * El simulador del chat para grabar videos (encarbox.org/simulador). Solo para que el navegador lo instale como una
 * app, sin su barra (así la grabación se ve como el WhatsApp de un cliente), y para decir qué pasa si se abre sin
 * internet. No guarda nada: la página es siempre la de ahora, con el precio de ahora.
 *
 * Solo atiende el simulador (su alcance es /simulador). Ojo: el del panel (sw.js), al activarse, borra los guardados
 * que no son suyos; este no tiene.
 */
self.addEventListener('install', function () {
  self.skipWaiting();
});

self.addEventListener('activate', function (evento) {
  evento.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', function (evento) {
  if (evento.request.mode !== 'navigate') {
    return;
  }

  evento.respondWith(
    fetch(evento.request).catch(function () {
      return new Response(
        '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
          + '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Sin conexión</title></head>'
          + '<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#efeae2;'
          + 'font-family:Roboto,system-ui,sans-serif;color:#111b21;text-align:center">'
          + '<div style="padding:24px"><p style="margin:0 0 8px;font-size:18px;font-weight:600">Sin conexión</p>'
          + '<p style="margin:0;color:#54656f">Conéctate a internet para abrir el simulador.</p></div></body></html>',
        { headers: { 'Content-Type': 'text/html; charset=utf-8' } }
      );
    })
  );
});
