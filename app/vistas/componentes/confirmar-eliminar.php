<?php
/**
 * Ventana propia (<dialog>) para confirmar que se eliminan consultas. La abre public/js/admin.js
 * cuando se envía un formulario con data-eliminar-consultas (no se usa confirm() del navegador).
 * Sin JavaScript el formulario llega igual al servidor, que muestra su propio paso de confirmación.
 */
?>
<dialog id="confirmar-eliminar" class="ventana-confirmar" aria-labelledby="confirmar-eliminar-titulo" aria-describedby="confirmar-eliminar-detalle">
    <div class="p-6">
        <div class="flex items-start gap-3">
            <span class="mt-0.5 grid h-10 w-10 shrink-0 place-items-center rounded-full bg-red-50 text-rivera-rojo"><?= icono('alerta', 'h-5 w-5') ?></span>
            <div>
                <h2 id="confirmar-eliminar-titulo" class="font-display text-xl font-extrabold" data-confirmar-titulo>¿Eliminar consultas?</h2>
                <p id="confirmar-eliminar-detalle" class="mt-1 text-sm text-neutral-600">Se borran el mensaje, los datos de contacto y las notas internas.</p>
            </div>
        </div>
        <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" class="btn-claro bg-white" data-confirmar-cancelar autofocus>Cancelar</button>
            <button type="button" class="btn-primario" data-confirmar-aceptar>Sí, eliminar</button>
        </div>
    </div>
</dialog>
