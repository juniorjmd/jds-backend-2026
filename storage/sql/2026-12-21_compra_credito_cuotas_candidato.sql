-- DBA template. Use a fresh client session with stop-on-error and the verified
-- rollback bundle. Render the target, definitions and recorded SQL modes.
-- When rolling back, revoke the grants made on the new routine before dropping
-- it. Restore the distributor with CREATE OR REPLACE from the backed-up
-- SHOW CREATE, then compare the definition, context and grants again.
SET @orq4_previous_sql_mode = @@SESSION.sql_mode,
    @orq4_previous_charset = @@SESSION.character_set_client,
    @orq4_previous_collation = @@SESSION.collation_connection,
    @orq4_previous_results = @@SESSION.character_set_results;
DELIMITER //

BEGIN NOT ATOMIC
    IF NOT (DATABASE() <=> {{ESQUEMA}}) OR @@hostname <> {{SERVIDOR}}
       OR @@port <> {{PUERTO}} OR @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Esquema incorrecto o transacción activa';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'
          AND ROUTINE_NAME = 'distribuir_abono_en_cuotas_credito'
          AND DEFINER = {{IDENTIDAD_DISTRIBUIDOR}} AND SQL_MODE = {{MODO_DISTRIBUIDOR}}
          AND CHARACTER_SET_CLIENT = '{{CHARSET_DISTRIBUIDOR}}'
          AND COLLATION_CONNECTION = '{{COLLATION_DISTRIBUIDOR}}'
          AND SECURITY_TYPE = 'DEFINER' AND SHA2(ROUTINE_DEFINITION, 256) = {{SHA256_CUERPO_DISTRIBUIDOR}}
    ) OR EXISTS (
        SELECT 1 FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'
          AND ROUTINE_NAME = 'reconstruir_cuotas_compra_credito'
    ) OR EXISTS (
        SELECT 1 FROM mysql.procs_priv
        WHERE Db = DATABASE() AND Routine_type = 'PROCEDURE'
          AND Routine_name = 'reconstruir_cuotas_compra_credito'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los objetos vigentes difieren del respaldo DBA';
    END IF;
END//

DELIMITER ;
CREATE TEMPORARY TABLE orq4_credit_grants_before AS
SELECT User AS principal, Host AS host_name, Proc_priv AS grant_mask
FROM mysql.procs_priv
WHERE Db = DATABASE() AND Routine_type = 'PROCEDURE'
  AND Routine_name = 'distribuir_abono_en_cuotas_credito';

SET SESSION sql_mode = {{MODO_DISTRIBUIDOR}};
SET NAMES {{CHARSET_DISTRIBUIDOR}} COLLATE {{COLLATION_DISTRIBUIDOR}};
DELIMITER //

CREATE OR REPLACE DEFINER={{DEFINER_DISTRIBUIDOR}} PROCEDURE distribuir_abono_en_cuotas_credito(
    IN p_abono DECIMAL(16,2), IN p_id_cartera INT, IN p_fecha_pago DATETIME
)
MODIFIES SQL DATA
SQL SECURITY DEFINER
BEGIN
    DECLARE principal DECIMAL(16,2);
    DECLARE pagos_cabecera DECIMAL(16,2);
    DECLARE devoluciones_cabecera DECIMAL(16,2);
    DECLARE cantidad INT;
    DECLARE plazo INT;
    DECLARE inicio DATE;
    DECLARE total_cuotas DECIMAL(24,2);
    DECLARE total_contabilizado DECIMAL(24,2);
    DECLARE calendario_valido BOOLEAN;
    DECLARE pagos DECIMAL(24,2);
    DECLARE devoluciones DECIMAL(24,2);
    DECLARE abonos_invalidos INT;
    DECLARE evento_existe BOOLEAN;
    DECLARE cuota_id INT;
    DECLARE vencimiento DATE;
    DECLARE valor_cuota DECIMAL(16,2);
    DECLARE pagado DECIMAL(16,2);
    DECLARE ultimo DECIMAL(16,2);
    DECLARE ultima_fecha DATE;
    DECLARE estado_pago VARCHAR(50);
    DECLARE terminado BOOLEAN DEFAULT FALSE;

    DECLARE restante_cuota DECIMAL(16,2);
    DECLARE restante_abono DECIMAL(16,2) DEFAULT 0;
    DECLARE importe DECIMAL(16,2);
    DECLARE fecha_abono DATETIME;
    DECLARE abonos_agotados BOOLEAN DEFAULT FALSE;
    DECLARE cuotas CURSOR FOR
        SELECT id, fecha_max_pago, valorCuota
        FROM mst_mov_credito_cuotas WHERE id_cartera = p_id_cartera
        ORDER BY fecha_max_pago, numero_cuota, id
        FOR UPDATE;
    DECLARE historico CURSOR FOR
        SELECT totalAbonos, fecha_creacion
        FROM mst_mov_credito_abonos WHERE id_cartera = p_id_cartera AND totalAbonos > 0
        ORDER BY fecha_creacion, id;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET terminado = TRUE;

    IF NOT @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30022,
            MESSAGE_TEXT = 'La distribución requiere una transacción';
    END IF;

    SELECT valorInicial - abonoInicial, totalAbonos, COALESCE(totalDevolucion, 0), cuotas, plazos, fecha_inicio
    INTO principal, pagos_cabecera, devoluciones_cabecera, cantidad, plazo, inicio
    FROM mst_mov_credito WHERE id = p_id_cartera
    FOR UPDATE;
    IF terminado THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'La cartera no existe';
    END IF;

    -- Read the ledger without locking its rows. The historical AFTER INSERT
    -- owns its new row before taking this same parent lock. An older visible
    -- snapshot is rejected if its totals disagree with the locked parent.
    SELECT COALESCE(SUM(CASE WHEN origen = 'pagos' THEN totalAbonos ELSE 0 END), 0),
           COALESCE(SUM(CASE WHEN origen = 'pagos' THEN 0 ELSE totalAbonos END), 0),
           COUNT(CASE WHEN totalAbonos < 0 OR (totalAbonos > 0 AND fecha_creacion IS NULL) THEN 1 END),
           COUNT(CASE WHEN totalAbonos = p_abono AND fecha_creacion = p_fecha_pago THEN 1 END) > 0
    INTO pagos, devoluciones, abonos_invalidos, evento_existe
    FROM mst_mov_credito_abonos WHERE id_cartera = p_id_cartera;

    IF pagos <> pagos_cabecera OR devoluciones <> devoluciones_cabecera THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'El historial no coincide con la cartera bloqueada';
    END IF;
    IF abonos_invalidos > 0 OR pagos + devoluciones > principal
       OR (NOT (p_abono IS NULL AND p_fecha_pago IS NULL)
           AND (p_abono IS NULL OR p_abono < 0 OR p_fecha_pago IS NULL OR NOT evento_existe)) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021,
            MESSAGE_TEXT = 'Los abonos registrados no concilian con la cartera o su saldo';
    END IF;

    SELECT COUNT(*) = cantidad AND COUNT(DISTINCT numero_cuota) = cantidad
           AND MIN(numero_cuota) = 1 AND MAX(numero_cuota) = cantidad
           AND COUNT(CASE WHEN valorCuota < 0 OR totalPagado < 0 OR totalActual < 0
               OR COALESCE(abono, 0) <> 0 OR fecha_max_pago IS NULL
               OR NOT (fecha_max_pago <=> DATE_ADD(inicio, INTERVAL (numero_cuota * plazo) DAY)) THEN 1 END) = 0,
           COALESCE(SUM(valorCuota), 0), COALESCE(SUM(totalPagado), 0)
    INTO calendario_valido, total_cuotas, total_contabilizado
    FROM mst_mov_credito_cuotas WHERE id_cartera = p_id_cartera
    FOR UPDATE;

    IF NOT COALESCE(calendario_valido, FALSE) OR total_cuotas <> principal
       OR total_contabilizado > pagos + devoluciones THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'El calendario de cuotas no concilia';
    END IF;

    OPEN cuotas;
    OPEN historico;
    aplicar: LOOP
        FETCH cuotas INTO cuota_id, vencimiento, valor_cuota;
        IF terminado THEN
            LEAVE aplicar;
        END IF;
        SET restante_cuota = valor_cuota, pagado = 0, ultimo = 0, ultima_fecha = NULL;
        WHILE restante_cuota > 0 AND NOT abonos_agotados DO
            IF restante_abono = 0 THEN
                BEGIN
                    DECLARE CONTINUE HANDLER FOR NOT FOUND SET abonos_agotados = TRUE;
                    FETCH historico INTO restante_abono, fecha_abono;
                END;
            END IF;
            IF NOT abonos_agotados THEN
                SET importe = LEAST(restante_cuota, restante_abono);
                SET restante_cuota = restante_cuota - importe, restante_abono = restante_abono - importe,
                    pagado = pagado + importe, ultimo = importe, ultima_fecha = DATE(fecha_abono);
            END IF;
        END WHILE;
        SET estado_pago = CASE
            WHEN pagado = 0 AND vencimiento < CURDATE() THEN 'OUTTIME'
            WHEN pagado = 0 THEN 'INTIME'
            WHEN ultima_fecha <= vencimiento AND pagado = valor_cuota THEN 'INTIME_PAGADO'
            WHEN ultima_fecha <= vencimiento THEN 'INTIME_ABONADO'
            WHEN pagado = valor_cuota THEN 'OUTTIME_PAGADO'
            ELSE 'OUTTIME_ABONADO'
        END;
        -- A zero transient amount also keeps the historical accumulator idle.
        UPDATE mst_mov_credito_cuotas
        SET totalPagado = pagado, abono = 0, ultimoAbono = ultimo, fechaPago = ultima_fecha,
            fechaEdicion = NOW(), estadoCuota = estado_pago
        WHERE id = cuota_id AND (NOT (totalPagado <=> pagado) OR NOT (ultimoAbono <=> ultimo)
               OR NOT (fechaPago <=> ultima_fecha) OR NOT (estadoCuota <=> estado_pago));
    END LOOP;
    CLOSE historico;
    CLOSE cuotas;

    -- Historical registration owns the payment counters. Projection only
    -- reconciles the balance against those counters and the installment ledger.
    SELECT COALESCE(SUM(totalPagado), 0) INTO total_contabilizado
    FROM mst_mov_credito_cuotas WHERE id_cartera = p_id_cartera
    FOR UPDATE;
    IF total_contabilizado <> pagos + devoluciones THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'El reparto no concilia con los abonos';
    END IF;
    UPDATE mst_mov_credito
    SET totalActual = principal - pagos - devoluciones
    WHERE id = p_id_cartera AND totalActual <> principal - pagos - devoluciones;
END//

DELIMITER ;
SET SESSION sql_mode = {{MODO_RECONSTRUCTOR}};
SET NAMES {{CHARSET_RECONSTRUCTOR}} COLLATE {{COLLATION_RECONSTRUCTOR}};
DELIMITER //

CREATE DEFINER={{DEFINER_RECONSTRUCTOR}} PROCEDURE reconstruir_cuotas_compra_credito(IN p_cartera INT)
MODIFIES SQL DATA
SQL SECURITY DEFINER
BEGIN
    DECLARE principal DECIMAL(16,2) DEFAULT NULL;
    DECLARE saldo DECIMAL(16,2);
    DECLARE valor_cuota DECIMAL(16,2);
    DECLARE inicio DATE;
    DECLARE vencimiento DATE;
    DECLARE creador INT;
    DECLARE cantidad INT;
    DECLARE plazo INT;
    DECLARE numero INT DEFAULT 0;
    DECLARE pagos_cabecera DECIMAL(16,2);
    DECLARE devoluciones_cabecera DECIMAL(16,2);
    DECLARE pagos DECIMAL(24,2);
    DECLARE devoluciones DECIMAL(24,2);
    DECLARE abonos_invalidos INT;
    DECLARE cuotas_pendientes INT;
    DECLARE total_contabilizado DECIMAL(24,2);
    DECLARE cuota_previa INT;
    DECLARE cuotas_agotadas BOOLEAN DEFAULT FALSE;
    DECLARE cuotas_previas CURSOR FOR
        SELECT id FROM mst_mov_credito_cuotas WHERE id_cartera = p_cartera ORDER BY id FOR UPDATE;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET cuotas_agotadas = TRUE;

    IF NOT @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30022,
            MESSAGE_TEXT = 'La reconstrucción requiere una transacción';
    END IF;

    SELECT valorInicial - abonoInicial, cuotas, plazos, fecha_inicio, usuario_creacion,
           totalAbonos, COALESCE(totalDevolucion, 0)
    INTO principal, cantidad, plazo, inicio, creador, pagos_cabecera, devoluciones_cabecera
    FROM mst_mov_credito WHERE id = p_cartera
    FOR UPDATE;

    IF principal IS NULL OR principal < 0 OR cantidad IS NULL OR cantidad < 1
       OR plazo IS NULL OR plazo < 0 OR inicio IS NULL
       OR DATEDIFF('9999-12-31', inicio) < (CAST(cantidad AS DECIMAL(20,0)) * plazo) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021,
            MESSAGE_TEXT = 'La cartera no permite reconstruir el calendario de cuotas';
    END IF;

    SELECT COALESCE(SUM(CASE WHEN origen = 'pagos' THEN totalAbonos ELSE 0 END), 0),
           COALESCE(SUM(CASE WHEN origen = 'pagos' THEN 0 ELSE totalAbonos END), 0),
           COUNT(CASE WHEN totalAbonos < 0 OR (totalAbonos > 0 AND fecha_creacion IS NULL) THEN 1 END)
    INTO pagos, devoluciones, abonos_invalidos
    FROM mst_mov_credito_abonos WHERE id_cartera = p_cartera;

    IF pagos <> pagos_cabecera OR devoluciones <> devoluciones_cabecera THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'El historial no coincide con la cartera bloqueada';
    END IF;
    SELECT COUNT(CASE WHEN COALESCE(abono, 0) <> 0 THEN 1 END), COALESCE(SUM(GREATEST(totalPagado, 0)), 0)
    INTO cuotas_pendientes, total_contabilizado
    FROM mst_mov_credito_cuotas WHERE id_cartera = p_cartera
    FOR UPDATE;
    IF cuotas_pendientes > 0 OR abonos_invalidos > 0 OR pagos + devoluciones > principal
       OR total_contabilizado > pagos + devoluciones THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021,
            MESSAGE_TEXT = 'La cartera tiene abonos pendientes o sin respaldo conciliado';
    END IF;

    -- QA has no index on id_cartera. Use the primary key for each deletion
    -- because the real document triggers leave SQL_SAFE_UPDATES enabled.
    OPEN cuotas_previas;
    eliminar_cuotas: LOOP
        FETCH cuotas_previas INTO cuota_previa;
        IF cuotas_agotadas THEN
            LEAVE eliminar_cuotas;
        END IF;
        DELETE FROM mst_mov_credito_cuotas WHERE id = cuota_previa;
    END LOOP;
    CLOSE cuotas_previas;
    SET valor_cuota = ROUND(principal / cantidad, 2);
    IF valor_cuota * (cantidad - 1) > principal THEN
        SET valor_cuota = TRUNCATE(principal / cantidad, 2);
    END IF;
    SET saldo = principal;
    WHILE numero < cantidad DO
        SET numero = numero + 1;
        SET vencimiento = DATE_ADD(inicio, INTERVAL (numero * plazo) DAY);
        INSERT INTO mst_mov_credito_cuotas
            (id_cartera, numero_cuota, fecha_max_pago, usuarioCreador, valorCuota)
        VALUES (p_cartera, numero, vencimiento, creador, IF(numero = cantidad, saldo, valor_cuota));
        SET saldo = saldo - valor_cuota;
    END WHILE;

    CALL distribuir_abono_en_cuotas_credito(NULL, p_cartera, NULL);
END//

DELIMITER ;
SET SESSION sql_mode = @orq4_previous_sql_mode, character_set_client = @orq4_previous_charset,
    collation_connection = @orq4_previous_collation, character_set_results = @orq4_previous_results;
GRANT EXECUTE ON PROCEDURE {{ESQUEMA_IDENTIFICADOR}}.reconstruir_cuotas_compra_credito
TO {{DEFINER_RECONSTRUCTOR}}, {{RUNTIME_CXP}};
DELIMITER //

BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE' AND SECURITY_TYPE = 'DEFINER'
          AND ((ROUTINE_NAME = 'distribuir_abono_en_cuotas_credito'
                AND DEFINER = {{IDENTIDAD_DISTRIBUIDOR}} AND SQL_MODE = {{MODO_DISTRIBUIDOR}}
                AND CHARACTER_SET_CLIENT = '{{CHARSET_DISTRIBUIDOR}}'
                AND COLLATION_CONNECTION = '{{COLLATION_DISTRIBUIDOR}}')
            OR (ROUTINE_NAME = 'reconstruir_cuotas_compra_credito'
                AND DEFINER = {{IDENTIDAD_RECONSTRUCTOR}} AND SQL_MODE = {{MODO_RECONSTRUCTOR}}
                AND CHARACTER_SET_CLIENT = '{{CHARSET_RECONSTRUCTOR}}'
                AND COLLATION_CONNECTION = '{{COLLATION_RECONSTRUCTOR}}'))) <> 2
       OR (SELECT COUNT(*) FROM mysql.procs_priv
           WHERE Db = DATABASE() AND Routine_type = 'PROCEDURE'
             AND Routine_name = 'distribuir_abono_en_cuotas_credito') <> (SELECT COUNT(*) FROM orq4_credit_grants_before)
       OR EXISTS (
           SELECT 1 FROM orq4_credit_grants_before AS previo
           WHERE NOT EXISTS (
               SELECT 1 FROM mysql.procs_priv AS actual
               WHERE actual.Db = DATABASE() AND actual.Routine_type = 'PROCEDURE'
                 AND actual.Routine_name = 'distribuir_abono_en_cuotas_credito'
                 AND actual.User = previo.principal AND actual.Host = previo.host_name
                 AND CAST(actual.Proc_priv AS CHAR) = CAST(previo.grant_mask AS CHAR)
           )
       ) OR EXISTS (
           SELECT 1 FROM mysql.procs_priv
           WHERE Db = DATABASE() AND Routine_type = 'PROCEDURE'
             AND Routine_name = 'reconstruir_cuotas_compra_credito'
             AND (CONCAT(User, '@', Host) NOT IN ({{IDENTIDAD_RECONSTRUCTOR}}, {{IDENTIDAD_RUNTIME}})
                  OR CAST(Proc_priv AS CHAR) <> 'Execute')
       ) OR (
           SELECT COUNT(*) FROM mysql.procs_priv
           WHERE Db = DATABASE() AND Routine_type = 'PROCEDURE'
             AND Routine_name = 'reconstruir_cuotas_compra_credito' AND CAST(Proc_priv AS CHAR) = 'Execute'
             AND CONCAT(User, '@', Host) IN ({{IDENTIDAD_RECONSTRUCTOR}}, {{IDENTIDAD_RUNTIME}})
       ) <> IF({{IDENTIDAD_RECONSTRUCTOR}} = {{IDENTIDAD_RUNTIME}}, 1, 2
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los definers, modos o grants difieren de lo autorizado; restaurar';
    END IF;
END//

DELIMITER ;
DROP TEMPORARY TABLE orq4_credit_grants_before;
