-- Migración (revisión de seguridad 2026-11): tablas de auditoría y huellas de comprobantes.
-- Solo para bases creadas ANTES de este cambio (las nuevas ya las traen en schema.sql).
-- Se puede importar varias veces sin problema (IF NOT EXISTS). No modifica tablas existentes.
-- El código funciona aunque esta migración todavía no se haya aplicado (solo no registra).

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Auditoría (revisión de seguridad 2026-11): quién hizo qué y cuándo en el panel.
-- Acciones sensibles: ingresos y bloqueos, usuarios y roles, contraseñas, datos de pago,
-- precios, tarifas de envío, comprobantes vistos, consultas eliminadas, cancelaciones de pedidos pagados.
-- NUNCA guarda contraseñas, tokens ni claves (solo "cambió"). Datos de cuentas: enmascarados.
-- Se conserva AUDITORIA_DIAS_CONSERVAR días (ver app/modelos/auditoria.php).
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS auditoria (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fecha           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    usuario_id      INT UNSIGNED NULL,
    usuario_email   VARCHAR(150) NULL,                -- copia: sigue legible aunque el usuario se borre
    accion          VARCHAR(60) NOT NULL,             -- ej. 'login.ok', 'config.pagos', 'usuario.rol'
    detalle         TEXT NULL,                        -- JSON sin secretos
    ip              VARCHAR(45) NULL,
    PRIMARY KEY (id),
    KEY idx_auditoria_fecha (fecha),
    KEY idx_auditoria_accion (accion, fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Huella (SHA-256) de cada comprobante: avisa al dueño si el MISMO archivo se usó en otro pedido.
-- Es solo una alerta para la revisión manual; nunca aprueba ni rechaza nada por sí sola.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS comprobantes_huellas (
    proof_id        INT UNSIGNED NOT NULL,
    sha256          CHAR(64) NOT NULL,
    PRIMARY KEY (proof_id),
    KEY idx_comprobantes_huellas_sha (sha256),
    CONSTRAINT fk_comprobantes_huellas_proof FOREIGN KEY (proof_id) REFERENCES payment_proofs (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
