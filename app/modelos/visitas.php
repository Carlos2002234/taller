<?php
/**
 * Visitas a la tienda: registro anónimo y reporte para el dueño.
 *
 * Cómo se cuenta (contador nuevo, ver docs/visitas.md):
 * - Al servir una página pública NO se registra nada: el layout agrega un token firmado
 *   (<meta name="visita">) y js/visitas.js lo envía a POST /api/visita solo cuando la página
 *   se vio de verdad (≈2,5 s visible o a la primera interacción). Robots, escáneres y
 *   herramientas que no ejecutan JavaScript no cuentan.
 * - El endpoint vuelve a filtrar: agentes de robots/herramientas/navegadores automatizados,
 *   peticiones sin Origin/Referer del propio sitio o sin cabeceras de navegador, IPs propias
 *   (Configuración), tráfico local en producción, el panel y los dispositivos marcados con la
 *   cookie técnica "no contar". Máximo de vistas por visitante (por minuto y por día).
 *
 * Privacidad (sin cookies de rastreo ni aviso de cookies):
 * - No se guarda la IP ni nada que identifique a la persona.
 * - "visitante" = hash(sal del día + IP + navegador). La sal cambia cada día y la anterior se
 *   descarta, así que el código no sirve para seguir a alguien de un día a otro.
 * - La cookie "no contar" solo existe en los navegadores del dueño y del equipo (técnica, no rastrea).
 */

declare(strict_types=1);

const VISITAS_DIAS_CONSERVAR = 400;   // poco más de un año, para comparar con el mismo mes anterior

// Cookie técnica que excluye del contador a un navegador del dueño o del equipo (no es de rastreo)
const VISITAS_COOKIE_NO_CONTAR = 'rivera_no_contar';
const VISITAS_COOKIE_DIAS = 400;      // máximo que permiten los navegadores; se renueva en cada inicio de sesión

const VISITAS_TOKEN_HORAS = 12;       // una pestaña abierta más tiempo ya no suma vistas
const VISITAS_MAX_POR_MINUTO = 20;    // por visitante: más rápido que esto no es una persona leyendo
const VISITAS_MAX_POR_DIA = 300;
const VISITAS_REPETIDA_SEGUNDOS = 10; // misma página y visitante en menos de 10 s = se cuenta una vez

// Sitios conocidos de los que llega gente (mismo criterio que public/js/app.js)
const VISITAS_SITIOS_CONOCIDOS = [
    'instagram' => 'instagram', 'facebook' => 'facebook', 'fb.' => 'facebook', 'google' => 'google',
    'tiktok' => 'tiktok', 'whatsapp' => 'whatsapp', 'bing' => 'bing', 'youtube' => 'youtube',
];

// Agentes que no son una persona en un navegador: robots, herramientas, navegadores automatizados,
// vistas previas de enlaces, monitoreo y escáneres.
const VISITAS_AGENTES_ROBOT = '/bot|crawl|spider|slurp|scrap|preview|facebookexternalhit|meta-external|whatsapp|telegram|discord|skype'
    . '|curl|wget|python|httpclient|http-client|go-http|okhttp|java\/|libwww|perl|ruby|php\/|guzzle|axios|node-fetch|undici|aiohttp|httpx|postman|insomnia|httpie'
    . '|headless|phantom|playwright|puppeteer|selenium|webdriver|electron|lighthouse|pagespeed|gtmetrix|pingdom|uptime|statuscake|monitor|check'
    . '|zgrab|masscan|nmap|nuclei|censys|shodan|expanse|netcraft|ahrefs|semrush|mj12|dotbot|petal|yandex|baidu|bytespider|gpt|claude|anthropic|perplexity|cohere'
    . '|cfnetwork|dalvik|okhttp|apache|feed|rss|validator|archive/i';

/**
 * Token firmado que el layout pone en la página para que js/visitas.js la registre al verse.
 * Devuelve '' si esta visita no se va a contar (así ni siquiera se carga el script).
 * El origen (facebook, google, directo…) se decide aquí, con el Referer de la página.
 */
function token_visita(string $ruta): string
{
    try {
        if (visita_excluida()) {
            return '';
        }
        // El seguimiento lleva el número de pedido en la dirección: no se guarda, solo se agrupa
        if (str_starts_with($ruta, 'mi-pedido/')) {
            $ruta = 'mi-pedido/seguimiento';
        }
        $datos = base64url_codificar(json_encode([
            'r' => mb_substr($ruta, 0, 190),
            'o' => origen_de_la_visita(),
            't' => time(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $datos . '.' . firma_visita($datos);
    } catch (Throwable $e) {
        error_log('No se pudo preparar el token de visita: ' . $e->getMessage());
        return '';
    }
}

/**
 * Registra la vista que envía js/visitas.js (POST /api/visita con el token en el cuerpo).
 * Devuelve 'contada' o el motivo por el que se ignoró (solo se muestra en desarrollo).
 * Nunca lanza errores.
 */
function registrar_visita_beacon(string $token): string
{
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return 'metodo';
        }
        if ($motivo = visita_peticion_sospechosa()) {
            return $motivo;
        }
        if (visita_excluida()) {
            return 'excluida';
        }

        // Token: firma válida y reciente
        [$datos, $firma] = array_pad(explode('.', trim($token), 2), 2, '');
        if ($datos === '' || strlen($token) > 1000 || !hash_equals(firma_visita($datos), $firma)) {
            return 'firma';
        }
        $carga = json_decode((string) base64url_decodificar($datos), true);
        $edad = time() - (int) ($carga['t'] ?? 0);
        if (!is_array($carga) || !is_string($carga['r'] ?? null) || $edad < 0 || $edad > VISITAS_TOKEN_HORAS * 3600) {
            return 'vencido';
        }
        $ruta = $carga['r'];
        $origen = is_string($carga['o'] ?? null) ? mb_substr($carga['o'], 0, 40) : null;

        $agente = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $visitante = substr(hash('sha256', sal_visitas_del_dia() . '|' . ip_visitante() . '|' . $agente), 0, 16);

        // Límite por visitante y vistas repetidas (doble envío, recargas seguidas)
        $stmt = db()->prepare(
            'SELECT COUNT(*) AS dia,
                    COALESCE(SUM(creado_en > NOW() - INTERVAL 1 MINUTE), 0) AS minuto,
                    COALESCE(SUM(ruta = ? AND creado_en > NOW() - INTERVAL ? SECOND), 0) AS repetida
               FROM visitas WHERE fecha = CURDATE() AND visitante = ?'
        );
        $stmt->execute([$ruta, VISITAS_REPETIDA_SEGUNDOS, $visitante]);
        $previas = $stmt->fetch();
        if ((int) $previas['repetida'] > 0) {
            return 'repetida';
        }
        if ((int) $previas['minuto'] >= VISITAS_MAX_POR_MINUTO || (int) $previas['dia'] >= VISITAS_MAX_POR_DIA) {
            return 'limite';
        }

        db()->prepare('INSERT INTO visitas (fecha, ruta, visitante, entrada, origen, dispositivo) VALUES (CURDATE(), ?, ?, ?, ?, ?)')
            ->execute([$ruta, $visitante, $origen !== null ? 1 : 0, $origen, tipo_dispositivo($agente)]);

        // La fecha de corte del contador nuevo se fija sola con la primera vista registrada
        if (ajuste('visitas_desde') === '') {
            db()->prepare("INSERT INTO settings (clave, valor) VALUES ('visitas_desde', ?) ON DUPLICATE KEY UPDATE valor = IF(valor = '', VALUES(valor), valor)")
                ->execute([date('Y-m-d')]);
        }

        // Limpieza ocasional de visitas viejas (≈ 1 de cada 500 visitas), sin necesidad de otra tarea programada
        if (random_int(1, 500) === 1) {
            db()->prepare('DELETE FROM visitas WHERE fecha < (CURDATE() - INTERVAL ? DAY)')->execute([VISITAS_DIAS_CONSERVAR]);
        }
        return 'contada';
    } catch (Throwable $e) {
        error_log('No se pudo registrar la visita: ' . $e->getMessage());
        return 'error';
    }
}

/**
 * Motivos para no contar esta petición, válidos tanto al servir la página como en el beacon:
 * robots, panel abierto, dispositivo marcado "no contar", IP propia o tráfico local en producción.
 */
function visita_excluida(): bool
{
    if (visita_es_robot() || visita_no_contar() || visita_de_admin()) {
        return true;
    }
    $ip = ip_visitante();
    if (ip_es_local($ip) && config('app.entorno') === 'produccion') {
        return true;   // la propia Mac (pruebas, monitoreo); en local sí se cuenta para poder probar
    }
    foreach (visitas_ips_excluidas() as $rango) {
        if (ip_en_rango($ip, $rango)) {
            return true;
        }
    }
    return false;
}

/**
 * Revisa que el beacon venga de una página del propio sitio abierta en un navegador.
 * Devuelve el motivo del rechazo o null si está bien.
 */
function visita_peticion_sospechosa(): ?string
{
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $propio = strtolower((string) parse_url(config('app.url', ''), PHP_URL_HOST));
    $esPropio = fn (string $u): bool => ($h = strtolower((string) parse_url($u, PHP_URL_HOST))) !== '' && ($h === $host || $h === $propio);

    if (!$esPropio($_SERVER['HTTP_ORIGIN'] ?? '')) {
        return 'origin';
    }
    if (!$esPropio($_SERVER['HTTP_REFERER'] ?? '')) {
        return 'referer';
    }
    $sitio = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
    if ($sitio !== null && $sitio !== 'same-origin') {
        return 'sec-fetch';
    }
    // Cabeceras que todo navegador envía y muchas herramientas no
    $agente = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if (($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '') === '' || !preg_match('#^Mozilla/5\.0 \(#', $agente)
        || !preg_match('/Chrome\/|Safari\/|Firefox\/|Edg\//', $agente)) {
        return 'navegador';
    }
    // Chrome, Edge, Brave, Samsung… dicen su versión real en Sec-CH-UA ("Chromium";v="131"). Si no coincide con la
    // del User-Agent, el agente es falso (típico de robots con Chrome sin ventana que se hacen pasar por un navegador)
    $marcas = $_SERVER['HTTP_SEC_CH_UA'] ?? '';
    if (stripos($marcas, 'headless') !== false) {
        return 'headless';
    }
    if (preg_match('/"Chromium";\s*v="(\d+)"/', $marcas, $ch) && preg_match('#Chrome/(\d+)#', $agente, $ua) && $ch[1] !== $ua[1]) {
        return 'agente-falso';
    }
    return null;
}

function visita_es_robot(): bool
{
    $agente = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return strlen($agente) < 30 || strlen($agente) > 512 || (bool) preg_match(VISITAS_AGENTES_ROBOT, $agente);
}

/**
 * true si quien visita tiene sesión en el panel (el dueño o un empleado revisando la tienda).
 * Solo se abre la sesión si el navegador ya trae la cookie, para no crear sesiones a cada visitante.
 */
function visita_de_admin(): bool
{
    if (!isset($_COOKIE[config('sesion.nombre')])) {
        return false;
    }
    iniciar_sesion();
    return !empty($_SESSION['admin_id']);
}

// ---------------------------------------------------------------------
// Dispositivos del dueño y del equipo ("no contar")
// ---------------------------------------------------------------------

function visita_no_contar(): bool
{
    return ($_COOKIE[VISITAS_COOKIE_NO_CONTAR] ?? '') === '1';
}

/**
 * Marca (o desmarca) este navegador para que sus visitas no se cuenten nunca, con o sin sesión.
 * Se pone sola al iniciar sesión en el panel y se puede quitar en Admin → Visitas.
 */
function marcar_no_contar(bool $marcar = true): void
{
    setcookie(VISITAS_COOKIE_NO_CONTAR, $marcar ? '1' : '', [
        'expires'  => $marcar ? time() + VISITAS_COOKIE_DIAS * 86400 : time() - 3600,
        'path'     => '/',
        'secure'   => es_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if ($marcar) {
        $_COOKIE[VISITAS_COOKIE_NO_CONTAR] = '1';
    } else {
        unset($_COOKIE[VISITAS_COOKIE_NO_CONTAR]);
    }
}

/**
 * Firma del enlace para marcar "no contar" un navegador sin iniciar sesión
 * (ej. el navegador interno de Instagram o Facebook en el celular del dueño).
 */
function firma_enlace_no_contar(): string
{
    return substr(hash_hmac('sha256', 'no-contar', clave_visitas()), 0, 32);
}

// ---------------------------------------------------------------------
// IPs
// ---------------------------------------------------------------------

/**
 * IP real del visitante. Detrás de Cloudflare Tunnel todo llega desde 127.0.0.1 y la IP real viene
 * en CF-Connecting-IP: solo se cree esa cabecera si la petición llegó desde la propia máquina.
 */
function ip_visitante(): string
{
    $remota = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $cloudflare = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($cloudflare !== '' && ip_es_local($remota) && filter_var($cloudflare, FILTER_VALIDATE_IP)) {
        return $cloudflare;
    }
    return $remota;
}

function ip_es_local(string $ip): bool
{
    return $ip === '' || $ip === '::1' || str_starts_with($ip, '127.') || str_starts_with($ip, '::ffff:127.');
}

/**
 * IPs propias que no se cuentan (Configuración → Estadísticas de visitas): una por línea o
 * separadas por comas; se aceptan rangos tipo 201.1.2.0/24 o 2800:860:1:2::/64.
 */
function visitas_ips_excluidas(): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', ajuste('visitas_ips_excluidas')))));
}

function ip_en_rango(string $ip, string $rango): bool
{
    [$red, $bits] = array_pad(explode('/', $rango, 2), 2, null);
    $ipBin = @inet_pton($ip);
    $redBin = @inet_pton($red);
    if ($ipBin === false || $redBin === false || strlen($ipBin) !== strlen($redBin)) {
        return false;
    }
    $bits = $bits === null ? strlen($ipBin) * 8 : (int) $bits;
    $bytes = intdiv($bits, 8);
    if (substr($ipBin, 0, $bytes) !== substr($redBin, 0, $bytes)) {
        return false;
    }
    $resto = $bits % 8;
    if ($resto === 0) {
        return true;
    }
    $mascara = (0xFF << (8 - $resto)) & 0xFF;
    return (ord($ipBin[$bytes]) & $mascara) === (ord($redBin[$bytes]) & $mascara);
}

// ---------------------------------------------------------------------
// Firma
// ---------------------------------------------------------------------

/**
 * Clave secreta para firmar los tokens (settings.visitas_clave; se crea sola la primera vez).
 */
function clave_visitas(): string
{
    static $clave = null;
    if ($clave !== null) {
        return $clave;
    }
    $clave = ajuste('visitas_clave');
    if (strlen($clave) < 32) {
        $clave = bin2hex(random_bytes(32));
        // Si dos visitas llegan a la vez, gana la primera clave guardada y ambas usan esa
        db()->prepare("INSERT INTO settings (clave, valor) VALUES ('visitas_clave', ?)
                       ON DUPLICATE KEY UPDATE valor = IF(CHAR_LENGTH(valor) < 32, VALUES(valor), valor)")
            ->execute([$clave]);
        $stmt = db()->prepare("SELECT valor FROM settings WHERE clave = 'visitas_clave'");
        $stmt->execute();
        $clave = (string) $stmt->fetchColumn();
    }
    return $clave;
}

function firma_visita(string $datos): string
{
    return base64url_codificar(substr(hash_hmac('sha256', $datos, clave_visitas(), true), 0, 18));
}

function base64url_codificar(string $texto): string
{
    return rtrim(strtr(base64_encode($texto), '+/', '-_'), '=');
}

function base64url_decodificar(string $texto): string|false
{
    return base64_decode(strtr($texto, '-_', '+/'), true);
}

/**
 * Fecha desde la que rige el contador nuevo (settings.visitas_desde, AAAA-MM-DD) o '' si aún no hay.
 */
function visitas_desde(): string
{
    $fecha = ajuste('visitas_desde');
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) ? $fecha : '';
}

/**
 * Sal secreta del día. Se guarda en settings como "AAAA-MM-DD|aleatorio" y se reemplaza al cambiar de día.
 */
function sal_visitas_del_dia(): string
{
    $hoy = date('Y-m-d');
    $guardada = ajuste('visitas_sal');
    if (str_starts_with($guardada, $hoy . '|')) {
        return $guardada;
    }
    $nueva = $hoy . '|' . bin2hex(random_bytes(16));
    db()->prepare('INSERT INTO settings (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')
        ->execute(['visitas_sal', $nueva]);
    return $nueva;
}

/**
 * Si la persona llega desde fuera del sitio, de dónde viene (facebook, google, directo…).
 * Si está navegando dentro del sitio, devuelve null (no es una "entrada").
 */
function origen_de_la_visita(): ?string
{
    $utm = is_string($_GET['utm_source'] ?? null) ? strtolower(trim($_GET['utm_source'])) : '';
    if ($utm !== '') {
        return mb_substr(preg_replace('/[^a-z0-9_.-]/', '', $utm), 0, 40) ?: 'otro';
    }
    if (isset($_GET['fbclid'])) {
        return 'facebook';
    }
    if (isset($_GET['gclid'])) {
        return 'google';
    }

    $referencia = strtolower((string) parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_HOST));
    $propio = strtolower((string) parse_url(config('app.url', ''), PHP_URL_HOST));
    if ($referencia === '') {
        return 'directo';
    }
    if ($referencia === $propio || $referencia === strtolower($_SERVER['HTTP_HOST'] ?? '')) {
        return null;
    }
    foreach (VISITAS_SITIOS_CONOCIDOS as $clave => $origen) {
        if (str_contains($referencia, $clave)) {
            return $origen;
        }
    }
    return 'otro';
}

function tipo_dispositivo(string $agente): string
{
    if (preg_match('/ipad|tablet|kindle|silk|(android(?!.*mobile))/i', $agente)) {
        return 'tablet';
    }
    return preg_match('/mobi|iphone|ipod|android|opera mini|iemobile/i', $agente) ? 'celular' : 'computadora';
}

// ---------------------------------------------------------------------
// Reporte
// ---------------------------------------------------------------------

/**
 * Todas las consultas del reporte reciben el mes y, opcional, la fecha de corte del contador nuevo
 * ($desde, ver visitas_desde()): con ella no se mezclan los días contados con el sistema viejo.
 *
 * Totales del mes: visitas (páginas vistas), visitantes (únicos por día, sumados) y entradas.
 */
function visitas_resumen(string $inicioMes, string $desde = ''): array
{
    $inicio = max($inicioMes, $desde);
    $stmt = db()->prepare(
        "SELECT COUNT(*) AS paginas,
                COUNT(DISTINCT fecha, visitante) AS visitantes,
                COALESCE(SUM(entrada), 0) AS entradas,
                COUNT(DISTINCT CASE WHEN dispositivo = 'celular' THEN CONCAT(fecha, visitante) END) AS celular
           FROM visitas
          WHERE fecha >= ? AND fecha < (? + INTERVAL 1 MONTH)"
    );
    $stmt->execute([$inicio, $inicioMes]);
    $r = $stmt->fetch();
    return array_map('intval', $r);
}

/**
 * Visitantes y páginas vistas por cada día del mes (incluye los días en cero).
 */
function visitas_por_dia(string $inicioMes, string $desde = ''): array
{
    $inicio = max($inicioMes, $desde);
    $stmt = db()->prepare(
        'SELECT fecha, COUNT(DISTINCT visitante) AS visitantes, COUNT(*) AS paginas
           FROM visitas
          WHERE fecha >= ? AND fecha < (? + INTERVAL 1 MONTH)
          GROUP BY fecha'
    );
    $stmt->execute([$inicio, $inicioMes]);
    $porFecha = [];
    foreach ($stmt as $f) {
        $porFecha[$f['fecha']] = ['visitantes' => (int) $f['visitantes'], 'paginas' => (int) $f['paginas']];
    }

    $dias = [];
    $ultimo = min(strtotime('today'), strtotime($inicioMes . ' +1 month -1 day'));
    for ($t = strtotime($inicio); $t <= $ultimo; $t = strtotime('+1 day', $t)) {
        $fecha = date('Y-m-d', $t);
        $dias[$fecha] = $porFecha[$fecha] ?? ['visitantes' => 0, 'paginas' => 0];
    }
    return $dias;
}

/**
 * Personas que llegaron desde cada origen (entradas), ordenado de mayor a menor.
 */
function visitas_por_origen(string $inicioMes, string $desde = ''): array
{
    $inicio = max($inicioMes, $desde);
    $stmt = db()->prepare(
        'SELECT origen, COUNT(*) AS entradas
           FROM visitas
          WHERE entrada = 1 AND fecha >= ? AND fecha < (? + INTERVAL 1 MONTH)
          GROUP BY origen
          ORDER BY entradas DESC'
    );
    $stmt->execute([$inicio, $inicioMes]);
    return $stmt->fetchAll();
}

/**
 * Páginas más vistas (sin contar las de productos, que van en su propia lista).
 */
function visitas_paginas_top(string $inicioMes, string $desde = '', int $limite = 8): array
{
    $inicio = max($inicioMes, $desde);
    $stmt = db()->prepare(
        "SELECT ruta, COUNT(*) AS vistas
           FROM visitas
          WHERE fecha >= ? AND fecha < (? + INTERVAL 1 MONTH) AND ruta NOT LIKE 'producto/%'
          GROUP BY ruta
          ORDER BY vistas DESC
          LIMIT " . $limite
    );
    $stmt->execute([$inicio, $inicioMes]);
    return $stmt->fetchAll();
}

/**
 * Productos más vistos, con su nombre actual (si el producto se borró, se muestra la dirección).
 */
function visitas_productos_top(string $inicioMes, string $desde = '', int $limite = 8): array
{
    $inicio = max($inicioMes, $desde);
    $stmt = db()->prepare(
        "SELECT v.ruta, COUNT(*) AS vistas, p.nombre
           FROM visitas v
           LEFT JOIN products p ON p.slug = SUBSTRING(v.ruta, 10)
          WHERE v.fecha >= ? AND v.fecha < (? + INTERVAL 1 MONTH) AND v.ruta LIKE 'producto/%'
          GROUP BY v.ruta, p.nombre
          ORDER BY vistas DESC
          LIMIT " . $limite
    );
    $stmt->execute([$inicio, $inicioMes]);
    return $stmt->fetchAll();
}

/**
 * Pedidos creados en el mes (para la tasa "visitantes que hicieron un pedido").
 */
function pedidos_creados_mes(string $inicioMes, string $desde = ''): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM orders WHERE creado_en >= ? AND creado_en < (? + INTERVAL 1 MONTH)');
    $stmt->execute([max($inicioMes, $desde), $inicioMes]);
    return (int) $stmt->fetchColumn();
}

/**
 * Nombre legible de una página del sitio.
 */
function nombre_pagina_visita(string $ruta): string
{
    $nombres = [
        '' => 'Inicio', 'tienda' => 'Tienda', 'servicios' => 'Servicios', 'contacto' => 'Contacto',
        'carrito' => 'Carrito', 'checkout' => 'Confirmar pedido', 'pedido-confirmado' => 'Pedido confirmado',
        'mi-pedido' => 'Mi pedido (búsqueda)', 'terminos' => 'Términos', 'privacidad' => 'Privacidad',
        'ubicacion' => 'Ubicación', 'preguntas-frecuentes' => 'Preguntas frecuentes',
    ];
    if (isset($nombres[$ruta])) {
        return $nombres[$ruta];
    }
    if ($ruta === 'mi-pedido/seguimiento') {
        return 'Seguimiento de un pedido';
    }
    return '/' . $ruta;
}
