-- Visitas: zona aproximada (país, provincia/región, ciudad) desde las cabeceras de Cloudflare.
--
-- NO hace falta correrlo a mano: el sitio agrega estas columnas solo la primera vez que registra
-- una visita o se abre Admin → Visitas (visitas_asegurar_esquema() en app/modelos/visitas.php)
-- y lo marca en settings.visitas_esquema = '2'. No borra ni cambia datos existentes.
--
-- Úsalo solo si el usuario de la base del sitio no tiene permiso de ALTER (aparece un aviso en
-- Admin → Visitas). Si ya existen las columnas, MySQL dará "Duplicate column": se puede ignorar.

ALTER TABLE visitas
    ADD COLUMN pais   CHAR(2) NULL     COMMENT 'País (código ISO, CF-IPCountry); NULL = desconocido',
    ADD COLUMN region VARCHAR(80) NULL COMMENT 'Provincia o región aproximada (cf-region)',
    ADD COLUMN ciudad VARCHAR(80) NULL COMMENT 'Ciudad aproximada (cf-ipcity)',
    ADD KEY idx_visitas_pais (fecha, pais);

INSERT INTO settings (clave, valor) VALUES ('visitas_esquema', '2')
    ON DUPLICATE KEY UPDATE valor = VALUES(valor);
