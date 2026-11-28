<?php
/**
 * POST /api/visita — lo llama public/js/visitas.js cuando una página se vio de verdad.
 * Cuerpo: el token firmado de <meta name="visita">. Responde siempre 204 (sin contenido),
 * para no dar pistas a quien intente inflar el contador; en desarrollo dice el motivo en X-Visita.
 */

require_once RAIZ . '/app/modelos/visitas.php';

header_remove('Content-Type');
$resultado = registrar_visita_beacon((string) file_get_contents('php://input', false, null, 0, 1001));
if (config('app.debug')) {
    header('X-Visita: ' . $resultado);
}
http_response_code(204);
