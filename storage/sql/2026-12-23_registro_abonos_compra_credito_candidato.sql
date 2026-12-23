-- QA UX candidate. Apply after the two ORQ4-CODEX-004 routines and only
-- after approval for the new triggers. Use a client that stops on error.
-- Render the verified target and explicit dedicated trigger definer.
DELIMITER //
BEGIN NOT ATOMIC
    IF NOT (DATABASE() <=> {{ESQUEMA}}) OR @@hostname <> {{SERVIDOR}}
       OR @@port <> {{PUERTO}} OR @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Esquema incorrecto o transacción activa';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'
          AND ROUTINE_NAME = 'sp_generar_abonos_credito'
          AND SHA2(ROUTINE_DEFINITION, 256) = '9dcaa30da87514d289d79ba4164ac7f477f5a54bb9fad04f71507b20367bfe4d'
    ) OR (SELECT COUNT(*) FROM information_schema.ROUTINES
          WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'
            AND ROUTINE_NAME IN ('distribuir_abono_en_cuotas_credito', 'reconstruir_cuotas_compra_credito')) <> 2
       OR (SELECT COUNT(*) FROM information_schema.TABLES
           WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB'
             AND TABLE_NAME IN ('mst_mov_credito', 'mst_mov_credito_abonos', 'mst_mov_credito_cuotas')) <> 3
       OR EXISTS (
           SELECT 1 FROM information_schema.TRIGGERS
           WHERE TRIGGER_SCHEMA = DATABASE()
             AND EVENT_OBJECT_TABLE IN ('mst_mov_credito', 'mst_mov_credito_abonos', 'mst_mov_credito_cuotas')
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La topología de registro de abonos difiere de QA UX';
    END IF;
END//

DELIMITER ;
SET @orq4_credit_previous_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = {{MODO_TRIGGERS}};
DELIMITER //

CREATE DEFINER={{DEFINER_TRIGGERS}} TRIGGER mst_mov_credito_before_insert_estado
BEFORE INSERT ON mst_mov_credito FOR EACH ROW
BEGIN
    SET NEW.estado = COALESCE(NULLIF(NEW.estado, 0), getEstado('A'));
    IF NEW.estado IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'La cartera requiere un estado activo configurado';
    END IF;
END//

CREATE DEFINER={{DEFINER_TRIGGERS}} TRIGGER mst_mov_credito_abonos_before_insert_registro
BEFORE INSERT ON mst_mov_credito_abonos FOR EACH ROW
BEGIN
    DECLARE cartera_bloqueada INT DEFAULT NULL;

    IF NOT @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30022,
            MESSAGE_TEXT = 'El registro de un abono requiere una transacción';
    END IF;
    IF NEW.totalAbonos IS NULL OR NEW.totalAbonos < 0
       OR NEW.comprobante IS NULL OR NEW.comprobante <= 0
       OR NEW.origen IS NULL OR NEW.origen NOT IN ('pagos', 'devolucion') THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021,
            MESSAGE_TEXT = 'El abono requiere importe, comprobante y origen válidos';
    END IF;

    SELECT id INTO cartera_bloqueada FROM mst_mov_credito WHERE id = NEW.id_cartera FOR UPDATE;
    IF cartera_bloqueada IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'La cartera del abono no existe';
    END IF;

    SET NEW.fecha_creacion = COALESCE(NEW.fecha_creacion, CURRENT_TIMESTAMP());
    IF YEAR(NEW.fecha_creacion) = 0 THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'El abono requiere una fecha válida';
    END IF;
    SET NEW.estado = COALESCE(NULLIF(NEW.estado, 0), getEstado('A'));
    IF NEW.estado IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'El abono requiere un estado activo configurado';
    END IF;
END//

CREATE DEFINER={{DEFINER_TRIGGERS}} TRIGGER mst_mov_credito_abonos_after_insert_registro
AFTER INSERT ON mst_mov_credito_abonos FOR EACH ROW
BEGIN
    IF NEW.origen = 'pagos' THEN
        UPDATE mst_mov_credito
        SET totalAbonos = totalAbonos + NEW.totalAbonos,
            fecha_ultimo_abono = GREATEST(COALESCE(fecha_ultimo_abono, DATE(NEW.fecha_creacion)), DATE(NEW.fecha_creacion))
        WHERE id = NEW.id_cartera;
    ELSE
        UPDATE mst_mov_credito
        SET totalDevolucion = COALESCE(totalDevolucion, 0) + NEW.totalAbonos
        WHERE id = NEW.id_cartera;
    END IF;

    CALL distribuir_abono_en_cuotas_credito(NEW.totalAbonos, NEW.id_cartera, NEW.fecha_creacion);
END//

DELIMITER ;
SET SESSION sql_mode = @orq4_credit_previous_sql_mode;
DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE()
          AND EVENT_MANIPULATION = 'INSERT' AND DEFINER = {{IDENTIDAD_TRIGGERS}}
          AND SQL_MODE = {{MODO_TRIGGERS}}
          AND ((ACTION_TIMING = 'BEFORE' AND EVENT_OBJECT_TABLE = 'mst_mov_credito'
                AND TRIGGER_NAME = 'mst_mov_credito_before_insert_estado')
            OR (ACTION_TIMING = 'BEFORE' AND EVENT_OBJECT_TABLE = 'mst_mov_credito_abonos'
                AND TRIGGER_NAME = 'mst_mov_credito_abonos_before_insert_registro')
            OR (ACTION_TIMING = 'AFTER' AND EVENT_OBJECT_TABLE = 'mst_mov_credito_abonos'
                AND TRIGGER_NAME = 'mst_mov_credito_abonos_after_insert_registro'))) <> 3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La instalación de los triggers de abono quedó incompleta';
    END IF;
END//
DELIMITER ;

-- Rollback only objects created by this intervention, with writers stopped:
-- DROP TRIGGER mst_mov_credito_abonos_after_insert_registro;
-- DROP TRIGGER mst_mov_credito_abonos_before_insert_registro;
-- DROP TRIGGER mst_mov_credito_before_insert_estado;
