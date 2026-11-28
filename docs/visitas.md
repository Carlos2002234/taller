# Contador de visitas (Admin → Visitas)

## Por qué cambió (28 de noviembre de 2026)
El contador viejo registraba en el servidor cada página servida. Del 26 al 28 de noviembre marcó
200 «visitantes» cuando Microsoft Clarity veía unas 12 personas reales: se colaban escáneres con
agente de navegador normal (la mayoría veía una sola página, de madrugada), nuestras pruebas y el
dueño cuando navegaba sin sesión en el panel.

## Cómo cuenta ahora
1. Al servir una página pública **no se registra nada**. El layout agrega un token firmado
   (`<meta name="visita">`, HMAC con `settings.visitas_clave`, que se crea solo) y carga
   `public/js/visitas.js` (`defer`, ~1 KB).
2. El script envía el token a `POST /api/visita` (mismo origen, `fetch` con `keepalive`) solo cuando
   la página **se vio de verdad**: 2,5 s visible (Page Visibility API; no cuenta pestañas en segundo
   plano ni precargas) o a la primera interacción (scroll, clic, toque, tecla). Si
   `navigator.webdriver` es verdadero (Playwright, Selenium, Puppeteer) no envía nada.
3. El endpoint responde siempre 204 y solo cuenta si:
   - el token es válido y tiene menos de 12 h;
   - `Origin` y `Referer` son del propio sitio y `Sec-Fetch-Site` (si viene) es `same-origin`;
   - el agente parece un navegador (`Mozilla/5.0 (…`, Chrome/Safari/Firefox/Edge, `Accept-Language`)
     y no es robot/herramienta (lista `VISITAS_AGENTES_ROBOT`: bots, curl, python, HeadlessChrome,
     Playwright, Puppeteer, Lighthouse, escáneres…);
   - `Sec-CH-UA` no dice «Headless» y su versión de Chromium coincide con la del agente
     (atrapa Chrome sin ventana que se hace pasar por uno normal);
   - el navegador no tiene sesión en el panel ni la cookie `rivera_no_contar`;
   - la IP no está en «IPs que no se cuentan» y, en producción, no es local (127.0.0.1 / ::1);
   - el visitante no pasó de 20 vistas por minuto ni 300 por día; la misma página repetida en menos
     de 10 s cuenta una vez.
   En desarrollo (`APP_DEBUG`) la respuesta trae `X-Visita: contada|<motivo>` para depurar.
4. El origen (Facebook, Google, directo…) se calcula al servir la página (Referer/UTM de esa
   petición) y viaja dentro del token.

Privacidad: igual que antes. Sin IP guardada, sin cookies de rastreo, `visitante` = hash con sal
diaria. La única cookie nueva (`rivera_no_contar`) solo existe en los navegadores del dueño y del
equipo y es técnica (no identifica a nadie), así que no requiere aviso de cookies.

IP real: detrás de Cloudflare Tunnel la IP llega en `CF-Connecting-IP`; solo se usa si la petición
viene de la propia máquina (127.0.0.1/::1), para que nadie la pueda falsificar desde fuera.

## Excluir al dueño y al equipo
- **Automático:** al iniciar sesión en el panel, ese navegador queda marcado «no contar» por 400 días
  (máximo que permiten los navegadores; se renueva en cada inicio de sesión), aunque luego cierre sesión.
- **Admin → Visitas → Tus dispositivos:** botón «Excluir este dispositivo» / «Volver a contar este dispositivo».
- **Navegadores donde no se inicia sesión** (el navegador interno de Instagram/Facebook en el celular,
  el celular de un empleado): en esa misma tarjeta hay un enlace privado `/no-contar/…`; se envía por
  WhatsApp y se abre en ese navegador. Es privado: no compartirlo con clientes.
- **IPs propias (opcional):** Admin → Configuración → «Estadísticas de visitas» → «IPs que no se
  cuentan» (una por línea; acepta rangos como `201.1.2.0/24`). Las IPs de casa y del celular cambian,
  por eso lo principal es marcar los dispositivos.

## Fecha de corte
`settings.visitas_desde` (Admin → Configuración → «Contar visitas desde»). Se fija sola con la primera
vista que registre el contador nuevo. Admin → Visitas muestra solo desde esa fecha, con una nota y el
enlace «Ver también los anteriores» (datos viejos, inflados por robots). La tabla no se borró.

## Comparar con Clarity
Admin → Visitas tiene el botón «Abrir Clarity» (si hay `CLARITY_ID`). Clarity cuenta sesiones y este
reporte personas por día: no darán igual, pero deben ser parecidos.

## Límites conocidos
Un robot que ejecute JavaScript en un Chrome real, con agente y versión coherentes y sin
`navigator.webdriver`, todavía podría contar. Es raro y caro para un escáner; si pasa, se nota como
picos de visitas de una página sin interacción.
