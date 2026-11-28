// Contador de visitas propio (anónimo, sin cookies). Ver app/modelos/visitas.php.
// La página solo se cuenta si una persona la vio de verdad: tras ~2,5 s visible
// o a la primera interacción (scroll, clic, toque o tecla). Robots y escáneres que
// no ejecutan JavaScript, o que abren la página sin mostrarla, no llegan a enviarla.

(function () {
  'use strict';

  var meta = document.querySelector('meta[name="visita"]');
  // Navegadores manejados por programas (Playwright, Selenium, Puppeteer…) avisan con navigator.webdriver
  if (!meta || navigator.webdriver) return;

  var token = meta.getAttribute('content');
  var destino = meta.getAttribute('data-url');
  var MS_VISIBLE = 2500;
  var enviado = false;
  var acumulado = 0;
  var desde = null;
  var temporizador = null;
  var eventos = ['scroll', 'pointerdown', 'keydown', 'touchstart'];

  function enviar() {
    if (enviado) return;
    enviado = true;
    clearTimeout(temporizador);
    eventos.forEach(function (tipo) { window.removeEventListener(tipo, interaccion, true); });
    document.removeEventListener('visibilitychange', cambioVisibilidad);
    try {
      // keepalive: se completa aunque la persona cambie de página enseguida
      fetch(destino, {
        method: 'POST', body: token, keepalive: true, credentials: 'same-origin',
        headers: { 'Content-Type': 'text/plain;charset=UTF-8' }
      }).catch(function () {});
    } catch (e) {
      if (navigator.sendBeacon) navigator.sendBeacon(destino, token);
    }
  }

  function interaccion() {
    if (document.visibilityState === 'visible') enviar();
  }

  // Solo corre el reloj mientras la pestaña está visible (no cuenta las que se abren en segundo plano o en precarga)
  function cambioVisibilidad() {
    if (document.visibilityState === 'visible' && !document.prerendering) {
      desde = Date.now();
      temporizador = setTimeout(enviar, Math.max(0, MS_VISIBLE - acumulado));
    } else if (desde !== null) {
      acumulado += Date.now() - desde;
      desde = null;
      clearTimeout(temporizador);
    }
  }

  eventos.forEach(function (tipo) { window.addEventListener(tipo, interaccion, { capture: true, passive: true }); });
  document.addEventListener('visibilitychange', cambioVisibilidad);
  if (document.prerendering) {
    document.addEventListener('prerenderingchange', cambioVisibilidad, { once: true });
  } else {
    cambioVisibilidad();
  }
})();
