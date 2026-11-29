<?php
/**
 * Configuración editable desde el admin (tabla settings) y zonas de envío. Solo el dueño.
 */

declare(strict_types=1);

/**
 * Campos editables agrupados por sección: clave => [etiqueta, tipo, ayuda]
 * tipo: texto | telefono | iban | url | entero | prefijo | correo | largo | horario | secreto | fecha | ips
 * secreto: clave de un servicio externo; nunca se muestra (solo sus últimos 4 caracteres) y vacío = no cambiar.
 */
const CONFIGURACION_CAMPOS = [
    'Pagos' => [
        'sinpe_numero'   => ['Número de SINPE Móvil', 'telefono', ''],
        'sinpe_titular'  => ['Titular del SINPE', 'texto', 'Nombre que ve el cliente al hacer el SINPE.'],
        'banco_nombre'   => ['Banco', 'texto', 'Ej. Banco Nacional, BCR, BAC…'],
        'banco_iban'     => ['Cuenta IBAN', 'iban', 'Formato CR + 20 números. Déjalo vacío para no ofrecer transferencia.'],
        'banco_titular'  => ['Titular de la cuenta', 'texto', ''],
        'banco_cedula'   => ['Cédula del titular', 'texto', 'Física o jurídica.'],
    ],
    'Contacto' => [
        'telefono'       => ['Teléfono', 'telefono', ''],
        'whatsapp'       => ['WhatsApp', 'telefono', 'Número al que escriben los clientes desde la web.'],
        'correo_avisos'  => ['Correo del negocio', 'correo', 'Opcional.'],
        'direccion'      => ['Dirección', 'largo', ''],
        'mapa_url'       => ['Enlace de Google Maps', 'url', 'En Google Maps: Compartir → Copiar enlace.'],
        'waze_url'       => ['Enlace de Waze', 'url', 'En Waze: Compartir ubicación → Copiar enlace. Vacío = no se muestra el botón.'],
        'horario_semana' => ['Horario por día', 'horario', 'Una línea por día o rango, ej. «Lunes a sábado: 8:00-17:00» y «Domingo: cerrado» (formato 24 h). Se usa en toda la web y en Google; vacío = lunes a sábado de 8:00 a 17:00.'],
    ],
    'Pedidos y envíos' => [
        'prefijo_pedido'          => ['Prefijo del número de pedido', 'prefijo', 'Letras al inicio del número (ej. RGA → RGA-2026-0001).'],
        'horas_expiracion_pedido' => ['Horas para pagar', 'entero', 'Si no paga en este plazo, el pedido se cancela solo.'],
        'envio_plazo'             => ['Plazo de entrega', 'texto', 'Ej. 48 horas.'],
    ],
    'Banner de inicio' => [
        'banner_etiqueta'    => ['Texto pequeño (rojo)', 'texto', ''],
        'banner_titulo'      => ['Título (blanco)', 'texto', ''],
        'banner_titulo_rojo' => ['Título (segunda línea, roja)', 'texto', ''],
        'banner_texto'       => ['Descripción', 'largo', ''],
    ],
    'Redes sociales' => [
        'facebook_url'  => ['Facebook', 'url', 'Enlace completo. Vacío = no se muestra.'],
        'instagram_url' => ['Instagram', 'url', ''],
        'tiktok_url'    => ['TikTok', 'url', ''],
    ],
    'Monitoreo' => [
        'uptimerobot_api_key' => ['Clave de UptimeRobot (solo lectura)', 'secreto', 'UptimeRobot → Integrations & API → Read-only API key (empieza con «ur»). Se usa en Admin → Monitoreo.'],
        'clarity_api_token'   => ['Token de Microsoft Clarity (Data Export)', 'secreto', 'Clarity → Settings → Data Export → Generate new API token. Muestra sesiones y personas de los últimos 3 días en Monitoreo.'],
    ],
    'Estadísticas de visitas' => [
        'visitas_desde'         => ['Contar visitas desde', 'fecha', 'Fecha en que empezó el contador nuevo (solo personas reales). Admin → Visitas muestra desde aquí. Vacío = se fija sola con la primera visita.'],
        'visitas_ips_excluidas' => ['IPs que no se cuentan', 'ips', 'Opcional: la IP del taller o de tu casa, una por línea (también rangos, ej. 201.1.2.0/24). Lo normal es marcar tus dispositivos en Admin → Visitas.'],
    ],
    'Textos legales' => [
        'terminos_texto'   => ['Términos y condiciones', 'legal', ''],
        'privacidad_texto' => ['Política de privacidad', 'legal', ''],
    ],
];

// Ayuda que se muestra junto a los textos legales
const TEXTOS_LEGALES_AYUDA = 'Formato: "## " al inicio de una línea crea un título; "- " crea una viñeta; deja una línea vacía entre párrafos. '
    . 'Puedes usar {negocio}, {telefono}, {direccion}, {horario}, {horas_pago} y {envio_plazo}: se reemplazan solos con tus datos. '
    . 'Reemplaza todo lo que dice [COMPLETAR …] antes de publicar y pide a un abogado que revise el texto.';

/**
 * Valida y normaliza un valor según su tipo. Devuelve [valor, error|null].
 */
function configuracion_validar(string $tipo, string $valor, string $etiqueta): array
{
    $valor = trim($valor);
    if ($valor === '') {
        return in_array($tipo, ['telefono', 'entero', 'prefijo'], true)
            ? ['', "«{$etiqueta}» es obligatorio."]
            : ['', null];
    }

    return match ($tipo) {
        'telefono' => ($t = normalizar_telefono($valor)) ? [$t, null] : [$valor, "«{$etiqueta}» debe ser un teléfono de 8 dígitos."],
        'iban'     => preg_match('/^CR\d{20}$/', $iban = strtoupper(preg_replace('/\s/', '', $valor)))
                        ? [trim(chunk_split($iban, 4, ' ')), null]
                        : [$valor, '«Cuenta IBAN» debe tener el formato CR seguido de 20 números.'],
        'url'      => filter_var($valor, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $valor)
                        ? [$valor, null] : [$valor, "«{$etiqueta}» debe ser un enlace completo (https://…)."],
        'correo'   => filter_var($valor, FILTER_VALIDATE_EMAIL) ? [$valor, null] : [$valor, "«{$etiqueta}» no es un correo válido."],
        'entero'   => preg_match('/^\d{1,3}$/', $valor) && (int) $valor >= 1 && (int) $valor <= 168
                        ? [$valor, null] : [$valor, "«{$etiqueta}» debe ser un número entre 1 y 168."],
        'prefijo'  => preg_match('/^[A-Z0-9]{2,5}$/', $p = strtoupper($valor)) ? [$p, null] : [$valor, "«{$etiqueta}» debe tener de 2 a 5 letras o números."],
        'legal'    => [mb_substr(str_replace("\r\n", "\n", $valor), 0, 20000), null],
        'secreto'  => !preg_match('/^[A-Za-z0-9._\-]{10,4000}$/', $valor)
                        ? ['', "«{$etiqueta}» no parece una clave válida (sin espacios, solo letras, números, puntos y guiones)."]
                        : (str_contains($etiqueta, 'UptimeRobot') && !str_starts_with($valor, 'ur')
                            ? ['', '«' . $etiqueta . '»: usa la clave de SOLO LECTURA (empieza con «ur»), nunca la principal.']
                            : [$valor, null]),
        'horario'  => horario_parsear($valor) !== null
                        ? [mb_substr(str_replace("\r\n", "\n", $valor), 0, 500), null]
                        : [$valor, "«{$etiqueta}» no se entiende. Usa una línea por día, ej. «Lunes a sábado: 8:00-17:00» y «Domingo: cerrado»."],
        'fecha'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && strtotime($valor) !== false
                        ? [$valor, null] : [$valor, "«{$etiqueta}» debe ser una fecha válida."],
        'ips'      => configuracion_validar_ips($valor, $etiqueta),
        default    => [mb_substr($valor, 0, $tipo === 'largo' ? 500 : 150), null],
    };
}

/**
 * Lista de IPs o rangos (CIDR), una por línea. Devuelve [valor normalizado, error|null].
 */
function configuracion_validar_ips(string $valor, string $etiqueta): array
{
    $lineas = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $valor))));
    foreach ($lineas as $linea) {
        [$ip, $bits] = array_pad(explode('/', $linea, 2), 2, null);
        $maximo = str_contains($ip, ':') ? 128 : 32;
        if (!filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (!ctype_digit($bits) || (int) $bits > $maximo))) {
            return [$valor, "«{$etiqueta}»: «{$linea}» no es una IP válida."];
        }
    }
    return [implode("\n", array_slice($lineas, 0, 50)), null];
}

function configuracion_guardar(array $valores): void
{
    $stmt = db()->prepare('INSERT INTO settings (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)');
    foreach ($valores as $clave => $valor) {
        $stmt->execute([$clave, $valor]);
    }
}

function zonas_admin_listar(): array
{
    return db()->query('SELECT * FROM shipping_zones ORDER BY orden, nombre')->fetchAll();
}

function zona_guardar(?int $id, string $nombre, ?string $descripcion, int $tarifa, int $orden, bool $activa): void
{
    if ($id === null) {
        db()->prepare('INSERT INTO shipping_zones (nombre, descripcion, tarifa, orden, activa) VALUES (?, ?, ?, ?, ?)')
            ->execute([$nombre, $descripcion, $tarifa, $orden, $activa ? 1 : 0]);
        return;
    }
    db()->prepare('UPDATE shipping_zones SET nombre = ?, descripcion = ?, tarifa = ?, orden = ?, activa = ? WHERE id = ?')
        ->execute([$nombre, $descripcion, $tarifa, $orden, $activa ? 1 : 0, $id]);
}

/**
 * Los pedidos guardan el nombre de la zona, así que borrarla no afecta pedidos anteriores.
 */
function zona_borrar(int $id): void
{
    db()->prepare('DELETE FROM shipping_zones WHERE id = ?')->execute([$id]);
}

/**
 * Registra qué ajustes cambiaron (antes de guardarlos) y avisa al dueño si cambiaron los datos de pago.
 * - Pagos: SINPE, IBAN y cédula enmascarados (últimos 4); titulares y banco tal cual.
 * - Secretos: solo "cambió", nunca el valor.
 * - Textos largos (legales, banner): solo el nombre del campo.
 */
function auditar_configuracion(array $nuevos): void
{
    $enmascarar = ['sinpe_numero', 'banco_iban', 'banco_cedula'];
    $cambios = [];
    $lineasPago = [];
    foreach (CONFIGURACION_CAMPOS as $seccion => $campos) {
        foreach ($campos as $clave => [$etiqueta, $tipo]) {
            if (!array_key_exists($clave, $nuevos)) {
                continue;
            }
            $antes = (string) ajuste($clave);
            $despues = (string) $nuevos[$clave];
            $normal = fn (string $v): string => strtoupper(trim($v)) === 'PENDIENTE' ? '' : trim($v);
            if ($normal($antes) === $normal($despues)) {
                continue;
            }
            if ($tipo === 'secreto') {
                $cambios[$clave] = 'cambió';
            } elseif (in_array($clave, $enmascarar, true)) {
                $cambios[$clave] = [enmascarar($antes), enmascarar($despues)];
            } elseif (in_array($tipo, ['largo', 'legal', 'horario'], true)) {
                $cambios[$clave] = 'cambió';
            } else {
                $cambios[$clave] = [mb_substr($antes, 0, 200), mb_substr($despues, 0, 200)];
            }
            if ($seccion === 'Pagos') {
                $valor = $cambios[$clave];
                $lineasPago[] = $etiqueta . ': ' . (is_array($valor) ? ($valor[0] ?: '(vacío)') . ' → ' . ($valor[1] ?: '(vacío)') : $valor);
            }
        }
    }
    if (!$cambios) {
        return;
    }
    registrar_auditoria($lineasPago ? 'config.pagos' : 'config.cambio', ['cambios' => $cambios]);
    if ($lineasPago) {
        alertar_seguridad('Cambiaron los DATOS DE PAGO de la tienda', array_merge($lineasPago, [
            'Los clientes ya ven estos datos en las instrucciones de pago.',
        ]));
    }
}
