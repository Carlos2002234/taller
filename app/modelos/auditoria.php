<?php
/**
 * Auditoría del panel: registra QUIÉN hizo QUÉ y CUÁNDO en las acciones sensibles,
 * y avisa al dueño (Telegram / correo, si están configurados) de las críticas.
 *
 *   registrar_auditoria('config.pagos', ['campos' => [...]]);
 *   alertar_seguridad('Cambiaron los datos de pago', ['SINPE: ****6760 → ****1234']);
 *
 * Reglas:
 * - NUNCA se guardan contraseñas, tokens ni claves: solo que "cambiaron".
 * - Cuentas (SINPE, IBAN, cédula) se guardan enmascaradas (últimos 4).
 * - Si la tabla `auditoria` todavía no existe (migración sin aplicar) o la base falla,
 *   la acción del usuario NO se detiene: el evento va al log de PHP.
 */

declare(strict_types=1);

const AUDITORIA_DIAS_CONSERVAR = 730;   // 2 años
const INTENTOS_DIAS_CONSERVAR = 90;

/**
 * Guarda un evento. $usuario = fila de users (por defecto, quien tiene sesión en el panel).
 */
function registrar_auditoria(string $accion, array $detalle = [], ?array $usuario = null): void
{
    $usuario ??= usuario_en_sesion_para_auditoria();
    $json = $detalle ? json_encode($detalle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : null;

    try {
        db()->prepare('INSERT INTO auditoria (usuario_id, usuario_email, accion, detalle, ip) VALUES (?, ?, ?, ?, ?)')
            ->execute([
                isset($usuario['id']) ? (int) $usuario['id'] : null,
                isset($usuario['email']) ? mb_substr((string) $usuario['email'], 0, 150) : null,
                mb_substr($accion, 0, 60),
                $json !== null ? mb_substr($json, 0, 60000) : null,
                mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
            ]);
    } catch (Throwable $e) {
        // Sin la tabla (o con la base caída) el evento queda al menos en el log, sin secretos
        error_log('Auditoría (no se pudo guardar en la base): ' . $accion . ' ' . ($json ?? '')
            . ' usuario=' . ($usuario['id'] ?? '-') . ' — ' . $e->getMessage());
    }
}

/**
 * Cuántos eventos de esta acción hubo en los últimos $minutos (0 si la tabla no existe).
 */
function auditoria_eventos_recientes(string $accion, int $minutos): int
{
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM auditoria WHERE accion = ? AND fecha > (NOW() - INTERVAL ? MINUTE)');
        $stmt->execute([$accion, $minutos]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Usuario del panel con sesión, sin renovar ni cerrar nada (para no cambiar el flujo de la página).
 */
function usuario_en_sesion_para_auditoria(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['admin_id'])) {
        return null;
    }
    return usuario_por_id((int) $_SESSION['admin_id']);
}

/**
 * "CR05015202001026284066" → "****4066". Vacío → "(vacío)".
 */
function enmascarar(string $valor): string
{
    $valor = trim($valor);
    if ($valor === '' || strtoupper($valor) === 'PENDIENTE') {
        return '(vacío)';
    }
    $limpio = preg_replace('/[\s-]/', '', $valor);
    return mb_strlen($limpio) <= 4 ? '****' : '****' . mb_substr($limpio, -4);
}

/**
 * Aviso inmediato al dueño por los canales configurados (Telegram y/o correo).
 * Nunca detiene la acción: si falla, queda en el log.
 * $lineas: textos SIN datos completos de cuentas ni secretos.
 */
function alertar_seguridad(string $titulo, array $lineas = []): void
{
    require_once RAIZ . '/app/servicios/notificaciones.php';

    $usuario = usuario_en_sesion_para_auditoria();
    $quien = $usuario ? $usuario['nombre'] . ' (' . $usuario['email'] . ')' : 'sistema';
    $cuando = fecha_hora_cr();
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

    try {
        if (telegram_configurado()) {
            $e = fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $texto = '🛡️ <b>' . $e($titulo) . '</b>' . "\n\n"
                . implode("\n", array_map(fn ($l) => '• ' . $e((string) $l), $lineas))
                . ($lineas ? "\n\n" : '')
                . '<i>' . $e("Por: {$quien} · {$cuando}" . ($ip !== '' ? " · IP {$ip}" : '')) . '</i>' . "\n"
                . $e('¿No fuiste tú? Cambia tu contraseña y revisa Admin → Usuarios y Configuración.');
            enviar_telegram($texto);
        }
        if (correo_configurado()) {
            $textoPlano = $titulo . "\n\n" . implode("\n", array_map(fn ($l) => '- ' . $l, $lineas))
                . "\n\nPor: {$quien}\nFecha: {$cuando} (hora de Costa Rica)" . ($ip !== '' ? "\nIP: {$ip}" : '')
                . "\n\n¿No fuiste tú? Cambia tu contraseña y revisa Admin → Usuarios y Configuración.\n";
            $html = '<pre style="font-family:system-ui,sans-serif;white-space:pre-wrap">'
                . htmlspecialchars($textoPlano, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
            enviar_correo('[Seguridad] ' . limpiar_cabecera($titulo) . ' — ' . dominio_sitio(), $html, $textoPlano);
        }
    } catch (Throwable $e) {
        error_log('Alerta de seguridad no enviada: ' . $titulo . ' — ' . $e->getMessage());
    }
}

/**
 * Borra auditoría e intentos viejos (retención). Lo llama la tarea de cada hora.
 */
function limpiar_registros_viejos(): void
{
    try {
        db()->prepare('DELETE FROM auditoria WHERE fecha < (NOW() - INTERVAL ? DAY)')->execute([AUDITORIA_DIAS_CONSERVAR]);
    } catch (Throwable $e) {
        // Tabla sin crear todavía: nada que limpiar
    }
    try {
        db()->prepare('DELETE FROM intentos WHERE fecha < (NOW() - INTERVAL ? DAY)')->execute([INTENTOS_DIAS_CONSERVAR]);
    } catch (Throwable $e) {
        error_log('No se pudieron limpiar los intentos viejos: ' . $e->getMessage());
    }
}
