-- CANDIDATO FASE 3. DDL/procedure instalados en jds_carwash_test el 2026-12-04.
-- No desplegar en jds_carwash/produccion. Inspeccionar estado antes de re-ejecutar.
-- MariaDB 11.x. No reemplaza sp_cerrar_inventario ni abre/cierra transacciones.
-- El caller PHP debe autenticar al usuario, autorizar la bodega, iniciar una
-- transaccion si no existe una, llamar esta rutina y hacer COMMIT solo si
-- retorna _result = 100. Ante error debe hacer ROLLBACK.
--
-- Verificar SHOW CREATE TABLE y los nombres de constraints antes de cada DDL.
-- DDL implica commits; aplicar y validar cada sentencia por separado en ventana
-- aprobada. Las columnas nuevas quedan NULL para preservar filas historicas.

ALTER TABLE inv_inventario
    ADD COLUMN id_bodega BIGINT NULL,
    ADD COLUMN request_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN request_payload_hash BINARY(32) NULL,
    ADD UNIQUE KEY uq_inv_inventario_request_id (request_id);

ALTER TABLE inv_inventario_ingreso_aplicado
    ADD COLUMN id_bodega BIGINT NULL,
    ADD COLUMN cantidad_anterior DECIMAL(10,2) NULL,
    ADD COLUMN cantidad_posterior DECIMAL(10,2) NULL,
    ADD COLUMN tipo_operacion VARCHAR(12) NULL;

DELIMITER $$

CREATE OR REPLACE PROCEDURE sp_cerrar_inventario_candidate_20261203(
    IN p_request_id CHAR(36),
    IN p_request_payload_hash BINARY(32),
    IN p_id_usuario BIGINT,
    IN p_id_bodega BIGINT,
    IN p_nombre_inventario VARCHAR(45),
    IN p_descripcion TEXT,
    IN p_tipo_inventario INT
)
main_block: BEGIN
    DECLARE v_done BOOLEAN DEFAULT FALSE;
    DECLARE v_id_producto VARCHAR(255);
    DECLARE v_cantidad DECIMAL(10,2);
    DECLARE v_referencia VARCHAR(255);
    DECLARE v_fecha_creacion DATETIME;
    DECLARE v_id_inventario BIGINT DEFAULT NULL;
    DECLARE v_cantidad_anterior DECIMAL(10,2);
    DECLARE v_cantidad_posterior DECIMAL(10,2);
    DECLARE v_ajuste DECIMAL(10,2);
    DECLARE v_existing_count BIGINT DEFAULT 0;
    DECLARE v_pending_count BIGINT DEFAULT 0;
    DECLARE v_mismatch_count BIGINT DEFAULT 0;
    DECLARE v_missing_existence BOOLEAN DEFAULT FALSE;
    DECLARE v_locked_bodega BIGINT DEFAULT NULL;
    DECLARE v_existing_user BIGINT DEFAULT NULL;
    DECLARE v_existing_warehouse BIGINT DEFAULT NULL;
    DECLARE v_existing_type INT DEFAULT NULL;
    DECLARE v_existing_name VARCHAR(45) DEFAULT NULL;
    DECLARE v_existing_description TEXT DEFAULT NULL;
    DECLARE v_existing_state VARCHAR(3) DEFAULT NULL;
    DECLARE v_existing_payload_hash BINARY(32) DEFAULT NULL;
    DECLARE v_ult_mov TEXT;

    DECLARE cur CURSOR FOR
        SELECT cod_producto, SUM(cantidad), MAX(referencia)
        FROM inv_inventario_ingreso_auxiliar
        WHERE cod_usuario = p_id_usuario
          AND bodega = p_id_bodega
        GROUP BY cod_producto
        ORDER BY cod_producto;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = TRUE;

    IF p_request_id IS NULL
       OR p_request_id NOT REGEXP '^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$'
       OR p_request_payload_hash IS NULL
       OR COALESCE(p_id_usuario, 0) <= 0
       OR COALESCE(p_id_bodega, 0) <= 0
       OR COALESCE(TRIM(p_nombre_inventario), '') = ''
       OR p_tipo_inventario IS NULL
       OR p_tipo_inventario NOT IN (1, 2) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Usuario, bodega, request_id, nombre o tipo de inventario invalido';
    END IF;

    SELECT COUNT(*)
    INTO v_existing_count
    FROM inv_inventario
    WHERE request_id = p_request_id;

    IF v_existing_count > 0 THEN
        SELECT id, usuario, id_bodega, id_tipo, nombre, descripcion, estado,
               request_payload_hash
        INTO v_id_inventario, v_existing_user, v_existing_warehouse,
             v_existing_type, v_existing_name, v_existing_description,
             v_existing_state, v_existing_payload_hash
        FROM inv_inventario
        WHERE request_id = p_request_id
        FOR UPDATE;

        IF v_existing_user <> p_id_usuario
           OR v_existing_warehouse <> p_id_bodega
           OR v_existing_type <> p_tipo_inventario
           OR v_existing_name <> p_nombre_inventario
           OR NOT (v_existing_description <=> p_descripcion)
           OR NOT (v_existing_payload_hash <=> p_request_payload_hash)
           OR v_existing_state <> 'APL' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'request_id ya utilizado con datos incompatibles';
        END IF;

        SELECT COUNT(*)
        INTO v_pending_count
        FROM inv_inventario_ingreso_auxiliar
        WHERE cod_usuario = p_id_usuario
          AND bodega = p_id_bodega;

        IF v_pending_count > 0 THEN
            SELECT COUNT(*)
            INTO v_mismatch_count
            FROM (
                SELECT pending.cod_producto
                FROM (
                    SELECT cod_producto, SUM(cantidad) AS cantidad
                    FROM inv_inventario_ingreso_auxiliar
                    WHERE cod_usuario = p_id_usuario
                      AND bodega = p_id_bodega
                    GROUP BY cod_producto
                ) AS pending
                LEFT JOIN (
                    SELECT cod_producto, SUM(cantidad) AS cantidad
                    FROM inv_inventario_ingreso_aplicado
                    WHERE idInventario = v_id_inventario
                    GROUP BY cod_producto
                ) AS applied
                    ON applied.cod_producto = pending.cod_producto
                WHERE applied.cod_producto IS NULL
                   OR applied.cantidad <> pending.cantidad

                UNION ALL

                SELECT applied.cod_producto
                FROM (
                    SELECT cod_producto, SUM(cantidad) AS cantidad
                    FROM inv_inventario_ingreso_aplicado
                    WHERE idInventario = v_id_inventario
                    GROUP BY cod_producto
                ) AS applied
                LEFT JOIN (
                    SELECT cod_producto, SUM(cantidad) AS cantidad
                    FROM inv_inventario_ingreso_auxiliar
                    WHERE cod_usuario = p_id_usuario
                      AND bodega = p_id_bodega
                    GROUP BY cod_producto
                ) AS pending
                    ON pending.cod_producto = applied.cod_producto
                WHERE pending.cod_producto IS NULL
                   OR pending.cantidad <> applied.cantidad
            ) AS payload_differences;

            IF v_mismatch_count > 0 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_id reutilizado con productos o cantidades incompatibles';
            END IF;
        END IF;

        SELECT 100 AS _result, 'Inventario ya aplicado' AS msg,
               v_id_inventario AS idInventario;
        LEAVE main_block;
    END IF;

    SELECT id
    INTO v_locked_bodega
    FROM inv_bodegas
    WHERE id = p_id_bodega
      AND estado = 1
    FOR UPDATE;

    IF v_locked_bodega IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'La bodega no existe o no esta activa';
    END IF;

    -- Recheck after the warehouse lock: serializes retries for the same
    -- request/bodega when all callers follow the PHP transaction contract.
    SET v_existing_count = 1;
    BEGIN
        DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_existing_count = 0;
        SELECT id
        INTO v_id_inventario
        FROM inv_inventario
        WHERE request_id = p_request_id
        FOR UPDATE;
    END;

    IF v_existing_count > 0 THEN
        SELECT id, usuario, id_bodega, id_tipo, nombre, descripcion, estado,
               request_payload_hash
        INTO v_id_inventario, v_existing_user, v_existing_warehouse,
             v_existing_type, v_existing_name, v_existing_description,
             v_existing_state, v_existing_payload_hash
        FROM inv_inventario
        WHERE request_id = p_request_id
        FOR UPDATE;

        IF v_existing_user <> p_id_usuario
           OR v_existing_warehouse <> p_id_bodega
           OR v_existing_type <> p_tipo_inventario
           OR v_existing_name <> p_nombre_inventario
           OR NOT (v_existing_description <=> p_descripcion)
           OR NOT (v_existing_payload_hash <=> p_request_payload_hash)
           OR v_existing_state <> 'APL' THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'request_id ya utilizado con datos incompatibles';
        END IF;

        SELECT COUNT(*)
        INTO v_pending_count
        FROM inv_inventario_ingreso_auxiliar
        WHERE cod_usuario = p_id_usuario
          AND bodega = p_id_bodega;

        IF v_pending_count > 0 THEN
            SELECT COUNT(*)
            INTO v_mismatch_count
            FROM (
                SELECT pending.cod_producto
                FROM (
                    SELECT cod_producto, SUM(cantidad) AS cantidad
                    FROM inv_inventario_ingreso_auxiliar
                    WHERE cod_usuario = p_id_usuario
                      AND bodega = p_id_bodega
                    GROUP BY cod_producto
                ) AS pending
                LEFT JOIN (
                    SELECT cod_producto, SUM(cantidad) AS cantidad
                    FROM inv_inventario_ingreso_aplicado
                    WHERE idInventario = v_id_inventario
                    GROUP BY cod_producto
                ) AS applied
                    ON applied.cod_producto = pending.cod_producto
                WHERE applied.cod_producto IS NULL
                   OR applied.cantidad <> pending.cantidad

                UNION ALL

                SELECT applied.cod_producto
                FROM (
                    SELECT cod_producto, SUM(cantidad) AS cantidad
                    FROM inv_inventario_ingreso_aplicado
                    WHERE idInventario = v_id_inventario
                    GROUP BY cod_producto
                ) AS applied
                LEFT JOIN (
                    SELECT cod_producto, SUM(cantidad) AS cantidad
                    FROM inv_inventario_ingreso_auxiliar
                    WHERE cod_usuario = p_id_usuario
                      AND bodega = p_id_bodega
                    GROUP BY cod_producto
                ) AS pending
                    ON pending.cod_producto = applied.cod_producto
                WHERE pending.cod_producto IS NULL
                   OR pending.cantidad <> applied.cantidad
            ) AS payload_differences;

            IF v_mismatch_count > 0 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_id reutilizado con productos o cantidades incompatibles';
            END IF;
        END IF;

        SELECT 100 AS _result, 'Inventario ya aplicado' AS msg,
               v_id_inventario AS idInventario;
        LEAVE main_block;
    END IF;

    SELECT COUNT(*), MIN(fecha_creacion)
    INTO v_pending_count, v_fecha_creacion
    FROM inv_inventario_ingreso_auxiliar
    WHERE cod_usuario = p_id_usuario
      AND bodega = p_id_bodega;

    IF v_pending_count = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'No existen datos para ingresar';
    END IF;

    SELECT COUNT(*)
    INTO v_mismatch_count
    FROM inv_inventario_ingreso_auxiliar
    WHERE cod_usuario = p_id_usuario
      AND bodega = p_id_bodega
      AND (
          cantidad IS NULL
          OR (p_tipo_inventario = 1 AND cantidad < 0)
          OR (p_tipo_inventario = 2 AND cantidad = 0)
      );

    IF v_mismatch_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Cantidad invalida para conteo fisico o ajuste incremental';
    END IF;

    SELECT COUNT(*)
    INTO v_mismatch_count
    FROM (
        SELECT cod_producto, SUM(cantidad) AS cantidad
        FROM inv_inventario_ingreso_auxiliar
        WHERE cod_usuario = p_id_usuario
          AND bodega = p_id_bodega
        GROUP BY cod_producto
    ) AS grouped_pending
    WHERE p_tipo_inventario = 2
      AND grouped_pending.cantidad = 0;

    IF v_mismatch_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'El ajuste acumulado no puede ser cero';
    END IF;

    SELECT COUNT(*)
    INTO v_mismatch_count
    FROM inv_inventario_ingreso_auxiliar AS x
    LEFT JOIN inv_mst_producto AS p
        ON p.id = x.cod_producto
    LEFT JOIN inv_mst_producto_existencias AS e
        ON e.id_producto = x.cod_producto
       AND e.id_bodega = p_id_bodega
    WHERE x.cod_usuario = p_id_usuario
      AND x.bodega = p_id_bodega
      AND (p.id IS NULL OR p.tipo_producto = '2' OR e.id IS NULL);

    IF v_mismatch_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Producto sin existencia inicializada; resolver antes del cierre';
    END IF;

    INSERT INTO inv_inventario (
        nombre, descripcion, id_tipo, estado, fechaCreacion, fechaAplicacion,
        usuario, id_bodega, request_id, request_payload_hash
    ) VALUES (
        p_nombre_inventario, p_descripcion, p_tipo_inventario, 'APL',
        DATE(v_fecha_creacion), CURDATE(), p_id_usuario, p_id_bodega,
        p_request_id, p_request_payload_hash
    );

    SET v_id_inventario = LAST_INSERT_ID();
    SET v_ult_mov = CONCAT(
        'inventario # ', v_id_inventario, ' por el usuario: ', p_id_usuario
    );

    SET v_done = FALSE;
    OPEN cur;

    read_loop: LOOP
        FETCH cur INTO v_id_producto, v_cantidad, v_referencia;
        IF v_done THEN
            LEAVE read_loop;
        END IF;

        SET v_missing_existence = FALSE;
        BEGIN
            DECLARE CONTINUE HANDLER FOR NOT FOUND
                SET v_missing_existence = TRUE;

            SELECT cant_actual
            INTO v_cantidad_anterior
            FROM inv_mst_producto_existencias
            WHERE id_producto = v_id_producto
              AND id_bodega = p_id_bodega
            FOR UPDATE;
        END;

        IF v_missing_existence THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'La existencia desaparecio durante el cierre';
        END IF;

        IF p_tipo_inventario = 2 THEN
            SET v_ajuste = v_cantidad;
            SET v_cantidad_posterior = v_cantidad_anterior + v_ajuste;
            IF v_ajuste = 0 OR (v_ajuste < 0 AND v_cantidad_posterior < 0) THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'El ajuste no puede ser cero ni generar un saldo negativo';
            END IF;
        ELSE
            SET v_cantidad_posterior = v_cantidad;
            SET v_ajuste = v_cantidad_posterior - v_cantidad_anterior;
        END IF;

        UPDATE inv_mst_producto_existencias
        SET cant_actual = v_cantidad_posterior,
            ajustes = ajustes + v_ajuste,
            usuario_edicion = p_id_usuario,
            fecha_actualizacion = NOW(),
            ult_mov = v_ult_mov
        WHERE id_producto = v_id_producto
          AND id_bodega = p_id_bodega;

        INSERT INTO inv_inventario_ingreso_aplicado (
            cod_producto, cantidad, idInventario, referencia,
            usuario_creacion, fecha_creacion, estado,
            cantidadAnterios, cantidadAjuste,
            id_bodega, cantidad_anterior, cantidad_posterior, tipo_operacion
        ) VALUES (
            v_id_producto, v_cantidad, v_id_inventario, v_referencia,
            p_id_usuario, NOW(), 1,
            v_cantidad_anterior, v_ajuste,
            p_id_bodega, v_cantidad_anterior, v_cantidad_posterior,
            IF(p_tipo_inventario = 1, 'CONTEO', 'AJUSTE')
        );
    END LOOP;

    CLOSE cur;

    DELETE FROM inv_inventario_ingreso_auxiliar
    WHERE cod_usuario = p_id_usuario
      AND bodega = p_id_bodega;

    SELECT 100 AS _result, 'Inventario aplicado correctamente' AS msg,
           v_id_inventario AS idInventario;
END$$

DELIMITER ;

-- No instalar este candidato hasta:
-- 1) aplicar/revisar las columnas anteriores,
-- 2) confirmar que PHP calcula SHA-256 binario sobre una representacion
--    canonica de cabecera y lineas, y lo recalcula en cada retry;
-- 3) desplegar un caller que controle la transaccion externa y recupere una
--    colision concurrente tras rollback, comparando el hash almacenado;
-- 4) confirmar la semantica de tipo 1/2 y la captura de cantidades cero.
-- El guardado PHP actual descarta cantidades <= 0; permitir conteo fisico cero
-- requiere un cambio coordinado posterior en InventarioService.
-- El hash persistido permite comparar retries incluso despues de eliminar la
-- precarga; la rutina no acepta un hash aportado sin validar por el cliente,
-- por lo que PHP debe calcularlo desde el payload normalizado autenticado.
