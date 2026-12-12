-- FASE 3.3.2 - Bloqueo de mutaciones genéricas sobre compras aplicadas.
-- Ejecutar solo en jds_carwash_test mediante 2026-12-04_compra_ejecutor.php.
-- Mientras no exista un flujo de revisión transaccional autorizado, se rechaza
-- cualquier escritura sobre una compra aplicada.

DROP TRIGGER IF EXISTS documentos_compra_guard_before_update;
DROP TRIGGER IF EXISTS documentos_compra_guard_before_delete;
DROP TRIGGER IF EXISTS compra_linea_guard_before_insert;
DROP TRIGGER IF EXISTS compra_linea_guard_before_update;
DROP TRIGGER IF EXISTS compra_linea_guard_before_delete;
DROP TRIGGER IF EXISTS compra_pago_guard_before_insert;
DROP TRIGGER IF EXISTS compra_pago_guard_before_update;
DROP TRIGGER IF EXISTS compra_pago_guard_before_delete;

DELIMITER $$

CREATE TRIGGER documentos_compra_guard_before_update
BEFORE UPDATE ON documentos
FOR EACH ROW
BEGIN
    IF EXISTS (
        SELECT 1
        FROM documentos_compra_aplicaciones
        WHERE id_documento = OLD.orden
          AND estado = 'APLICADA'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
    END IF;
END$$

CREATE TRIGGER documentos_compra_guard_before_delete
BEFORE DELETE ON documentos
FOR EACH ROW
BEGIN
    IF EXISTS (
        SELECT 1
        FROM documentos_compra_aplicaciones
        WHERE id_documento = OLD.orden
          AND estado = 'APLICADA'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
    END IF;
END$$

CREATE TRIGGER compra_linea_guard_before_insert
BEFORE INSERT ON documentos_listado_productos
FOR EACH ROW
BEGIN
    DECLARE v_documento INT;
    DECLARE v_locked_documento INT;

    SET v_documento = COALESCE(NULLIF(NEW.orden, 0), NULLIF(NEW.idDocumento, 0));
    SELECT orden INTO v_locked_documento
    FROM documentos
    WHERE orden = v_documento
    FOR UPDATE;

    IF EXISTS (
        SELECT 1
        FROM documentos_compra_aplicaciones
        WHERE id_documento = v_documento
          AND estado = 'APLICADA'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
    END IF;
END$$

CREATE TRIGGER compra_linea_guard_before_update
BEFORE UPDATE ON documentos_listado_productos
FOR EACH ROW
BEGIN
    DECLARE v_locked_documento INT;
    DECLARE v_new_documento INT;

    SELECT orden INTO v_locked_documento
    FROM documentos
    WHERE orden = OLD.orden
    FOR UPDATE;

    IF EXISTS (
        SELECT 1
        FROM documentos_compra_aplicaciones
        WHERE id_documento = OLD.orden
          AND estado = 'APLICADA'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
    END IF;

    SET v_new_documento = COALESCE(NULLIF(NEW.orden, 0), NULLIF(NEW.idDocumento, 0));
    IF v_new_documento <> OLD.orden THEN
        SELECT orden INTO v_locked_documento
        FROM documentos
        WHERE orden = v_new_documento
        FOR UPDATE;

        IF EXISTS (
            SELECT 1
            FROM documentos_compra_aplicaciones
            WHERE id_documento = v_new_documento
              AND estado = 'APLICADA'
        ) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
        END IF;
    END IF;
END$$

CREATE TRIGGER compra_linea_guard_before_delete
BEFORE DELETE ON documentos_listado_productos
FOR EACH ROW
BEGIN
    DECLARE v_locked_documento INT;

    SELECT orden INTO v_locked_documento
    FROM documentos
    WHERE orden = OLD.orden
    FOR UPDATE;

    IF EXISTS (
        SELECT 1
        FROM documentos_compra_aplicaciones
        WHERE id_documento = OLD.orden
          AND estado = 'APLICADA'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
    END IF;
END$$

CREATE TRIGGER compra_pago_guard_before_insert
BEFORE INSERT ON documentos_pagos
FOR EACH ROW
BEGIN
    DECLARE v_locked_documento INT;

    SELECT orden INTO v_locked_documento
    FROM documentos
    WHERE orden = NEW.idDocumento
    FOR UPDATE;

    IF EXISTS (
        SELECT 1
        FROM documentos_compra_aplicaciones
        WHERE id_documento = NEW.idDocumento
          AND estado = 'APLICADA'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
    END IF;
END$$

CREATE TRIGGER compra_pago_guard_before_update
BEFORE UPDATE ON documentos_pagos
FOR EACH ROW
BEGIN
    DECLARE v_locked_documento INT;

    SELECT orden INTO v_locked_documento
    FROM documentos
    WHERE orden = OLD.idDocumento
    FOR UPDATE;

    IF EXISTS (
        SELECT 1
        FROM documentos_compra_aplicaciones
        WHERE id_documento = OLD.idDocumento
          AND estado = 'APLICADA'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
    END IF;

    IF NEW.idDocumento <> OLD.idDocumento THEN
        SELECT orden INTO v_locked_documento
        FROM documentos
        WHERE orden = NEW.idDocumento
        FOR UPDATE;

        IF EXISTS (
            SELECT 1
            FROM documentos_compra_aplicaciones
            WHERE id_documento = NEW.idDocumento
              AND estado = 'APLICADA'
        ) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
        END IF;
    END IF;
END$$

CREATE TRIGGER compra_pago_guard_before_delete
BEFORE DELETE ON documentos_pagos
FOR EACH ROW
BEGIN
    DECLARE v_locked_documento INT;

    SELECT orden INTO v_locked_documento
    FROM documentos
    WHERE orden = OLD.idDocumento
    FOR UPDATE;

    IF EXISTS (
        SELECT 1
        FROM documentos_compra_aplicaciones
        WHERE id_documento = OLD.idDocumento
          AND estado = 'APLICADA'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'PURCHASE_REVISION_REQUIRED';
    END IF;
END$$

DELIMITER ;
