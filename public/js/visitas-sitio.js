/*
 * El contador de visitas del sitio (App\Services\VisitasSitio): cuando la página se ve en la pantalla, le devuelve al
 * sistema su ficha (la página y de dónde llegó, cifrada). Una sola vez por página abierta.
 *
 * Espera a que se vea: una página que el navegador, TikTok o Google cargan por adelantado y nadie abre (o que queda
 * en una pestaña de atrás) no cuenta. Sin cookies propias y sin datos de la persona: solo la ficha. Si algo falla, no
 * pasa nada: la página sigue igual.
 */
(function () {
  'use strict';

  var guion = document.currentScript;
  var ficha = guion && guion.getAttribute('data-ficha');
  var url = guion && guion.getAttribute('data-url');

  if (!ficha || !url) {
    return;
  }

  var enviada = false;

  function esVuelta() {
    try {
      var navegacion = performance.getEntriesByType('navigation')[0];
      return !!navegacion && (navegacion.type === 'reload' || navegacion.type === 'back_forward');
    } catch (e) {
      return false;
    }
  }

  function enviar() {
    if (enviada) {
      return;
    }
    enviada = true;

    try {
      var datos = new FormData();
      datos.append('ficha', ficha);
      // Volver a cargar la página, o volver a ella con «Atrás», no es entrar de nuevo al sitio (el seguimiento de un
      // paquete se recarga solo cuando cambia el estado): cuenta como una página vista más, no como otra visita
      datos.append('vuelta', esVuelta() ? '1' : '0');

      // sendBeacon llega aunque la persona ya se esté yendo de la página; si el navegador no lo tiene, fetch
      if (navigator.sendBeacon && navigator.sendBeacon(url, datos)) {
        return;
      }

      if (window.fetch) {
        fetch(url, { method: 'POST', body: datos, credentials: 'same-origin', keepalive: true }).catch(function () {});
      }
    } catch (e) {
      // Sin contar: la página sigue igual
    }
  }

  function alVerse() {
    if (document.visibilityState === 'visible') {
      enviar();
      return;
    }

    document.addEventListener('visibilitychange', function cuandoSeVea() {
      if (document.visibilityState === 'visible') {
        document.removeEventListener('visibilitychange', cuandoSeVea);
        enviar();
      }
    });
  }

  // Chrome puede armar la página antes de que la abran (prerender): cuenta recién al abrirla
  if (document.prerendering) {
    document.addEventListener('prerenderingchange', alVerse, { once: true });
  } else {
    alVerse();
  }
})();
