-- CANDIDATE ONLY. Not executed and does not replace installed routines.
-- Compare with SHOW CREATE PROCEDURE in the target database and obtain owner
-- approval before installing. Requires the same version gate as migration V2.
--
-- The caller must start a transaction, authorize the user/bodega, and commit
-- only after a successful result. This procedure deliberately contains no
-- START TRANSACTION, COMMIT, or ROLLBACK so it can participate in a PHP-owned
-- transaction. All tables it writes must be InnoDB.
--
-- This versioned candidate can be tested without replacing sp_cerrar_inventario.

DELIMITER $$

CREATE PROCEDURE sp_cerrar_inventario_candidate_20261203(
    IN _id_usuario INT,
    IN _id_bodega INT,
    IN nombre_inventario VARCHAR(45),
    IN descripcion_del_inventario TEXT,
    IN tipo_inventario INT
)
main_block: BEGIN
    DECLARE done INT DEFAULT FALSE;
    DECLARE v_id_producto VARCHAR(255);
    DECLARE v_cantidad DECIMAL(10,2);
    DECLARE v_referencia VARCHAR(255);
    DECLARE v_fecha_creacion DATETIME;
    DECLARE v_id_inventario INT;
    DECLARE v_cantidad_anterior DECIMAL(10,2);
    DECLARE v_cantidad_nueva DECIMAL(10,2);
    DECLARE v_ajuste DECIMAL(10,2);
    DECLARE v_existencia INT DEFAULT 0;
    DECLARE v_count INT DEFAULT 0;
    DECLARE v_locked_bodega INT DEFAULT NULL;
    DECLARE v_ult_mov TEXT;

    DECLARE cur CURSOR FOR
        SELECT cod_producto, cantidad, referencia
        FROM inv_inventario_ingreso_auxiliar
        WHERE cod_usuario = _id_usuario AND bodega = _id_bodega
        ORDER BY cod_producto, id;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = TRUE;

    IF COALESCE(_id_usuario, 0) <= 0 OR COALESCE(_id_bodega, 0) <= 0 THEN
        SELECT 104 AS _result, 'Usuario o bodega inválidos' AS msg;
        LEAVE main_block;
    END IF;

    SELECT id INTO v_locked_bodega
    FROM inv_bodegas
    WHERE id = _id_bodega AND estado = 1
    FOR UPDATE;

    IF v_locked_bodega IS NULL THEN
        SELECT 104 AS _result, 'La bodega no existe o no está activa' AS msg;
        LEAVE main_block;
    END IF;

    SELECT COUNT(*), MIN(fecha_creacion)
    INTO v_count, v_fecha_creacion
    FROM inv_inventario_ingreso_auxiliar
    WHERE cod_usuario = _id_usuario AND bodega = _id_bodega;

    IF v_count = 0 THEN
        SELECT 104 AS _result, 'No existen datos para ingresar' AS msg;
        LEAVE main_block;
    END IF;

    SELECT COUNT(*)
    INTO v_count
    FROM inv_inventario_ingreso_auxiliar
    WHERE cod_usuario = _id_usuario
      AND bodega = _id_bodega
      AND (cantidad IS NULL OR cantidad <= 0);

    IF v_count > 0 THEN
        SELECT 104 AS _result, 'Las cantidades del inventario deben ser mayores que cero' AS msg;
        LEAVE main_block;
    END IF;

    INSERT INTO inv_inventario (
        nombre, descripcion, id_tipo, estado, fechaCreacion, fechaAplicacion, usuario
    ) VALUES (
        nombre_inventario, descripcion_del_inventario, tipo_inventario, 'APL',
        v_fecha_creacion, CURDATE(), _id_usuario
    );
    SET v_id_inventario = LAST_INSERT_ID();
    SET v_ult_mov = CONCAT('inventario # ', v_id_inventario, ' por el usuario: ', _id_usuario);

    SET done = FALSE;
    OPEN cur;

    read_loop: LOOP
        FETCH cur INTO v_id_producto, v_cantidad, v_referencia;
        IF done THEN
            LEAVE read_loop;
        END IF;

        SELECT COUNT(*)
        INTO v_existencia
        FROM inv_mst_producto_existencias
        WHERE id_producto = v_id_producto AND id_bodega = _id_bodega;

        IF v_existencia > 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Existencias duplicadas para producto y bodega';
        END IF;

        IF v_existencia = 1 THEN
            SELECT cant_actual
            INTO v_cantidad_anterior
            FROM inv_mst_producto_existencias
            WHERE id_producto = v_id_producto AND id_bodega = _id_bodega
            FOR UPDATE;

            IF tipo_inventario = 2 THEN
                SET v_ajuste = v_cantidad;
                SET v_cantidad_nueva = v_cantidad_anterior + v_ajuste;
            ELSE
                SET v_ajuste = v_cantidad - v_cantidad_anterior;
                SET v_cantidad_nueva = v_cantidad;
            END IF;

            UPDATE inv_mst_producto_existencias
            SET cant_actual = v_cantidad_nueva,
                ajustes = ajustes + v_ajuste,
                usuario_edicion = _id_usuario,
                fecha_actualizacion = NOW(),
                ult_mov = v_ult_mov
            WHERE id_producto = v_id_producto AND id_bodega = _id_bodega;
        ELSE
            SET v_cantidad_anterior = 0;
            SET v_ajuste = v_cantidad;
            SET v_cantidad_nueva = v_cantidad;

            INSERT INTO inv_mst_producto_existencias (
                id_producto, id_bodega, cant_inicial, cant_actual, stock,
                usuario_creacion, fecha_creacion, ult_mov
            ) VALUES (
                v_id_producto, _id_bodega, v_cantidad_nueva, v_cantidad_nueva,
                v_cantidad_nueva, _id_usuario, NOW(), v_ult_mov
            );
        END IF;

        INSERT INTO inv_inventario_ingreso_aplicado (
            cod_producto, cantidad, idInventario, referencia, usuario_creacion,
            fecha_creacion, estado, cantidadAnterios, cantidadAjuste
        ) VALUES (
            v_id_producto, v_cantidad, v_id_inventario, v_referencia, _id_usuario,
            NOW(), 1, v_cantidad_anterior, v_ajuste
        );
    END LOOP;

    CLOSE cur;

    DELETE FROM inv_inventario_ingreso_auxiliar
    WHERE cod_usuario = _id_usuario AND bodega = _id_bodega;

    SELECT 100 AS _result, 'Inventario aplicado correctamente' AS msg;
END$$

DELIMITER ;

-- sp_trasladar_Producto must remain disabled from application dispatch.
-- Do not create a replacement candidate for its immediate-transfer semantics:
-- it bypasses the BORRADOR -> EN_TRANSITO -> RECIBIDO lifecycle. Confirm all
-- direct database clients before any privilege change or routine retirement.
--
-- The historical return procedures also need further correction for direct
-- callers (notably return-quantity checks and error propagation). The updated
-- PHP services now authorize and lock the affected warehouse and invoke them
-- inside a PHP transaction, but this candidate intentionally does not replace
-- accounting-heavy return routines whose full target definitions are unknown.
