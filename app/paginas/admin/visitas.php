<?php
/**
 * Visitas a la tienda (solo el dueño): cuántas personas entran, qué ven, de dónde llegan y desde qué aparato.
 * Los datos son anónimos (ver app/modelos/visitas.php).
 */

require_once RAIZ . '/app/modelos/visitas.php';
require_once RAIZ . '/app/modelos/reportes.php';

requerir_admin('duenio');
$meta['titulo'] = 'Visitas';
$meta['layout'] = 'admin/layout';

// Mes elegido (últimos 12 meses), igual que en Reportes
$meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'setiembre', 'octubre', 'noviembre', 'diciembre'];
$opcionesMes = [];
for ($i = 0; $i < 12; $i++) {
    $t = strtotime("first day of -{$i} month");
    $opcionesMes[date('Y-m', $t)] = ucfirst($meses[(int) date('n', $t) - 1]) . ' ' . date('Y', $t);
}
$mes = is_string($_GET['mes'] ?? null) && isset($opcionesMes[$_GET['mes']]) ? $_GET['mes'] : array_key_first($opcionesMes);
$inicioMes = $mes . '-01';

// Este dispositivo: excluirlo del contador o volver a contarlo (cookie técnica "no contar")
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    $excluir = ($_POST['accion'] ?? '') === 'excluir_dispositivo';
    marcar_no_contar($excluir);
    avisar('exito', $excluir
        ? 'Listo: este dispositivo ya no cuenta en las visitas.'
        : 'Este dispositivo vuelve a contar (solo cuando no tengas sesión abierta en el panel).');
    redirigir('admin/visitas?mes=' . rawurlencode($mes));
}
$dispositivoExcluido = visita_no_contar();
$enlaceNoContar = url('no-contar/' . firma_enlace_no_contar());

// Fecha de corte: antes de ella se contaba en el servidor y se colaban robots y pruebas
$desde = visitas_desde();
$verAnteriores = $desde !== '' && isset($_GET['anteriores']);
$corte = $verAnteriores ? '' : $desde;
$fechaLarga = fn (string $f): string => (int) substr($f, 8, 2) . ' de ' . $meses[(int) substr($f, 5, 2) - 1] . ' de ' . substr($f, 0, 4);
$mesAntesDelCorte = $corte !== '' && $corte >= date('Y-m-d', strtotime($inicioMes . ' +1 month'));

$resumen = visitas_resumen($inicioMes, $corte);
$dias = visitas_por_dia($inicioMes, $corte);
$origenes = visitas_por_origen($inicioMes, $corte);
$paginas = visitas_paginas_top($inicioMes, $corte);
$productos = visitas_productos_top($inicioMes, $corte);
$pedidos = pedidos_creados_mes($inicioMes, $corte);
// Zonas (país, provincia, ciudad): la migración de columnas corre sola la primera vez
$hayZonas = visitas_asegurar_esquema();
$zonas = [];
if ($hayZonas) {
    foreach (['pais', 'region', 'ciudad'] as $nivel) {
        $zonas[$nivel] = visitas_por_zona($nivel, $inicioMes, $corte);
    }
}
// ¿Falta activar en Cloudflare las cabeceras de ubicación? (hay visitas, pero ninguna con provincia)
$sinRegion = $hayZonas && !array_filter(array_column($zonas['region'], 'region'));
$clarityId = (string) config('clarity.id', '');

$maxDia = max([0, ...array_column($dias, 'visitantes')]);
$maxOrigen = max([0, ...array_map('intval', array_column($origenes, 'entradas'))]);
// Tope de 100 %: puede haber más pedidos que visitantes contados (ej. pedidos hechos con sesión en el panel)
$porcentaje = fn (int $parte, int $total): string => $total > 0 ? min(100, round($parte / $total * 100)) . ' %' : '—';
$diaCorto = fn (string $fecha): string => (int) substr($fecha, 8, 2) . ' ' . substr($meses[(int) substr($fecha, 5, 2) - 1], 0, 3);
?>
<div class="flex flex-wrap items-center justify-between gap-3">
    <h1 class="font-display text-2xl font-extrabold sm:text-3xl">Visitas</h1>
    <form method="get" action="<?= e(url('admin/visitas')) ?>" class="flex items-center gap-2">
        <label for="mes" class="text-sm text-neutral-600">Mes</label>
        <select id="mes" name="mes" class="campo-claro w-auto py-2" data-auto-enviar>
            <?php foreach ($opcionesMes as $clave => $texto): ?>
                <option value="<?= e($clave) ?>" <?= $clave === $mes ? 'selected' : '' ?>><?= e($texto) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($verAnteriores): ?><input type="hidden" name="anteriores" value="1"><?php endif; ?>
        <noscript><button class="btn-claro btn-pequeno bg-white">Ver</button></noscript>
    </form>
</div>

<?php if ($desde !== ''): ?>
    <!-- Contador nuevo: desde la fecha de corte solo cuentan personas reales -->
    <div class="mt-4 rounded-lg border px-4 py-3 text-sm <?= $verAnteriores ? 'border-neutral-200 bg-amber-50 text-amber-900' : 'border-neutral-200 bg-white text-neutral-700' ?>">
        <?php if ($verAnteriores): ?>
            <strong>Estás viendo también los datos anteriores al <?= e($fechaLarga($desde)) ?>.</strong>
            Antes de esa fecha los números incluían robots, escáneres y pruebas, así que se ven inflados.
            <a href="<?= e(url('admin/visitas?mes=' . $mes)) ?>" class="font-semibold text-rivera-rojo hover:underline">Ver solo datos reales</a>
        <?php else: ?>
            Se cuentan solo personas reales desde el <strong><?= e($fechaLarga($desde)) ?></strong> (contador nuevo).
            Antes de esa fecha los números incluían robots, escáneres y pruebas, y no se muestran.
            <a href="<?= e(url('admin/visitas?mes=' . $mes . '&anteriores=1')) ?>" class="font-semibold text-rivera-rojo hover:underline">Ver también los anteriores</a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- Resumen del mes -->
<div class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
    <?php foreach ([
        ['Visitantes', number_format($resumen['visitantes'], 0, ',', '.'), 'Personas distintas por día, sumadas.'],
        ['Páginas vistas', number_format($resumen['paginas'], 0, ',', '.'), $resumen['visitantes'] ? round($resumen['paginas'] / $resumen['visitantes'], 1) . ' por visitante' : ''],
        ['Desde celular', $porcentaje($resumen['celular'], $resumen['visitantes']), 'Del total de visitantes.'],
        ['Hicieron un pedido', $porcentaje($pedidos, $resumen['visitantes']), $pedidos . ' pedido' . ($pedidos === 1 ? '' : 's') . ' creado' . ($pedidos === 1 ? '' : 's') . ' en el mes.'],
    ] as [$texto, $valor, $nota]): ?>
        <div class="tarjeta-clara p-4 sm:p-5">
            <p class="text-sm text-neutral-600"><?= e($texto) ?></p>
            <p class="mt-1 font-display text-2xl font-extrabold"><?= e($valor) ?></p>
            <?php if ($nota !== ''): ?><p class="mt-0.5 text-xs text-neutral-500"><?= e($nota) ?></p><?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($resumen['paginas'] === 0): ?>
    <div class="tarjeta-clara mt-6 px-6 py-12 text-center text-sm text-neutral-600">
        <?php if ($mesAntesDelCorte): ?>
            Este mes es anterior al contador nuevo (<?= e($fechaLarga($corte)) ?>).
            <a href="<?= e(url('admin/visitas?mes=' . $mes . '&anteriores=1')) ?>" class="font-semibold text-rivera-rojo hover:underline">Ver los datos viejos (incluyen robots)</a>
        <?php else: ?>
            Todavía no hay visitas registradas en este mes. Se cuentan las personas que abren la tienda en un navegador y la miran unos segundos;
            no cuentan robots, ni tus dispositivos marcados, ni quien tiene sesión en el panel.
        <?php endif; ?>
    </div>
<?php else: ?>

<!-- Visitantes por día -->
<section class="tarjeta-clara mt-5 p-5 sm:p-6" aria-labelledby="titulo-dias">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="titulo-dias" class="text-lg">Visitantes por día</h2>
        <p class="text-xs text-neutral-500">Día con más visitantes: <?= (int) $maxDia ?></p>
    </div>
    <div class="relative mt-5 h-44 border-b border-neutral-300" aria-hidden="true">
        <!-- Línea de referencia del máximo -->
        <div class="absolute inset-x-0 top-0 border-t border-dashed border-neutral-200"></div>
        <div class="flex h-full items-end gap-[2px]">
            <?php foreach ($dias as $fecha => $d): ?>
                <div class="group relative flex h-full flex-1 items-end">
                    <div class="w-full rounded-t-[4px] bg-dato transition-opacity group-hover:opacity-80 <?= clase_alto_barra($d['visitantes'], $maxDia) ?>"></div>
                    <!-- Dato al pasar el mouse -->
                    <div class="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 whitespace-nowrap rounded-md bg-rivera-negro px-2.5 py-1.5 text-xs text-white shadow-lg group-hover:block">
                        <span class="font-semibold"><?= e($diaCorto($fecha)) ?></span><br>
                        <?= (int) $d['visitantes'] ?> visitante<?= $d['visitantes'] === 1 ? '' : 's' ?> · <?= (int) $d['paginas'] ?> página<?= $d['paginas'] === 1 ? '' : 's' ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <!-- Eje: algunos días como referencia -->
    <div class="mt-1.5 flex gap-[2px] text-[10px] text-neutral-500" aria-hidden="true">
        <?php foreach (array_keys($dias) as $fecha): ?>
            <?php $n = (int) substr($fecha, 8, 2); ?>
            <span class="flex-1 text-center"><?= $n === 1 || $n % 5 === 0 ? $n : '' ?></span>
        <?php endforeach; ?>
    </div>
    <details class="mt-4 text-sm">
        <summary class="cursor-pointer font-medium text-neutral-700">Ver como tabla</summary>
        <div class="mt-3 max-h-72 overflow-y-auto">
            <table class="w-full text-left text-sm">
                <thead class="sticky top-0 bg-white text-xs uppercase tracking-wide text-neutral-600">
                    <tr><th scope="col" class="py-1.5">Día</th><th scope="col" class="py-1.5 text-right">Visitantes</th><th scope="col" class="py-1.5 text-right">Páginas vistas</th></tr>
                </thead>
                <tbody class="divide-y divide-neutral-100">
                    <?php foreach ($dias as $fecha => $d): ?>
                        <tr><td class="py-1.5"><?= e($diaCorto($fecha)) ?></td><td class="py-1.5 text-right tabular-nums"><?= (int) $d['visitantes'] ?></td><td class="py-1.5 text-right tabular-nums"><?= (int) $d['paginas'] ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
</section>

<div class="mt-5 grid gap-5 lg:grid-cols-2">
    <!-- De dónde llegan -->
    <section class="tarjeta-clara p-5 sm:p-6" aria-labelledby="titulo-origenes">
        <h2 id="titulo-origenes" class="text-lg">¿De dónde llegan?</h2>
        <p class="mt-1 text-sm text-neutral-600">Veces que alguien entró a la página desde cada lugar.</p>
        <?php if (!$origenes): ?>
            <p class="mt-6 text-sm text-neutral-600">Sin datos todavía.</p>
        <?php else: ?>
            <ul class="mt-5 space-y-4">
                <?php foreach ($origenes as $o): ?>
                    <?php $nombre = $o['origen'] === 'otro' ? 'Otros sitios' : nombre_origen($o['origen']); ?>
                    <li title="<?= e($nombre . ': ' . (int) $o['entradas']) ?>">
                        <div class="flex items-baseline justify-between gap-3 text-sm">
                            <span class="font-semibold"><?= e($nombre) ?></span>
                            <span class="text-neutral-700"><span class="font-semibold text-rivera-negro"><?= (int) $o['entradas'] ?></span>
                                · <?= $porcentaje((int) $o['entradas'], (int) $resumen['entradas']) ?></span>
                        </div>
                        <div class="mt-1.5 h-3" aria-hidden="true">
                            <div class="h-3 rounded-r bg-dato <?= clase_ancho_barra((float) $o['entradas'], (float) $maxOrigen) ?>"></div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="mt-4 text-xs text-neutral-500">"Directo" = escribió la dirección, usó un favorito o abrió un enlace compartido por WhatsApp.</p>
    </section>

    <!-- Páginas y productos más vistos -->
    <section class="tarjeta-clara p-5 sm:p-6" aria-labelledby="titulo-paginas">
        <h2 id="titulo-paginas" class="text-lg">Lo más visto</h2>
        <div class="mt-4 grid gap-6 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wide text-neutral-600">Páginas</h3>
                <ol class="mt-2 divide-y divide-neutral-100 text-sm">
                    <?php foreach ($paginas as $p): ?>
                        <li class="flex justify-between gap-3 py-1.5">
                            <span class="min-w-0 truncate"><?= e(nombre_pagina_visita($p['ruta'])) ?></span>
                            <span class="shrink-0 font-semibold tabular-nums"><?= (int) $p['vistas'] ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wide text-neutral-600">Productos</h3>
                <?php if (!$productos): ?>
                    <p class="mt-2 text-sm text-neutral-600">Nadie ha abierto un producto este mes.</p>
                <?php else: ?>
                    <ol class="mt-2 divide-y divide-neutral-100 text-sm">
                        <?php foreach ($productos as $p): ?>
                            <li class="flex justify-between gap-3 py-1.5">
                                <span class="min-w-0 truncate"><?= e($p['nombre'] ?? '/' . $p['ruta'] . ' (ya no existe)') ?></span>
                                <span class="shrink-0 font-semibold tabular-nums"><?= (int) $p['vistas'] ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </div>
        </div>
    </section>
</div>

<!-- De dónde te visitan: zona aproximada según Cloudflare (sin IP) -->
<section class="tarjeta-clara mt-5 p-5 sm:p-6" aria-labelledby="titulo-zonas">
    <h2 id="titulo-zonas" class="text-lg">De dónde te visitan</h2>
    <p class="mt-1 text-sm text-neutral-600">Visitantes por zona aproximada, según la red desde la que se conectan (no es la ubicación exacta).</p>
    <?php if (!$hayZonas): ?>
        <p class="mt-5 text-sm text-neutral-600">No se pudo preparar la base de datos para guardar las zonas. Revisa el registro de errores o aplica
            <code>database/migraciones/2026-11-28-visitas-zona.sql</code>.</p>
    <?php else: ?>
        <?php if ($sinRegion): ?>
            <!-- Mientras no estén activas las cabeceras de ubicación, solo llega el país -->
            <div class="mt-4 rounded-lg border border-neutral-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <p><strong>Para ver provincias y ciudades</strong> falta activar una opción gratuita en Cloudflare (el país ya llega solo):</p>
                <ol class="mt-2 list-decimal space-y-1 pl-5">
                    <li>Entra a <a href="https://dash.cloudflare.com" target="_blank" rel="noopener" class="font-semibold underline">dash.cloudflare.com</a> y abre el dominio de la tienda.</li>
                    <li>Ve a <strong>Rules → Transform Rules</strong> (en algunas cuentas: <strong>Rules → Settings</strong>) y abre <strong>Managed Transforms</strong>.</li>
                    <li>En «HTTP request headers», activa <strong>Add visitor location headers</strong>.</li>
                </ol>
                <p class="mt-2">Desde ese momento las visitas nuevas traerán provincia y ciudad. Las anteriores quedan como «Desconocido».</p>
            </div>
        <?php endif; ?>
        <div class="mt-5 grid gap-6 md:grid-cols-3">
            <?php foreach (['pais' => 'Países', 'region' => 'Provincias', 'ciudad' => 'Ciudades'] as $nivel => $tituloZona): ?>
                <?php $maxZona = max([0, ...array_map('intval', array_column($zonas[$nivel], 'visitantes'))]); ?>
                <div>
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-neutral-600"><?= e($tituloZona) ?></h3>
                    <ul class="mt-3 space-y-3">
                        <?php foreach ($zonas[$nivel] as $z): ?>
                            <?php $nombre = nombre_zona($z, $nivel); $cantidad = (int) $z['visitantes']; ?>
                            <li title="<?= e($nombre . ': ' . $cantidad) ?>">
                                <div class="flex items-baseline justify-between gap-3 text-sm">
                                    <span class="min-w-0 truncate <?= $nombre === 'Desconocido' ? 'text-neutral-500' : 'font-semibold' ?>"><?= e($nombre) ?></span>
                                    <span class="shrink-0 text-neutral-700"><span class="font-semibold text-rivera-negro tabular-nums"><?= $cantidad ?></span>
                                        · <?= $porcentaje($cantidad, (int) $resumen['visitantes']) ?></span>
                                </div>
                                <div class="mt-1 h-2" aria-hidden="true">
                                    <div class="h-2 rounded-r <?= $nombre === 'Desconocido' ? 'bg-neutral-300' : 'bg-dato' ?> <?= clase_ancho_barra((float) $cantidad, (float) $maxZona) ?>"></div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="mt-4 text-xs text-neutral-500">«Desconocido» = visitas de antes de esta función o sin datos de ubicación. Celulares con datos móviles
            pueden aparecer en la ciudad de la central de su compañía (por ejemplo, San José), no donde está la persona.</p>
    <?php endif; ?>
</section>
<?php endif; ?>

<!-- Este dispositivo y comparación con Clarity -->
<div class="mt-5 grid gap-5 lg:grid-cols-2">
    <section class="tarjeta-clara p-5 sm:p-6" aria-labelledby="titulo-dispositivo">
        <h2 id="titulo-dispositivo" class="text-lg">Tus dispositivos</h2>
        <p class="mt-1 text-sm text-neutral-600">
            Para que tus visitas y las del equipo no inflen los números. Cada navegador donde inicias sesión en el panel
            queda excluido solo, aunque después cierres sesión.
        </p>
        <p class="mt-4 text-sm">
            Este dispositivo:
            <?php if ($dispositivoExcluido): ?>
                <strong class="text-emerald-800">no cuenta</strong>
            <?php else: ?>
                <strong class="text-rivera-rojo">sí cuenta</strong> (cuando no tienes sesión abierta)
            <?php endif; ?>
        </p>
        <form method="post" action="<?= e(url('admin/visitas?mes=' . $mes)) ?>" class="mt-3">
            <?= csrf_campo() ?>
            <?php if ($dispositivoExcluido): ?>
                <input type="hidden" name="accion" value="incluir_dispositivo">
                <button type="submit" class="btn-claro btn-pequeno bg-white">Volver a contar este dispositivo</button>
            <?php else: ?>
                <input type="hidden" name="accion" value="excluir_dispositivo">
                <button type="submit" class="btn-primario btn-pequeno">Excluir este dispositivo</button>
            <?php endif; ?>
        </form>
        <details class="mt-4 text-sm">
            <summary class="cursor-pointer font-medium text-neutral-700">Excluir un navegador donde no inicias sesión</summary>
            <p class="mt-2 text-neutral-600">
                Por ejemplo, el navegador de Instagram o Facebook en tu celular, o el celular de alguien del equipo:
                envíate este enlace (por WhatsApp) y ábrelo ahí. Es privado: no lo compartas con clientes.
            </p>
            <label for="enlace-no-contar" class="sr-only">Enlace para excluir un dispositivo</label>
            <input id="enlace-no-contar" type="text" readonly value="<?= e($enlaceNoContar) ?>" class="campo-claro mt-2 font-mono text-xs">
        </details>
    </section>

    <section class="tarjeta-clara p-5 sm:p-6" aria-labelledby="titulo-comparar">
        <h2 id="titulo-comparar" class="text-lg">Comparar con Microsoft Clarity</h2>
        <p class="mt-1 text-sm text-neutral-600">
            Clarity también filtra robots. Los números no serán idénticos (Clarity cuenta sesiones y este reporte personas por día),
            pero deben ser parecidos. Si aquí sale mucho más, avísanos.
        </p>
        <?php if ($clarityId !== ''): ?>
            <a href="<?= e('https://clarity.microsoft.com/projects/view/' . rawurlencode($clarityId) . '/dashboard') ?>" target="_blank" rel="noopener"
               class="btn-claro btn-pequeno mt-4 bg-white">Abrir Clarity ↗</a>
        <?php else: ?>
            <p class="mt-4 text-sm text-neutral-600">Clarity no está configurado (CLARITY_ID en .env).</p>
        <?php endif; ?>
        <p class="mt-4 text-xs text-neutral-500">
            IPs propias y fecha del contador: <a href="<?= e(url('admin/configuracion#visitas')) ?>" class="font-semibold text-rivera-rojo hover:underline">Configuración</a>.
        </p>
    </section>
</div>

<p class="mt-4 text-xs text-neutral-500">
    Las visitas son anónimas: no se guarda la IP ni datos personales (de la zona solo país, provincia y ciudad aproximados), y no se usan cookies de rastreo. Solo cuenta una página cuando
    alguien la abre en un navegador y la mira unos segundos (o la toca); no cuentan robots, escáneres, pruebas automáticas,
    tus dispositivos marcados ni quien tiene sesión en el panel. Se guardan unos 13 meses.
</p>
