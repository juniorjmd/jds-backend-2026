-- Candidate for isolated QA. The DBA must preserve the existing distributor's
-- definer, SQL mode and grants, and verify callers before replacing it.
DELIMITER //

CREATE OR REPLACE PROCEDURE distribuir_abono_en_cuotas_credito(
    IN p_abono DECIMAL(16,2), IN p_id_cartera INT, IN p_fecha_pago DATETIME
)
MODIFIES SQL DATA
SQL SECURITY DEFINER
BEGIN
    DECLARE restante DECIMAL(16,2);
    DECLARE saldo_disponible DECIMAL(24,2);
    DECLARE abonos_pendientes INT;
    DECLARE cuota_id INT;
    DECLARE vencimiento DATE;
    DECLARE saldo DECIMAL(16,2);
    DECLARE aplicado DECIMAL(16,2);
    DECLARE terminado BOOLEAN DEFAULT FALSE;
    DECLARE cuotas CURSOR FOR
        SELECT id, fecha_max_pago, totalActual
        FROM mst_mov_credito_cuotas
        WHERE id_cartera = p_id_cartera AND totalActual > 0
        ORDER BY fecha_max_pago, numero_cuota, id
        FOR UPDATE;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET terminado = TRUE;

    SELECT COALESCE(SUM(GREATEST(totalActual, 0)), 0),
           COUNT(CASE WHEN abono <> 0 THEN 1 END)
    INTO saldo_disponible, abonos_pendientes
    FROM mst_mov_credito_cuotas
    WHERE id_cartera = p_id_cartera
    FOR UPDATE;

    IF abonos_pendientes > 0 THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021,
            MESSAGE_TEXT = 'La cartera tiene abonos sin consolidar y requiere reconstrucción';
    END IF;
    IF p_abono IS NULL OR p_abono <= 0 OR p_fecha_pago IS NULL
       OR p_abono > saldo_disponible THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021,
            MESSAGE_TEXT = 'El abono debe ser positivo, tener fecha y no exceder el saldo de las cuotas';
    END IF;

    SET restante = p_abono;
    OPEN cuotas;
    WHILE restante > 0 AND NOT terminado DO
        FETCH cuotas INTO cuota_id, vencimiento, saldo;
        IF NOT terminado THEN
            SET aplicado = LEAST(restante, saldo);
            -- Legacy triggers accumulate only when NEW.abono is positive.
            UPDATE mst_mov_credito_cuotas
            SET totalPagado = totalPagado + aplicado,
                abono = 0,
                ultimoAbono = aplicado,
                fechaPago = DATE(p_fecha_pago),
                fechaEdicion = NOW(),
                estadoCuota = CASE
                    WHEN DATE(p_fecha_pago) <= vencimiento AND aplicado = saldo THEN 'INTIME_PAGADO'
                    WHEN DATE(p_fecha_pago) <= vencimiento THEN 'INTIME_ABONADO'
                    WHEN aplicado = saldo THEN 'OUTTIME_PAGADO'
                    ELSE 'OUTTIME_ABONADO'
                END
            WHERE id = cuota_id;
            SET restante = restante - aplicado;
        END IF;
    END WHILE;
    CLOSE cuotas;
    IF restante <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021,
            MESSAGE_TEXT = 'Quedó un importe de abono sin distribuir';
    END IF;
END//

CREATE OR REPLACE PROCEDURE reconstruir_cuotas_compra_credito(IN p_cartera INT)
MODIFIES SQL DATA
SQL SECURITY DEFINER
BEGIN
    DECLARE principal DECIMAL(16,2);
    DECLARE saldo DECIMAL(16,2);
    DECLARE valor_cuota DECIMAL(16,2);
    DECLARE importe DECIMAL(16,2);
    DECLARE fecha_abono DATETIME;
    DECLARE fecha_inicio DATE;
    DECLARE creador INT;
    DECLARE cantidad INT;
    DECLARE plazo INT;
    DECLARE numero INT DEFAULT 0;
    DECLARE terminado BOOLEAN DEFAULT FALSE;
    DECLARE abonos CURSOR FOR
        SELECT totalAbonos, fecha_creacion
        FROM mst_mov_credito_abonos
        WHERE id_cartera = p_cartera AND totalAbonos <> 0
        ORDER BY fecha_creacion, id
        FOR UPDATE;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET terminado = TRUE;

    IF NOT @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La reconstrucción requiere una transacción';
    END IF;

    SELECT valorInicial - abonoInicial, cuotas, plazos, mst_mov_credito.fecha_inicio, usuario_creacion
    INTO principal, cantidad, plazo, fecha_inicio, creador
    FROM mst_mov_credito WHERE id = p_cartera
    FOR UPDATE;

    IF terminado OR principal < 0 OR cantidad IS NULL OR cantidad < 1
       OR plazo IS NULL OR plazo < 0 OR fecha_inicio IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021,
            MESSAGE_TEXT = 'La cartera no permite reconstruir el calendario de cuotas';
    END IF;

    DELETE FROM mst_mov_credito_cuotas WHERE id_cartera = p_cartera;
    -- Keep the existing round-per-installment rule except where it would
    -- make the final installment negative for a small principal.
    SET valor_cuota = ROUND(principal / cantidad, 2);
    IF valor_cuota * (cantidad - 1) > principal THEN
        SET valor_cuota = TRUNCATE(principal / cantidad, 2);
    END IF;
    SET saldo = principal;
    WHILE numero < cantidad DO
        SET numero = numero + 1;
        SET fecha_inicio = DATE_ADD(fecha_inicio, INTERVAL plazo DAY);
        INSERT INTO mst_mov_credito_cuotas
            (id_cartera, numero_cuota, fecha_max_pago, usuarioCreador, valorCuota)
        VALUES (p_cartera, numero, fecha_inicio, creador, IF(numero = cantidad, saldo, valor_cuota));
        SET saldo = saldo - valor_cuota;
    END WHILE;

    OPEN abonos;
    replay: LOOP
        FETCH abonos INTO importe, fecha_abono;
        IF terminado THEN
            LEAVE replay;
        END IF;
        CALL distribuir_abono_en_cuotas_credito(importe, p_cartera, fecha_abono);
    END LOOP;
    CLOSE abonos;

    UPDATE mst_mov_credito
    SET totalActual = (
        SELECT COALESCE(SUM(totalActual), 0) FROM mst_mov_credito_cuotas WHERE id_cartera = p_cartera
    )
    WHERE id = p_cartera;
END//

DELIMITER ;
