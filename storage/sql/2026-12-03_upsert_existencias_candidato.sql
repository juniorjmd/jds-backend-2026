-- CANDIDATO PENDIENTE DE APROBACION. NO EJECUTADO.
-- MariaDB 11.x. Comparar primero SHOW CREATE TRIGGER con la definicion del
-- destino. CREATE OR REPLACE sustituye el trigger; no desplegar sobre un
-- destino cuya definicion no haya sido revisada.
--
-- Prerrequisito: uq_inv_existencia_producto_bodega ya existe y los duplicados
-- fueron conciliados manualmente. No ejecutar este archivo como sustituto del
-- preflight ni junto con la migracion V2.
--
-- Duplicado esperado: la fila ya existe. Se conserva su saldo y acumuladores.
-- El BEFORE UPDATE existente actualiza fecha_actualizacion aun en el no-op;
-- validar si ese cambio de marca temporal es aceptable.

DELIMITER $$

CREATE OR REPLACE TRIGGER inv_bodegas_AFTER_INSERT
AFTER INSERT ON inv_bodegas
FOR EACH ROW
BEGIN
    INSERT INTO inv_mst_producto_existencias (
        id_producto, id_bodega, ult_mov, usuario_creacion
    )
    SELECT
        p.id, NEW.id, CONCAT('Creacion bodega ', NEW.nombre), NEW.usuario_creacion
    FROM inv_mst_producto AS p
    WHERE p.id <> ''
    ON DUPLICATE KEY UPDATE id = id;
END$$

CREATE OR REPLACE TRIGGER inv_mst_producto_AFTER_INSERT
AFTER INSERT ON inv_mst_producto
FOR EACH ROW
BEGIN
    DECLARE v_id INT DEFAULT 0;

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
        id_producto, id_bodega, ult_mov, usuario_creacion
    )
    SELECT
        NEW.id, b.id, 'Creacion Producto', NEW.usuario_creacion
    FROM inv_bodegas AS b
    WHERE b.id IS NOT NULL
    ON DUPLICATE KEY UPDATE id = id;
END$$

DELIMITER ;

-- No se reemplaza aqui sp_generar_movimientos_cuenta_inventario_compra:
-- su definicion instalada no esta versionada en los archivos SQL revisados.
-- Despues de capturar y revisar SHOW CREATE PROCEDURE, integrar la rama de
-- insercion con semantica aritmetica (no de inicializacion):
--
-- INSERT INTO inv_mst_producto_existencias
--     (id_producto, id_bodega, compras, cant_actual, ult_mov, ...)
-- VALUES
--     (..., cantidad_compra, cantidad_compra, ...)
-- ON DUPLICATE KEY UPDATE
--     compras = compras + cantidad_compra,
--     cant_actual = cant_actual + cantidad_compra,
--     ult_mov = movimiento_de_compra;
--
-- Los nombres/expresiones reales deben adaptarse a la rutina instalada y al
-- tipo de linea documental. No usar INSERT IGNORE: ocultaria errores distintos
-- de la colision esperada. Conservar costo, contabilidad y manejo de errores.
--
-- La recepcion nueva ya usa ensureProductExistence() con ON DUPLICATE KEY
-- UPDATE que no modifica el saldo, y luego un UPDATE aritmetico bloqueado.
-- Revisar el PHP antes del corte para confirmar exactamente ese flujo.
