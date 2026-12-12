-- CANDIDATO FASE 3. Aplicar solo en jds_carwash_test con la cuenta limitada.
-- Requiere 2026-12-04_inventario_integridad_schema.sql.
-- La fila mutex serializa ambos triggers; el caller conserva la transaccion.

DELIMITER $$

CREATE OR REPLACE TRIGGER inv_bodegas_AFTER_INSERT
AFTER INSERT ON inv_bodegas
FOR EACH ROW
BEGIN
    DECLARE v_init_lock TINYINT UNSIGNED DEFAULT NULL;

    SELECT id INTO v_init_lock
    FROM inv_stock_init_lock
    WHERE id = 1
    FOR UPDATE;

    IF v_init_lock IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Falta el bloqueo de inicializacion de existencias';
    END IF;

    INSERT INTO inv_mst_producto_existencias (
        id_producto, id_bodega, ult_mov, usuario_creacion, fecha_creacion
    )
    SELECT p.id, NEW.id, CONCAT('Creacion bodega ', NEW.nombre),
           NEW.usuario_creacion, NOW()
    FROM inv_mst_producto AS p
    WHERE p.id <> ''
    ON DUPLICATE KEY UPDATE id = inv_mst_producto_existencias.id;
END$$

CREATE OR REPLACE TRIGGER inv_mst_producto_AFTER_INSERT
AFTER INSERT ON inv_mst_producto
FOR EACH ROW
BEGIN
    DECLARE v_id INT DEFAULT 0;
    DECLARE v_init_lock TINYINT UNSIGNED DEFAULT NULL;

    SELECT id INTO v_init_lock
    FROM inv_stock_init_lock
    WHERE id = 1
    FOR UPDATE;

    IF v_init_lock IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Falta el bloqueo de inicializacion de existencias';
    END IF;

    IF NEW.tipo_producto = 2 THEN
        SELECT COUNT(0)
        INTO v_id
        FROM inv_mst_tipos_servicios
        WHERE nombre = 'Servicio producto';

        IF v_id = 0 THEN
            INSERT INTO inv_mst_tipos_servicios (
                nombre, descripcion, usuario_creacion, estado
            ) VALUES (
                'Servicio producto',
                'Servicios generados desde el modulo de productos',
                NEW.usuario_creacion,
                COALESCE((SELECT id FROM estado_registro WHERE estado = 'A'), 1)
            );
        END IF;

        SELECT COALESCE(id, 0)
        INTO v_id
        FROM inv_mst_tipos_servicios
        WHERE nombre = 'Servicio producto';

        INSERT INTO inv_mst_servicios (
            nombre, tipo_servicio, precio_general, descripcion,
            usuario_creacion, fecha_creacion, id_externo, estado
        ) VALUES (
            NEW.nombre,
            v_id,
            NEW.precioVenta,
            CONCAT(NEW.nombre2, '- ', NEW.nombre3),
            NEW.usuario_creacion,
            NOW(),
            NEW.id,
            COALESCE((SELECT id FROM estado_registro WHERE estado = 'A'), 1)
        );
    END IF;

    INSERT INTO inv_mst_producto_existencias (
        id_producto, id_bodega, ult_mov, usuario_creacion, fecha_creacion
    )
    SELECT NEW.id, b.id, 'Creacion Producto', NEW.usuario_creacion, NOW()
    FROM inv_bodegas AS b
    WHERE b.id IS NOT NULL
    ON DUPLICATE KEY UPDATE id = inv_mst_producto_existencias.id;
END$$

DELIMITER ;
