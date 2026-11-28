<?php
/**
 * /no-contar/{firma} — enlace privado del dueño (se copia en Admin → Visitas) para que un navegador
 * NO cuente en las visitas sin tener que iniciar sesión en él (ej. el navegador interno de Instagram
 * o Facebook, o el celular de alguien del equipo). Pone la cookie técnica "no contar".
 */

require_once RAIZ . '/app/modelos/visitas.php';

$meta['titulo'] = 'Dispositivo excluido de las visitas';
$meta['noindex'] = true;
$meta['sin_visita'] = true;
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');

if (!hash_equals(firma_enlace_no_contar(), (string) ($parametros['firma'] ?? ''))) {
    no_encontrado();
}
marcar_no_contar();
?>
<section class="contenedor flex min-h-[50vh] flex-col items-center justify-center py-16 text-center">
    <h1 class="text-2xl">Listo: este dispositivo ya no cuenta en las visitas</h1>
    <p class="mt-3 max-w-md text-neutral-400">
        Las páginas que abras desde este navegador no se sumarán a las estadísticas de la tienda.
        Si borras los datos del navegador, abre este enlace otra vez.
    </p>
    <div class="mt-8 flex flex-wrap justify-center gap-3">
        <a href="<?= e(url()) ?>" class="btn-primario">Ir al inicio</a>
    </div>
</section>
