/*
 * La pantalla de la tablet del mostrador (App\Services\PantallaMostrador): pasa sola de una pantalla a la otra, cada
 * una el tiempo que dice (data-segundos), con su barra arriba, como en las historias de las redes.
 *
 * - Tocarla la detiene 30 segundos («En pausa»), para escanear un QR con calma; otro toque la sigue.
 * - El video va por partes: cada vuelta sigue donde quedó y, al terminar, la próxima empieza de nuevo.
 * - La pantalla no se apaga mientras está abierta (si el navegador lo permite).
 * - Cada 5 minutos pregunta si cambió algo (una promoción, los precios o el diseño) y, si cambió, se vuelve a cargar.
 *   Sin internet sigue con lo que tiene: solo se recarga cuando el sistema le contesta.
 * - Si no está instalada como app, ofrece «Pantalla completa».
 * Si algo de esto falla, la pantalla sigue pasando igual.
 */
(function () {
  'use strict';

  var raiz = document.querySelector('[data-mostrador]');
  if (!raiz) {
    return;
  }

  var diapos = Array.prototype.slice.call(raiz.querySelectorAll('[data-diapositiva]'));
  var barras = Array.prototype.slice.call(raiz.querySelectorAll('.mo-avance li'));
  var avisoPausa = raiz.querySelector('[data-pausa]');
  var botonCompleta = raiz.querySelector('[data-completa]');

  // Tocarla la detiene este tiempo
  var PAUSA_MS = 30000;
  // Cada cuánto pregunta si cambió algo
  var REVISAR_MS = 5 * 60000;
  // Abierta tanto tiempo, se vuelve a cargar (con internet): una página abierta días seguidos se pone pesada
  var RECARGAR_MS = 12 * 3600000;

  var actual = 0;
  var reloj = null;
  var inicio = 0;
  var restante = 0;
  var pausada = false;
  var relojPausa = null;
  var abierta = Date.now();

  function segundos(diapo) {
    return Math.max(3, parseInt(diapo.getAttribute('data-segundos'), 10) || 12);
  }

  function videoDe(diapo) {
    return diapo ? diapo.querySelector('[data-video]') : null;
  }

  function reproducir(video) {
    if (!video) {
      return;
    }
    try {
      var promesa = video.play();
      if (promesa && promesa.catch) {
        promesa.catch(function () {});
      }
    } catch (e) {
      // Sin video: la pantalla queda con su portada
    }
  }

  function mostrar(i) {
    var antes = diapos[actual];
    var diapo = diapos[i];

    if (antes && antes !== diapo) {
      antes.removeAttribute('data-activa');
      antes.setAttribute('data-saliendo', '');
      antes.setAttribute('aria-hidden', 'true');
      if (videoDe(antes)) {
        videoDe(antes).pause();
      }
      setTimeout(function () {
        antes.removeAttribute('data-saliendo');
      }, 800);
    }

    actual = i;
    diapo.removeAttribute('data-saliendo');
    diapo.setAttribute('data-activa', '');
    diapo.setAttribute('aria-hidden', 'false');

    // Las de antes, llenas; la de ahora, de cero (se le quita y se le pone, para que su animación vuelva a empezar)
    barras.forEach(function (barra, j) {
      barra.className = j < i ? 'hecha' : '';
    });
    if (barras[i]) {
      void barras[i].offsetWidth;
      barras[i].className = 'actual';
    }

    var video = videoDe(diapo);
    if (video && video.ended) {
      video.currentTime = 0;
    }
    reproducir(video);

    restante = segundos(diapo) * 1000;
    programar();
  }

  function siguiente() {
    mostrar((actual + 1) % diapos.length);
  }

  function programar() {
    clearTimeout(reloj);
    if (pausada || diapos.length < 2) {
      return;
    }
    inicio = Date.now();
    reloj = setTimeout(siguiente, restante);
  }

  // El video que termina antes de su tiempo: la próxima vez empieza de nuevo, y pasa a la que sigue
  diapos.forEach(function (diapo) {
    var video = videoDe(diapo);
    if (!video) {
      return;
    }
    video.addEventListener('ended', function () {
      video.currentTime = 0;
      if (diapos[actual] === diapo && !pausada && diapos.length > 1) {
        siguiente();
      }
    });
  });

  // ---- Tocarla: en pausa 30 segundos, o seguir ----

  function pausar() {
    if (pausada) {
      return;
    }
    pausada = true;
    clearTimeout(reloj);
    restante = Math.max(1500, restante - (Date.now() - inicio));
    raiz.setAttribute('data-en-pausa', '');
    if (avisoPausa) {
      avisoPausa.hidden = false;
    }
    if (videoDe(diapos[actual])) {
      videoDe(diapos[actual]).pause();
    }
    clearTimeout(relojPausa);
    relojPausa = setTimeout(seguir, PAUSA_MS);
  }

  function seguir() {
    if (!pausada) {
      return;
    }
    pausada = false;
    clearTimeout(relojPausa);
    raiz.removeAttribute('data-en-pausa');
    if (avisoPausa) {
      avisoPausa.hidden = true;
    }
    reproducir(videoDe(diapos[actual]));
    programar();
  }

  raiz.addEventListener('click', function (evento) {
    if (evento.target.closest && evento.target.closest('[data-completa]')) {
      return;
    }
    if (pausada) {
      seguir();
    } else {
      pausar();
    }
  });

  // ---- Pantalla completa, si no está instalada como app ----

  var comoApp = false;
  try {
    comoApp = window.matchMedia('(display-mode: fullscreen)').matches || window.matchMedia('(display-mode: standalone)').matches;
  } catch (e) {
    comoApp = false;
  }

  if (botonCompleta && !comoApp && document.fullscreenEnabled) {
    var mostrarBoton = function () {
      botonCompleta.hidden = !!document.fullscreenElement;
    };
    mostrarBoton();
    document.addEventListener('fullscreenchange', mostrarBoton);
    botonCompleta.addEventListener('click', function (evento) {
      evento.stopPropagation();
      try {
        var promesa = document.documentElement.requestFullscreen();
        if (promesa && promesa.catch) {
          promesa.catch(function () {});
        }
      } catch (e) {
        // Sin pantalla completa: sigue igual
      }
    });
  }

  // ---- La pantalla siempre encendida ----

  var encendida = null;

  function mantenerEncendida() {
    if (!('wakeLock' in navigator) || encendida || document.visibilityState !== 'visible') {
      return;
    }
    navigator.wakeLock.request('screen').then(function (bloqueo) {
      encendida = bloqueo;
      bloqueo.addEventListener('release', function () {
        encendida = null;
      });
    }).catch(function () {});
  }

  // ---- Ponerse al día sola ----

  var version = raiz.getAttribute('data-version');
  var urlVersion = raiz.getAttribute('data-url-version');

  function revisar() {
    if (!window.fetch || !urlVersion) {
      return;
    }
    fetch(urlVersion, { cache: 'no-store', credentials: 'same-origin' })
      .then(function (respuesta) {
        return respuesta.ok ? respuesta.json() : null;
      })
      .then(function (datos) {
        if (datos && datos.version && (datos.version !== version || Date.now() - abierta > RECARGAR_MS)) {
          location.reload();
        }
      })
      .catch(function () {
        // Sin internet: sigue con lo que tiene
      });
  }

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') {
      mantenerEncendida();
      revisar();
    }
  });

  setInterval(revisar, REVISAR_MS);
  mantenerEncendida();

  // Para tenerla como app: el navegador la instala en pantalla completa (sw-mostrador.js)
  if ('serviceWorker' in navigator && raiz.getAttribute('data-sw')) {
    navigator.serviceWorker.register(raiz.getAttribute('data-sw'), { scope: raiz.getAttribute('data-alcance') || '/mostrador' })
      .catch(function () {});
  }

  if (diapos.length > 0) {
    mostrar(0);
  }
})();
