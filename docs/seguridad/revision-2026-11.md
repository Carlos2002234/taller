# Revisión y refuerzo de seguridad — noviembre 2026

**Tienda:** Rivera Grupo Automotriz (riveraautomotriz.com) · **Fecha:** 2026-11-28 · **Rama:** `refuerzo-seguridad`
**Guía usada:** OWASP ASVS 4.0 (niveles 1–2) · **Alcance:** código del repositorio, configuración de producción **solo leída** (sin valores de secretos), pruebas en local con una base sintética `taller_seguridad`. No se tocó producción, Caddy, cloudflared, Cloudflare ni la base `taller` del dueño.

> Este documento no contiene contraseñas, tokens ni datos de clientes. Donde se menciona un secreto se indica solo **dónde está y de qué tipo es**.

---

## 1. Plataforma detectada y qué se pudo verificar

| Componente | Lo que existe realmente | Cómo se verificó |
|---|---|---|
| Frontend | HTML generado por PHP + Tailwind compilado (`public/css/app.css`) + JS propio sin librerías (`public/js/*.js`) | Código |
| Backend | PHP 8 puro, sin Composer ni dependencias (`public/index.php` → `despachar()` en `app/core/router.php`) | Código |
| Base de datos | MariaDB 13.0.2 en la misma Mac; base `taller_produccion`, usuario `taller_prod`@127.0.0.1 | Lectura de `mysql.user` y grants (sin contraseñas) |
| Hosting | Mac del dueño: **Cloudflare Tunnel** (cloudflared, servicio launchd `com.rivera.cloudflared`) → **Caddy** 127.0.0.1:8080 (`/opt/homebrew/etc/Caddyfile`, idéntico a `docs/produccion/Caddyfile` de `main`) → **PHP-FPM** pool `taller-produccion` 127.0.0.1:9081 → MariaDB | Lectura de archivos y puertos en escucha |
| Dominio / DNS / CDN | Cloudflare (NS jasmine/nikon). Solo registro TXT de Google. **Sin MX, sin SPF, sin DMARC** | `dig` público |
| Autenticación | Solo personal del panel (roles `duenio` / `empleado`), contraseña con `password_hash`. **Clientes sin cuenta** | Código |
| Pagos | **No hay pasarela de tarjeta** (tarjeta solo en el local). En línea: SINPE Móvil / transferencia + comprobante (JPG/PNG/PDF) y **aprobación manual del dueño** | Código (`app/modelos/pedidos*.php`, `comprobantes.php`) |
| Correo | Gmail SMTP propio (`app/servicios/correo.php`) solo para avisos internos de consultas | Código |
| Mensajería | Telegram Bot API para avisos internos | Código |
| Analítica | Microsoft Clarity (solo producción, fuera del panel), Cloudflare Web Analytics, contador propio de visitas | Código |
| Monitoreo | UptimeRobot (clave de solo lectura en `settings`), Admin → Monitoreo | Código |
| Tareas | launchd: respaldo diario 2:30 a. m., pedidos vencidos cada hora, estado del servidor | `~/Library/LaunchAgents/com.rivera.*` |
| CI/CD | **No existe** (sin `.github/`); despliegue manual con `git pull` en `/Users/carlosrivera/taller-produccion` | Repositorio |
| Shopify / GraphQL / webhooks | **No aplica**: no existen | Código |

**Quién decide qué:**
- **Precio y total:** el servidor, con precios de la base (`crear_pedido()`), en colones enteros, dentro de una transacción con `FOR UPDATE`. Lo que mande el navegador (precio, total) se ignora (probado: el carrito de prueba envía `"precio":1` y el pedido sale con el precio real).
- **Confirmación del pago:** solo el **dueño**, manualmente, desde `comprobante_enviado`, con comprobante pendiente y la casilla «Verifiqué en mi cuenta que entró ₡X» (`aprobar_pago()`). Nada se aprueba solo.
- **Entrega:** dueño o empleado marcan `en_preparacion` → `entregado`, solo desde `pagado`.

**Rutas:** públicas (inicio, tienda, producto, carrito, checkout, confirmación, servicios, ubicación, contacto, preguntas, legales, `mi-pedido`, `api/carrito`, `api/visita`, `no-contar/{firma}`, sitemap, robots); privadas `/admin/*` (todas con `requerir_admin()` y, donde corresponde, `requerir_admin('duenio')`); `estilos` e `instalacion` solo en desarrollo.

**Datos sensibles:** nombre, teléfono, correo y dirección de clientes (orders, consultas), comprobantes de pago (archivos privados en `storage/comprobantes`), datos de depósito del negocio (SINPE, IBAN, cédula en `settings`), hashes de contraseñas (`users`), claves de UptimeRobot/Clarity (`settings`, tipo secreto), y en `.env`: `DB_PASS`, `TELEGRAM_BOT_TOKEN`, `GMAIL_CLAVE_APP`.

---

## 2. Hallazgos

Severidad: **Crítica / Alta / Media / Baja / Info**. Estado: **Corregido y probado** · **Verificado (sin cambio)** · **Pendiente** (fuera del repo o requiere aprobación) · **Pendiente de verificar** · **No aplica**.

| # | Sev. | Hallazgo | Evidencia (sin datos sensibles) | Cambio aplicado | Estado |
|---|---|---|---|---|---|
| S1 | **Crítica** | Secretos escritos en un chat: contraseña del panel (admin), contraseña de la base de datos y clave de aplicación de Gmail | Reportado por el dueño. Ubicación: conversación de chat. Tipos: credencial de panel, `DB_PASS`, `GMAIL_CLAVE_APP` | La contraseña de la BD **ya se rotó**. En código: cambiar la contraseña ahora **cierra las demás sesiones** (S3) y avisa por Telegram/correo | **Pendiente**: rotar contraseña del panel y revocar/crear nueva clave de Gmail (pasos en §4) |
| S2 | **Alta** | Al guardar Configuración, los **Términos y la Política de privacidad se recortaban a 500 caracteres** (el campo permite 20 000) | `app/paginas/admin/configuracion.php`: `$texto($clave)` con máximo 500 para todos los campos. En producción ambos textos miden 493 caracteres y el de términos termina a media frase; el texto base mide 1 715 / 2 087. El checkout exige aceptar esos textos (Ley 8968) | Los campos `legal` se leen hasta 20 000 caracteres | **Corregido y probado**. **Pendiente** en producción: tras desplegar, volver a pegar los textos completos en Configuración |
| S3 | **Alta** | Cambiar la contraseña **no cerraba otras sesiones** abiertas (ni la del empleado cuando el dueño le pone una nueva). Con una contraseña filtrada, una sesión del atacante sobrevivía a la rotación | `app/core/auth.php`: `usuario_actual()` solo revisaba `activo` | Huella HMAC del hash de la contraseña guardada en la sesión al ingresar; si la contraseña cambia, las sesiones viejas se cierran. Quien la cambia sigue adentro (`renovar_huella_sesion()`) | **Corregido y probado** (tests/seguridad.sh §1). Efecto al desplegar: **todas** las sesiones del panel se cierran una vez |
| S4 | **Alta** | Sin registro de auditoría ni alertas para acciones sensibles: cambio de **cuenta de depósito** (SINPE/IBAN), altas de usuarios y cambios de rol, precios, quién vio comprobantes, consultas eliminadas, cancelación de pedidos pagados (devoluciones) | Solo existía `order_status_log` (estados de pedido) e `intentos` (logins) | Tabla `auditoria` (`app/modelos/auditoria.php`) con usuario, fecha, IP y detalle **sin secretos** (cuentas enmascaradas a los últimos 4). **Alertas** por Telegram/correo: datos de pago cambiados, usuario nuevo / rol / reactivación / contraseña, login bloqueado (máx. 1 cada 10 min), pedido pagado cancelado, contraseña cambiada. Retención: auditoría 2 años, intentos 90 días | **Corregido y probado**. **Pendiente**: aplicar la migración en producción (§5). No se agregó pantalla para verla (sería función nueva): consulta SQL en §6 |
| S5 | **Alta** | **Sin MFA** en el panel | `app/core/auth.php` solo usa correo + contraseña | — (implementar TOTP propio es un módulo nuevo) | **Pendiente**: Cloudflare Access delante de `/admin*` (§4, sin código) |
| S6 | **Alta** | **Respaldos solo en el mismo disco** de la Mac, sin cifrar fuera de ella; no incluyen `.env`, Caddyfile, pool de PHP-FPM ni launchd | `/Users/carlosrivera/taller-local/produccion/respaldar.sh` → `/Users/carlosrivera/taller-respaldos` (permisos 700, 14 días) | — | **Pendiente**: copia externa cifrada (§4). Restauración **probada** (§7) |
| S7 | **Alta** | **MariaDB escucha en todas las interfaces** (`*:3306`) con el **firewall de macOS apagado**; existen **cuentas anónimas** (`''@localhost`, `''@192.168.1.35`) y permisos `PUBLIC` sobre `test`/`test_%` | `@@bind_address` = NULL, `lsof` muestra `mariadbd *:3306`, `socketfilterfw` = disabled, `mysql.user` | — (es el servidor de producción) | **Pendiente** (§4) |
| S8 | **Media** | «Mi pedido»: el bloqueo era solo por IP; los números de pedido son secuenciales, así que con muchas IPs se podía probar teléfonos de un pedido concreto | `app/paginas/mi-pedido.php` | Además: 5 teléfonos equivocados para el **mismo número de pedido** → ese pedido no se puede consultar 15 min (desde ninguna IP). El cliente legítimo ve el mensaje con el enlace de WhatsApp | **Corregido y probado** (§4 de las pruebas) |
| S9 | **Media** | No se detectaban **comprobantes reutilizados** en varios pedidos | `payment_proofs` sin huella | Tabla `comprobantes_huellas` (SHA-256). El detalle del pedido en el panel avisa «este MISMO archivo ya se subió en RGA-…». Solo alerta: el dueño sigue decidiendo | **Corregido y probado**. Límite: detecta archivos idénticos, no una captura nueva del mismo SINPE (por eso sigue siendo obligatorio verificar el ingreso en el banco) |
| S10 | **Media** | Doble envío del checkout (doble toque, reintento de red, JS desactivado) creaba **dos pedidos** y apartaba stock doble: solo el JS lo evitaba | Probado con el código original: 2 envíos simultáneos del mismo formulario = **2 pedidos** | Identificador de intento por formulario + candado por intento en `storage/cache/checkout` (flock, sin cambios de esquema); el segundo envío espera y lleva al pedido ya creado. Si la carpeta no se puede usar, el checkout sigue igual que antes | **Corregido y probado** (3 de 3 corridas = 1 pedido). Queda igual que antes: un reintento tardío con la cookie vieja recibe «La sesión expiró» (no crea pedido) |
| S11 | **Media** | **Clarity grababa texto con datos personales** (nombre, teléfono, dirección, montos) en checkout, confirmación, «Mi pedido» y contacto | `app/vistas/layout.php` carga Clarity en todas las páginas públicas; Clarity solo enmascara campos de formulario por defecto | `<main data-clarity-mask="True">` en esas 4 secciones (el texto no sale del navegador). El resto se graba igual | **Corregido** (atributo verificado en HTML). **Pendiente de verificar** en una grabación real de Clarity |
| S12 | **Media** | PHP-FPM corre como el **usuario principal de la Mac** (`carlosrivera`) y sin `open_basedir`: una falla en PHP tendría acceso a todos sus archivos (llaves, otros proyectos, respaldos) | `/opt/homebrew/etc/php/*/php-fpm.d/taller-produccion.conf` (sin `user`/`open_basedir`) | — | **Pendiente** (§4) |
| S13 | **Media** | Caddy pasaría a PHP un archivo `.php` que apareciera dentro de `/uploads` (Apache lo bloqueaba con `.htaccess`, Caddy no) | Probado en local con una copia del Caddyfile de producción: `/uploads/productos/x.php` → llega a PHP | La app nunca escribe `.php` ahí (fotos re-dibujadas a WebP con nombre aleatorio): es defensa en profundidad. Regla `@subidas_ejecutables` → 403 en `docs/produccion/Caddyfile` | **Corregido en la propuesta y probado** en un Caddy local (403). **Pendiente**: aplicarlo en el Caddyfile real |
| S14 | **Media** | El usuario de la app en la BD (`taller_prod`) tiene `CREATE, DROP, ALTER, INDEX` (necesarios solo para migraciones) | `SHOW GRANTS` | — | **Pendiente** (§4) |
| S15 | **Media** | Dominio **sin SPF, DKIM ni DMARC** y sin MX: cualquiera puede mandar correos falsos «de» `@riveraautomotriz.com` (ej. «nuevos datos de SINPE») | `dig TXT` / `_dmarc` / `MX` vacíos | — | **Pendiente** (§4, Cloudflare DNS) |
| S16 | Baja | Sin **re-autenticación** para operaciones críticas (datos de pago, usuarios) | Configuración y Usuarios solo piden sesión de dueño | Mitigado con auditoría + alerta inmediata (S4) | **Pendiente** (pedir contraseña actual al guardar «Pagos»: cambia el formulario, requiere visto bueno) |
| S17 | Baja | `sharp` (herramienta de imágenes, **solo desarrollo**) con avisos altos de libvips | `npm audit`: 1 alta en `sharp@0.33.5`; `npm audit --omit=dev`: 0 | — (actualizar a 0.35.x cambia API; el servidor no usa Node) | **Pendiente**: actualizar y regenerar imágenes en la PC |
| S18 | Baja | La tabla `intentos` crecía sin límite (correos e IPs de intentos) | Sin limpieza | Limpieza a 90 días en la tarea de cada hora | **Corregido** |
| S19 | Info | Registro de accesos de Caddy: el archivo configurado no existe en disco | `/opt/homebrew/var/log/caddy-taller-acceso.log` ausente | — | **Pendiente de verificar** (¿Caddy corre con la config actual? `brew services restart caddy` tras revisar) |
| S20 | Info | Otros servicios de la Mac escuchan en la red local (`*:3000`, `*:3010`, `*:5678`, AirPlay) con el firewall apagado | `lsof` | Fuera del alcance de la tienda | Recomendado: activar firewall (S7) |

### Controles verificados sin cambios (funcionan bien)

| Control (ASVS) | Evidencia | Estado |
|---|---|---|
| Precios, envío y total en el servidor (V11) | `crear_pedido()` con precios de la BD, colones enteros, carrito limitado a 30 productos × 99 u. | Verificado y probado |
| Stock sin sobreventa (V11) | Transacción + `FOR UPDATE`; 4 compras simultáneas por la última unidad → 1 pedido, stock 0 | Verificado y probado |
| Estados del pedido y pago separados de la entrega (V11) | `transicion_pedido()` con estados permitidos + historial con usuario; no se puede saltar a «Entregado» | Verificado y probado |
| JAMÁS aprobar sin comprobante / solo el dueño (V4) | `aprobar_pago()`; empleado no aprueba ni cancela (probado por POST directo) | Verificado y probado |
| Cliente solo ve sus pedidos (V4) | Sesión autorizada por número + teléfono; otra sesión es redirigida | Verificado y probado |
| CSRF en todos los POST (V4.2.2) | `verificar_csrf()` en las 13 páginas con formularios; logout solo por POST | Verificado |
| SQL parametrizado (V5.3) | PDO preparado, `EMULATE_PREPARES=false`; `IN (...)` armado solo con `?` | Verificado |
| Escape de salida / CSP (V5, V14) | `e()` en vistas; CSP sin `unsafe-inline`; `nosniff`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, HSTS | Verificado y probado (encabezados) |
| Subida de comprobantes (V12) | Tipo real (finfo + getimagesize / `%PDF-`), ≤ 5 MB, nombre aleatorio, fuera de la web, solo con sesión del panel, ruta validada con `realpath` | Verificado y probado (PHP disfrazado rechazado) |
| Contraseñas y login (V2) | `password_hash`, mínimo 10, rehash; mismo mensaje y tiempo para correo inexistente; 5 fallos por correo / 10 por IP = 15 min | Verificado |
| Cookies de sesión (V3) | HttpOnly, SameSite=Lax, Secure si llega por HTTPS (`X-Forwarded-Proto`), `use_strict_mode`, nuevo ID al ingresar, 2 h de inactividad, sesiones en carpeta 700 | Verificado en código. **Pendiente de verificar** el atributo `Secure` en producción (§4) |
| Caché de páginas privadas (V8) | Panel y «Mi pedido» envían `no-store`; páginas públicas `private, no-cache` (nunca en caché de Cloudflare) | Verificado y probado |
| Redirecciones (V5.1.5) | `volver` del login limitado a rutas `admin/...` | Verificado |
| SSRF (V12.6) | Las únicas llamadas salientes van a Telegram, Gmail, UptimeRobot, Clarity y la URL de monitoreo del `.env`; ninguna URL viene del visitante | Verificado |
| CORS | No se envía ningún `Access-Control-*` (solo mismo origen) | Verificado |
| Errores sin detalles internos (V7) | `APP_ENV=produccion` en el `.env` de producción fuerza `display_errors=0`; el pool de FPM también lo apaga | Verificado (nombre y valor no secreto de la variable) |
| Secretos fuera del repo | `.env` ignorado; historial de Git revisado: solo ejemplos (`abcdefghijklmnop`, `123456789`, `la-contraseña-que-guardaste`); sin llaves privadas ni volcados | Verificado |
| Permisos de `.env` de producción | `-rw-------` (600) | Verificado |
| Tarjetas / PCI | No hay pasarela en línea ni campos de tarjeta; ningún dato de tarjeta entra al servidor | No aplica en la web (ver §4 sobre el datáfono del local) |
| Webhooks de pago, Shopify, GraphQL, cupones, cuentas de cliente, recuperación de contraseña por correo | No existen | No aplica |

---

## 3. Archivos modificados y verificación

**Archivos:**
- Nuevos: `app/modelos/auditoria.php`, `database/migraciones/2026-11-28-seguridad.sql`, `tests/seguridad.sh`, `docs/seguridad/revision-2026-11.md`.
- Modificados: `app/core/auth.php` (huella de sesión, auditoría de login/bloqueo), `app/paginas/admin/cuenta.php`, `salir.php`, `usuario-form.php`, `configuracion.php` (auditoría + **fix de textos legales**), `producto-form.php`, `consultas.php`, `comprobante-archivo.php`, `pedido.php` (aviso de comprobante repetido, alerta de cancelación pagada), `app/modelos/usuarios.php`, `configuracion.php`, `comprobantes.php` (huella SHA-256), `app/paginas/checkout.php` (idempotencia), `mi-pedido.php` (bloqueo por número), `app/vistas/layout.php` (máscara de Clarity), `app/tareas/liberar-pedidos-vencidos.php` (retención), `database/schema.sql`, `docs/produccion/Caddyfile` (propuesta), `docs/seguridad.md`.
- Sin cambios de diseño, textos públicos, precios ni flujos comerciales. Única adición visible: un campo oculto en el checkout y el aviso rojo de comprobante repetido en el panel.

**Comandos y resultados (local, base sintética `taller_seguridad`, `php -S` con 4 workers):**

| Comando | Resultado |
|---|---|
| `bash tests/flujo-completo.sh` **antes** de los cambios (línea base) | 30/32. Las 2 fallas son `/.htaccess` y `/uploads/.htaccess` servidos por `php -S`, que no aplica `.htaccess` (artefacto del servidor de pruebas) |
| `bash tests/flujo-completo.sh` **después** | 30/32 (mismas 2 fallas del servidor de pruebas; ninguna nueva) |
| `bash tests/seguridad.sh` (nuevo) | **35/35**, repetible dos veces seguidas |
| Doble envío simultáneo, código **original** vs **nuevo** | 2 pedidos vs 1 pedido (3 corridas) |
| `tests/seguridad.sh` **sin** la migración aplicada | Todos los flujos funcionan (login, permisos, pedidos, comprobantes, configuración); solo fallan las 5 comprobaciones de auditoría/huella, que van al log → el código se puede desplegar antes que la migración |
| Caddy local con copia del Caddyfile **actual** | `/uploads/productos/x.php` llega a PHP (S13 confirmado) |
| Caddy local con la **propuesta** | `.php`/`.PHTML` en uploads → 403; `/.env`, `/.htaccess`, `/database/schema.sql` → 403; `/` → 200 |
| `caddy validate` de la propuesta | `Valid configuration` |
| `php -l` de todos los archivos tocados | Sin errores |
| `schema.sql` + `seed.sql` + migración en base vacía | OK (migración idempotente) |
| `npm audit --omit=dev` / `npm audit` | 0 / 1 alta (`sharp`, solo desarrollo) |
| Páginas públicas (inicio, tienda, producto, servicios, ubicación, contacto, preguntas, carrito, checkout, mi-pedido) | 200, sin errores en el log de PHP |

`tests/seguridad.sh` cubre: revocación de sesiones al cambiar contraseña; empleado sin aprobar/cancelar ni entrar a Configuración/Usuarios/Productos; cliente limitado a su pedido; bloqueo por número de pedido sin afectar a otros pedidos; comprobante repetido; auditoría de datos de pago y de comprobantes vistos, sin contraseñas; doble envío = 1 pedido; carrera por la última unidad; `no-store` y encabezados. Se niega a correr si la base no se llama *prueba/seguridad/test*.

**No probado (no existe la función o queda fuera de local):** pago con tarjeta aprobado/rechazado, webhooks duplicados o fuera de orden, devoluciones por pasarela, recuperación de cuenta por correo (no existen); checkout en un celular real y envío real de Telegram/Gmail (no hay credenciales en local; el código de avisos es el mismo que ya funciona en producción y cualquier fallo solo va al log).

---

## 4. Pendientes fuera del repositorio

| Prioridad | Qué | Dónde (ruta exacta) | Responsable |
|---|---|---|---|
| **P0 hoy** | **Rotar la contraseña del panel** expuesta en el chat. Hacerlo **después** de desplegar esta rama: así se cierran todas las demás sesiones | `https://riveraautomotriz.com/admin/cuenta` → Cambiar contraseña (12+ caracteres, única, en un gestor de contraseñas) | Dueño |
| **P0 hoy** | **Revocar la clave de aplicación de Gmail** expuesta y crear otra | Google: `myaccount.google.com` → Seguridad → Verificación en 2 pasos → **Contraseñas de aplicaciones** → borrar la vieja → crear «Tienda Rivera» → pegarla en `GMAIL_CLAVE_APP` del `.env` de producción → `brew services restart php` → probar con `php app/tareas/probar-correo.php` o Admin → Consultas → Probar correo | Dueño |
| **P0 hoy** | Confirmar que la contraseña nueva de la BD **solo** está en el `.env` de producción (no en notas/chats) y revisar la actividad de la cuenta Google (dispositivos y accesos recientes) | `myaccount.google.com` → Seguridad → Tus dispositivos / Actividad reciente | Dueño |
| **P1 esta semana** | **MFA para el panel con Cloudflare Access** (gratis hasta 50 usuarios, sin código) | Cloudflare → Zero Trust → Access → Applications → Add → Self-hosted → dominio `riveraautomotriz.com`, ruta `admin*` → política «Allow» con los correos del dueño y empleados (código de un solo uso por correo o Google). Probar en una ventana privada que `/admin` pide el código y que la tienda pública sigue libre | Dueño (con apoyo técnico) |
| **P1** | **MFA** en las cuentas que controlan todo: Cloudflare (registrador + DNS + túnel), Google (Gmail), GitHub (código), Telegram (bloqueo con código), UptimeRobot, Microsoft (Clarity). Guardar códigos de recuperación fuera de la Mac | Cloudflare → My Profile → Authentication; GitHub → Settings → Password and authentication; Telegram → Ajustes → Privacidad → Verificación en dos pasos | Dueño |
| **P1** | **MariaDB solo local + firewall**: en `/opt/homebrew/etc/my.cnf` agregar `[mysqld]` `bind-address = 127.0.0.1`; borrar cuentas anónimas: `DROP USER ''@'localhost'; DROP USER ''@'192.168.1.35';` y `DROP DATABASE IF EXISTS test;` (o `mariadb-secure-installation`); `brew services restart mariadb` en horario sin ventas; activar firewall: Ajustes del Sistema → Red → Firewall → Activar. Verificar: `lsof -nP -iTCP:3306 -sTCP:LISTEN` muestra `127.0.0.1:3306` y la tienda sigue respondiendo | Mac de producción | Técnico + dueño |
| **P1** | **Copia externa cifrada de los respaldos** (y de `.env`, Caddyfile, pool de FPM y plists): p. ej. `rclone` con remoto `crypt` hacia Google Drive o Backblaze B2, o una imagen cifrada en un disco externo que no quede conectado. Añadir al final de `respaldar.sh` y probar restaurar desde la copia externa una vez al mes | `/Users/carlosrivera/taller-local/produccion/respaldar.sh` | Técnico |
| **P1** | **Textos legales**: tras desplegar, volver a pegar Términos y Privacidad completos (producción quedó con 493 caracteres) y completar los `[COMPLETAR]` con el abogado | Admin → Configuración → Textos legales | Dueño |
| **P2** | **SPF/DMARC «nulos»** mientras el dominio no envíe correo: TXT `@` = `v=spf1 -all`; TXT `_dmarc` = `v=DMARC1; p=reject; rua=mailto:<correo del dueño>`; MX `@` = `0 .` (MX nulo). Si después se usa correo con el dominio (Google Workspace, Cloudflare Email Routing), cambiar SPF/DKIM según ese proveedor y bajar DMARC a `p=none` dos semanas para revisar informes antes de volver a `reject` | Cloudflare → riveraautomotriz.com → DNS → Records | Dueño |
| **P2** | **Caddy**: copiar la regla `@subidas_ejecutables` de `docs/produccion/Caddyfile` al real; `caddy validate --config /opt/homebrew/etc/Caddyfile`; `brew services restart caddy`; confirmar que se crea el log de accesos (S19) | `/opt/homebrew/etc/Caddyfile` | Técnico |
| **P2** | **PHP-FPM con usuario propio** (`_taller` sin shell) dueño solo de `taller-produccion` (lectura) y `storage/` + `public/uploads/` (escritura), y `php_admin_value[open_basedir] = /Users/carlosrivera/taller-produccion:/Users/carlosrivera/taller-local/produccion/sesiones:/tmp`. Probar en una ventana de mantenimiento: subir foto, subir comprobante, respaldo | `/opt/homebrew/etc/php/<versión>/php-fpm.d/taller-produccion.conf` | Técnico |
| **P2** | **Usuario de BD para migraciones aparte**: dejar a `taller_prod` solo `SELECT, INSERT, UPDATE, DELETE, LOCK TABLES` y crear `taller_migra` (local, socket) para `ALTER/CREATE`. Hacerlo **después** de aplicar la migración de esta rama | MariaDB | Técnico |
| **P2** | Cloudflare: «Always Use HTTPS» activado, SSL «Full» hacia el túnel, **Rate limiting** (1 regla gratis): `POST` a `/admin/login` y `/mi-pedido` > 10/min por IP → Managed Challenge. **No** poner desafíos en `/checkout`, `/api/carrito` ni `/api/visita` | Cloudflare → SSL/TLS; Security → WAF → Rate limiting rules | Dueño |
| **P2** | Verificar en producción la cookie de sesión `Secure` y HSTS (solo lectura, desde el navegador): DevTools → Application → Cookies → `rivera_sesion` debe tener *Secure* y *HttpOnly*. Mantener HSTS **sin** `includeSubDomains` hasta confirmar que no hay subdominios sin HTTPS | Navegador | Técnico |
| **P3** | Clarity: confirmar en una grabación que el texto de checkout/«Mi pedido» aparece enmascarado; opcional: Settings → Masking → **Strict** | `clarity.microsoft.com` → proyecto | Dueño |
| **P3** | Datáfono del local: confirmar con el banco adquirente que el POS es independiente de la web (la web **no** procesa tarjetas, así que su alcance PCI se limita al datáfono; normalmente SAQ B/B-IP). Nunca anotar números de tarjeta en WhatsApp, correos ni notas de pedidos | Banco / adquirente | Dueño |
| **P3** | Actualizar `sharp` a 0.35.x en la PC, correr `npm run imagenes` y revisar las fotos | Repositorio (PC) | Técnico |
| **P3** | Re-autenticación (pedir la contraseña actual al guardar «Pagos» y Usuarios). Cambia un formulario del panel: requiere visto bueno del dueño | Código (futuro) | Dueño decide |

**Datos o permisos que me faltaron:** acceso al panel de Cloudflare (estado real de SSL, WAF, Access, MFA y propietarios), a Google/GitHub/Telegram (MFA y sesiones), y una grabación de Clarity. Por eso esos puntos quedan como «pendiente de verificar».

---

## 5. Despliegue gradual, verificación y reversión

1. **Antes** (horario de menos ventas, ej. 7 p. m.): confirmar que el respaldo de la noche anterior existe y su `SHA256SUMS` valida; hacer uno manual: `zsh /Users/carlosrivera/taller-local/produccion/respaldar.sh`.
2. **Migración** (no modifica tablas existentes; se puede repetir): `mariadb taller_produccion < database/migraciones/2026-11-28-seguridad.sql`. Verificar: `SHOW TABLES LIKE 'auditoria'` y `LIKE 'comprobantes_huellas'`. (El código también funciona sin ella; solo no registra.)
3. **Código**: en `/Users/carlosrivera/taller-produccion`: `git fetch && git checkout main && git pull` (después del merge del PR). Anotar el commit anterior (`git rev-parse HEAD`) para revertir. PHP-FPM toma el cambio solo (opcache revalida cada 2 s).
4. **Efecto esperado**: todas las sesiones del panel se cierran una vez (huella nueva). Ingresar de nuevo.
5. **Verificar ventas** (con un pedido de prueba real a nombre del dueño, retiro en taller, y cancelarlo al final): tienda → carrito → checkout en el celular → confirmación con instrucciones → «Mi pedido» → subir captura → en el panel aparece «Comprobante por revisar» → **cancelar** (no aprobar) → stock devuelto. Revisar que llegue la alerta de «pedido cancelado» solo si estaba pagado (no debería, porque no se aprobó).
6. **Verificar auditoría y alertas**: Admin → Mi cuenta → cambiar contraseña (es el paso P0) → debe llegar el aviso «Se cambió la contraseña» por Telegram/correo y aparecer `cuenta.clave` en `SELECT accion, usuario_email, fecha FROM auditoria ORDER BY id DESC LIMIT 20;`.
7. **Textos legales**: pegar de nuevo los completos y guardar; abrir `/terminos` y comprobar que termina completo.
8. **Vigilar 48 h**: `storage/logs/php-errores.log` (no deberían aparecer «Auditoría (no se pudo guardar…»), UptimeRobot, pedidos y consultas entrando normalmente.
9. **Revertir** si hay regresión: `git checkout <commit anterior>` en `taller-produccion` (inmediato). Las tablas nuevas pueden quedarse (nada las exige); si se quiere quitar: `DROP TABLE comprobantes_huellas; DROP TABLE auditoria;`. No hay cambios de datos que deshacer.

---

## 6. Monitoreo y respuesta a incidentes

**Qué queda registrado:** ingresos y bloqueos del panel (`auditoria` + `intentos`), cierres de sesión, contraseñas cambiadas, altas/cambios de usuarios y roles, cambios de configuración (pagos enmascarados; secretos solo «cambió»), zonas y tarifas, productos (precio, oferta, stock, visible), comprobantes abiertos, consultas eliminadas, cancelación de pedidos pagados; estados de pedido y aprobaciones en `order_status_log` con usuario. Acceso: solo por la base (no hay pantalla). Retención: auditoría 2 años, intentos 90 días, visitas 400 días. Sin contraseñas ni tokens.

Consulta útil: `SELECT fecha, usuario_email, accion, detalle, ip FROM auditoria WHERE fecha > NOW() - INTERVAL 7 DAY ORDER BY id DESC;`

**Alertas (Telegram y/o Gmail del dueño):**

| Alerta | Qué revisar | Acción |
|---|---|---|
| «Cambiaron los DATOS DE PAGO» | Si fuiste tú. Compara con tu cuenta real | Si no: corrige los datos en Configuración, cambia tu contraseña, revisa Usuarios, avisa a clientes con pedidos `pendiente_pago` por WhatsApp |
| «Nuevo usuario del panel» / cambio de rol / reactivación | Que lo hayas creado tú | Si no: desactívalo, cambia tu contraseña, revisa `auditoria` |
| «Login del panel bloqueado» | Correo intentado e IP | Si se repite: regla de Cloudflare para esa IP/país; activar Cloudflare Access |
| «Se canceló un pedido YA PAGADO» | Motivo y quién | Devolver el dinero; si no fue autorizado, revisar accesos |
| «Se cambió la contraseña de …» | Que haya sido esa persona | Si no: el dueño le pone otra desde Usuarios (se cierran sus sesiones) |
| UptimeRobot caído (ya existe) | Admin → Monitoreo, `brew services list` | Reiniciar caddy/php/cloudflared |

Propuestas futuras (no implementadas): alerta por picos de errores en checkout (contar líneas de `php-errores.log` por hora en la tarea de estado) y por más de N pedidos vencidos al día.

**Procedimientos breves:**
- **Cuenta del panel comprometida:** (1) contener: cambiar contraseña del dueño (cierra todas sus sesiones), desactivar usuarios desconocidos, activar Cloudflare Access; (2) preservar: copiar `auditoria`, `intentos`, `order_status_log` y el log de Caddy antes de tocar nada (`mariadb-dump taller_produccion auditoria intentos order_status_log > incidente-AAAA-MM-DD.sql`); (3) recuperar: revisar Configuración → Pagos, precios y zonas contra el último respaldo; (4) verificar: sin nuevas entradas sospechosas en 72 h.
- **Filtración de credenciales:** rotar en este orden: contraseña del panel → `DB_PASS` (`ALTER USER 'taller_prod'@'127.0.0.1' IDENTIFIED BY …` + `.env` + `brew services restart php`) → `GMAIL_CLAVE_APP` → `TELEGRAM_BOT_TOKEN` (@BotFather → /revoke) → claves de UptimeRobot/Clarity en Configuración. Verificar: tienda responde, Admin → Consultas → probar Telegram y correo.
- **Checkout o datos de pago alterados:** poner la tienda en pausa (Cloudflare → regla que muestre mantenimiento en `/checkout*`), revisar `git status` y `git diff` en `taller-produccion` (debe estar limpio), restaurar Configuración → Pagos, revisar `auditoria`; contactar a quienes pagaron en ese periodo.
- **Pérdida de pedidos:** no reiniciar ni borrar; restaurar el último respaldo en una base aparte con `restaurar.sh <carpeta> taller_restaurado`, comparar `orders` y copiar solo lo faltante; comprobantes desde `comprobantes.tar.gz`.

---

## 7. Respaldos: prueba de restauración (2026-11-28)

- Respaldo probado: `/Users/carlosrivera/taller-respaldos/2026-11-28_144411` (base, fotos, comprobantes).
- `shasum -a 256 -c SHA256SUMS`: los 3 archivos OK.
- Restaurado en una base aislada `taller_restauracion_prueba` (borrada al terminar): **< 1 s**; 16 tablas; conteos idénticos a producción salvo 1 ajuste creado después del respaldo. Fotos (14 archivos) y comprobantes extraídos sin error en una carpeta temporal (borrada).
- Frecuencia: diaria 2:30 a. m.; retención 14 días; permisos 700; **misma máquina** (ver S6). No respalda `.env` ni configuración del servidor.
- RPO actual: hasta 24 h de pedidos. RTO estimado: minutos si la Mac funciona; **sin copia externa, una falla del disco o un robo de la Mac sería pérdida total**.

---

## 8. Decisión de salida a producción

**Recomendación: desplegar esta rama ya** (es de bajo riesgo: no cambia diseño, precios ni el flujo de compra; funciona incluso antes de la migración; 35/35 pruebas de seguridad y el flujo completo sin regresiones), **e inmediatamente después** rotar la contraseña del panel y la clave de Gmail.

La tienda puede **seguir vendiendo** mientras tanto: no hay un bloqueo técnico que obligue a detener ventas. Lo que **sí bloquea considerarla «segura»** son tres cosas, con su evidencia de cierre:

1. **Credenciales expuestas (S1)** → evidencia: nueva contraseña del panel guardada (`cuenta.clave` en `auditoria`) y clave de Gmail vieja borrada en Google (prueba de correo OK con la nueva).
2. **Sin MFA en el panel (S5)** → evidencia: `/admin` pide el código de Cloudflare Access en una ventana privada.
3. **Respaldos solo en la misma Mac (S6) + MariaDB expuesta en la red local (S7)** → evidencia: una restauración exitosa desde la copia externa y `lsof` mostrando `127.0.0.1:3306` con el firewall activo.

Además, los **textos legales completos** deben volver a pegarse tras el despliegue (S2), porque hoy los clientes aceptan unos términos cortados.
