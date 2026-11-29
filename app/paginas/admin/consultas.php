<?php
/**
 * Consultas (leads) recibidas desde el formulario "¿Tienes preguntas?".
 * Dueño y empleado las ven y atienden (decisión del dueño); solo el dueño las elimina
 * (una desde el detalle o varias con las casillas de la lista; todo llega aquí por POST con CSRF).
 */

require_once RAIZ . '/app/modelos/consultas.php';
require_once RAIZ . '/app/modelos/reportes.php';
require_once RAIZ . '/app/servicios/notificaciones.php';

$usuario = requerir_admin();
$pestanas = ['nueva' => 'Nuevas', 'contactada' => 'Contactadas', 'cerrada' => 'Cerradas', 'todas' => 'Todas'];
$porEliminar = null;   // consultas del paso de confirmación (solo cuando llega sin JavaScript)

// Mensaje de prueba por Telegram o por correo, y eliminar consultas (solo el dueño)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    if (!es_duenio($usuario)) {
        prohibido();
    }
    if (($_POST['accion'] ?? '') === 'eliminar') {
        $ids = is_array($_POST['ids'] ?? null) ? array_filter($_POST['ids'], fn ($v) => is_string($v) && ctype_digit($v)) : [];
        // Volver a la misma pestaña y búsqueda de donde se eliminó
        $volver = array_filter([
            'ver' => is_string($_POST['ver'] ?? null) && isset($pestanas[$_POST['ver']]) ? $_POST['ver'] : null,
            'q'   => is_string($_POST['q'] ?? null) ? mb_substr(trim($_POST['q']), 0, 60) : null,
        ], fn ($v) => $v !== null && $v !== '');
        $rutaVolver = 'admin/consultas' . ($volver ? '?' . http_build_query($volver) : '');

        if (!$ids) {
            avisar('error', 'Marca al menos una consulta para eliminar.');
            redirigir($rutaVolver);
        }
        if (($_POST['confirmado'] ?? '') === '1') {
            $n = eliminar_consultas($ids);
            registrar_auditoria('consultas.eliminar', ['ids' => array_values(array_map('intval', $ids)), 'eliminadas' => $n]);
            avisar('exito', $n === 1 ? 'Se eliminó 1 consulta.' : 'Se eliminaron ' . $n . ' consultas.');
            redirigir($rutaVolver);
        }
        // Sin JavaScript no hubo ventana: se muestra el paso de confirmación en esta misma página
        $porEliminar = consultas_por_ids($ids);
        if (!$porEliminar) {
            avisar('error', 'Esas consultas ya no existen.');
            redirigir($rutaVolver);
        }
    }
    if (($_POST['accion'] ?? '') === 'probar_telegram') {
        $error = enviar_telegram("✅ <b>Prueba de alertas</b>
Así te llegará el aviso cada vez que alguien deje una consulta en la página.");
        avisar($error === null ? 'exito' : 'error', $error === null
            ? 'Mensaje de prueba enviado. Revisa Telegram.'
            : 'No se pudo enviar por Telegram: ' . $error);
    }
    if (($_POST['accion'] ?? '') === 'probar_correo') {
        $prueba = correo_consulta([
            'id' => 0, 'nombre' => 'Prueba del aviso por correo', 'telefono' => ajuste('telefono', '8702-6760'),
            'email' => '', 'mensaje' => 'Así te llegará el aviso cada vez que alguien deje una consulta en la página.',
            'pagina' => 'contacto', 'utm_source' => null, 'utm_campaign' => null, 'creado_en' => date('Y-m-d H:i:s'),
        ]);
        $error = enviar_correo('[Prueba] ' . $prueba['asunto'], $prueba['html'], $prueba['texto']);
        avisar($error === null ? 'exito' : 'error', $error === null
            ? 'Correo de prueba enviado. Revisa la bandeja (y Spam la primera vez).'
            : 'No se pudo enviar el correo: ' . $error);
    }
    if ($porEliminar === null) {
        redirigir('admin/consultas');
    }
}
$meta['titulo'] = 'Consultas';
$meta['layout'] = 'admin/layout';

$conteos = contar_consultas_por_estado();
$pestana = is_string($_GET['ver'] ?? null) && isset($pestanas[$_GET['ver']]) ? $_GET['ver'] : null;
// Por defecto se abren las nuevas si hay; si no, todas
$pestana ??= $conteos['nueva'] > 0 ? 'nueva' : 'todas';
$q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 60) : '';

$consultas = listar_consultas($pestana === 'todas' ? null : $pestana, $q);

$colores = [
    'nueva'      => 'bg-rivera-rojo text-white',
    'contactada' => 'bg-sky-100 text-sky-900',
    'cerrada'    => 'bg-neutral-200 text-neutral-600',
];
?>
<h1 class="font-display text-2xl font-extrabold sm:text-3xl">Consultas</h1>
<p class="mt-1 text-sm text-neutral-600">Personas que dejaron sus datos en la página para que las contacten.</p>

<?php if ($porEliminar !== null): ?>
    <!-- Paso de confirmación (cuando el navegador no abrió la ventana) -->
    <section class="tarjeta-clara mt-5 border-rivera-rojo p-5 sm:p-6" aria-labelledby="titulo-confirmar">
        <h2 id="titulo-confirmar" class="font-display text-xl font-extrabold">¿Eliminar <?= e(n_consultas(count($porEliminar))) ?>? No se puede deshacer.</h2>
        <ul class="mt-3 space-y-1 text-sm text-neutral-700">
            <?php foreach ($porEliminar as $c): ?>
                <li><?= e($c['nombre']) ?> · <?= e($c['telefono']) ?> · <?= e(date_create($c['creado_en'])->format('d/m/Y')) ?></li>
            <?php endforeach; ?>
        </ul>
        <form method="post" action="<?= e(url('admin/consultas')) ?>" class="mt-5 flex flex-wrap gap-2">
            <?= csrf_campo() ?>
            <input type="hidden" name="accion" value="eliminar">
            <input type="hidden" name="confirmado" value="1">
            <?php foreach ($porEliminar as $c): ?>
                <input type="hidden" name="ids[]" value="<?= (int) $c['id'] ?>">
            <?php endforeach; ?>
            <button type="submit" class="btn-primario">Sí, eliminar</button>
            <a href="<?= e(url('admin/consultas')) ?>" class="btn-claro bg-white">Cancelar</a>
        </form>
    </section>
<?php endif; ?>

<!-- Alertas cuando entra una consulta -->
<section class="tarjeta-clara mt-5 grid gap-4 p-4 sm:grid-cols-2 sm:p-5 lg:grid-cols-3" aria-labelledby="titulo-alertas">
    <h2 id="titulo-alertas" class="sr-only">Alertas</h2>
    <div>
        <p class="flex items-center gap-2 text-sm font-semibold"><?= icono('alerta', 'h-4 w-4 text-rivera-rojo') ?> Aviso en este dispositivo</p>
        <p class="mt-1 text-xs text-neutral-600">Con el panel abierto, suena y aparece un aviso cuando entra una consulta.
            <span data-estado-notificaciones></span></p>
        <button type="button" class="btn-claro btn-pequeno mt-2 hidden bg-white" data-activar-notificaciones>Activar notificaciones</button>
    </div>
    <div>
        <p class="flex items-center gap-2 text-sm font-semibold"><?= icono('celular', 'h-4 w-4 text-rivera-rojo') ?> Aviso al celular (Telegram)</p>
        <?php if (telegram_configurado()): ?>
            <p class="mt-1 text-xs text-emerald-800">Activo: cada consulta nueva llega al instante a Telegram.</p>
            <?php if (es_duenio($usuario)): ?>
                <form method="post" action="<?= e(url('admin/consultas')) ?>" class="mt-2">
                    <?= csrf_campo() ?>
                    <input type="hidden" name="accion" value="probar_telegram">
                    <button type="submit" class="btn-claro btn-pequeno bg-white">Enviar mensaje de prueba</button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <p class="mt-1 text-xs text-neutral-600">Todavía no está configurado. Sigue la guía <code>docs/alertas-telegram.md</code>
                (5 minutos) para recibir cada consulta al instante en tu celular.</p>
        <?php endif; ?>
    </div>
    <div>
        <p class="flex items-center gap-2 text-sm font-semibold"><?= icono('buzon', 'h-4 w-4 text-rivera-rojo') ?> Aviso por correo (Gmail)</p>
        <?php if (correo_configurado()): ?>
            <p class="mt-1 text-xs text-emerald-800">Activo: cada consulta nueva llega por correo a <?= e(correo_config()['para']) ?>.</p>
            <?php if (es_duenio($usuario)): ?>
                <form method="post" action="<?= e(url('admin/consultas')) ?>" class="mt-2">
                    <?= csrf_campo() ?>
                    <input type="hidden" name="accion" value="probar_correo">
                    <button type="submit" class="btn-claro btn-pequeno bg-white">Enviar correo de prueba</button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <p class="mt-1 text-xs text-neutral-600">Todavía no está configurado. Sigue la guía <code>docs/alertas-correo.md</code>
                para recibir cada consulta también por correo.</p>
        <?php endif; ?>
    </div>
</section>

<!-- Pestañas -->
<nav class="-mx-4 mt-5 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0" aria-label="Estados">
    <?php foreach ($pestanas as $clave => $texto): ?>
        <?php
        $cantidad = $clave === 'todas' ? array_sum($conteos) : $conteos[$clave];
        $activa = $clave === $pestana;
        ?>
        <a href="<?= e(url('admin/consultas?' . http_build_query(['ver' => $clave] + ($q !== '' ? ['q' => $q] : [])))) ?>"
           class="flex shrink-0 items-center gap-2 rounded-full border px-3.5 py-1.5 text-sm font-medium
                  <?= $activa ? 'border-rivera-negro bg-rivera-negro text-white' : 'border-neutral-300 bg-white hover:border-rivera-negro' ?>"
           <?= $activa ? 'aria-current="page"' : '' ?>>
            <?= e($texto) ?>
            <span class="rounded-full px-1.5 text-xs <?= $clave === 'nueva' && $cantidad > 0 ? 'bg-rivera-rojo text-white' : ($activa ? 'bg-white/20' : 'bg-neutral-100') ?>"><?= $cantidad ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<form method="get" action="<?= e(url('admin/consultas')) ?>" class="mt-4 flex gap-2">
    <input type="hidden" name="ver" value="<?= e($pestana) ?>">
    <label for="q" class="sr-only">Buscar</label>
    <input id="q" name="q" type="search" class="campo-claro" placeholder="Buscar por nombre, teléfono o correo…" value="<?= e($q) ?>">
    <button type="submit" class="btn-claro bg-white">Buscar</button>
</form>

<?php $puedeEliminar = es_duenio($usuario); ?>
<?php if ($consultas): ?>
    <?php if ($puedeEliminar): ?>
        <!-- Eliminar varias (solo el dueño). admin.js pide confirmación en una ventana propia. -->
        <form method="post" action="<?= e(url('admin/consultas')) ?>" id="form-eliminar" data-eliminar-consultas>
            <?= csrf_campo() ?>
            <input type="hidden" name="accion" value="eliminar">
            <input type="hidden" name="ver" value="<?= e($pestana) ?>">
            <input type="hidden" name="q" value="<?= e($q) ?>">
        </form>
        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-neutral-200 bg-white px-4 py-2.5">
            <label class="hidden cursor-pointer items-center gap-2.5 text-sm font-medium" data-seleccionar-todas>
                <input type="checkbox" class="h-5 w-5 cursor-pointer accent-rivera-rojo" form="form-eliminar">
                Seleccionar todas
            </label>
            <p class="text-sm text-neutral-600" aria-live="polite" data-seleccion-texto>Marca las consultas que quieras eliminar.</p>
            <button type="submit" form="form-eliminar" class="btn-claro btn-pequeno bg-white text-rivera-rojo hover:border-rivera-rojo disabled:cursor-not-allowed disabled:opacity-50"
                    data-eliminar-boton>
                Eliminar seleccionadas
            </button>
        </div>
    <?php endif; ?>
    <ul class="mt-4 space-y-2">
        <?php foreach ($consultas as $c): ?>
            <li class="<?= $puedeEliminar ? 'flex items-stretch gap-2' : '' ?>">
                <?php if ($puedeEliminar): ?>
                    <label class="tarjeta-clara flex shrink-0 cursor-pointer items-center px-3.5 transition-colors hover:border-rivera-rojo has-[:checked]:border-rivera-rojo has-[:checked]:bg-red-50">
                        <input type="checkbox" name="ids[]" value="<?= (int) $c['id'] ?>" form="form-eliminar"
                               class="h-5 w-5 cursor-pointer accent-rivera-rojo" data-consulta-casilla>
                        <span class="sr-only">Seleccionar la consulta de <?= e($c['nombre']) ?></span>
                    </label>
                <?php endif; ?>
                <a href="<?= e(url('admin/consultas/' . $c['id'])) ?>"
                   class="tarjeta-clara flex min-w-0 flex-1 flex-wrap items-start gap-x-4 gap-y-1 p-4 transition-colors hover:border-rivera-rojo">
                    <span class="min-w-0 flex-1">
                        <span class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold"><?= e($c['nombre']) ?></span>
                            <span class="insignia <?= $colores[$c['estado']] ?>"><?= e(CONSULTA_ESTADOS[$c['estado']]) ?></span>
                        </span>
                        <span class="mt-0.5 block truncate text-sm text-neutral-700">
                            <?= e($c['telefono']) ?><?= $c['email'] ? ' · ' . e($c['email']) : '' ?>
                        </span>
                        <?php if ($c['mensaje']): ?>
                            <span class="mt-1 block truncate text-sm text-neutral-600">“<?= e($c['mensaje']) ?>”</span>
                        <?php endif; ?>
                    </span>
                    <span class="text-right text-xs text-neutral-500">
                        <span class="block"><?= e(date_create($c['creado_en'])->format('d/m/Y g:i a')) ?></span>
                        <span class="block">Llegó de: <?= e(nombre_origen($c['utm_source'] ?: 'directo')) ?></span>
                    </span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($puedeEliminar) { componente('confirmar-eliminar'); } ?>
<?php else: ?>
    <div class="tarjeta-clara mt-4 px-6 py-12 text-center text-sm text-neutral-600">
        <?= $q !== '' ? 'No hay consultas que coincidan con la búsqueda.' : 'No hay consultas en esta sección.' ?>
    </div>
<?php endif; ?>
