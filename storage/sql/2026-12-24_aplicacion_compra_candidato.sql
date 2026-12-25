-- Candidato ORQ4-CODEX-008. Aplicar antes de compatibilidad, con escritores detenidos.
DELIMITER //
BEGIN NOT ATOMIC
    IF NOT (DATABASE() <=> {{ESQUEMA}}) OR @@hostname <> {{SERVIDOR}}
       OR @@port <> {{PUERTO}} OR @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Esquema incorrecto o transacción activa';
    END IF;
    IF (SELECT COUNT(*) FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'
          AND DEFINER = {{IDENTIDAD_QA}} AND SECURITY_TYPE = 'DEFINER'
          AND CHARACTER_SET_CLIENT = 'utf8mb4'
          AND ((ROUTINE_NAME = 'sp_aplicar_compra_idempotente'
                AND SHA2(ROUTINE_DEFINITION, 256) = '{{HUELLA_APLICACION}}'
                AND SQL_MODE = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'
                AND COLLATION_CONNECTION = 'utf8mb4_uca1400_ai_ci')
            OR (ROUTINE_NAME = 'sp_generar_movimientos_cuenta_inventario_compra'
                AND SHA2(ROUTINE_DEFINITION, 256) = '{{HUELLA_CONTABILIDAD_COMPRA}}'
                AND SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'
                AND COLLATION_CONNECTION = 'utf8mb4_unicode_520_ci'))) <> 2
       OR EXISTS (SELECT 1 FROM information_schema.ROUTINES
                  WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'sp_registrar_compra_bloqueada')
       OR EXISTS (SELECT 1 FROM mysql.procs_priv
                  WHERE Db = DATABASE() AND Routine_name = 'sp_registrar_compra_bloqueada') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las rutinas de compra difieren del respaldo o existe la rutina interna';
    END IF;
END//
DELIMITER ;

SET @compra_sql_mode = @@SESSION.sql_mode, @compra_charset = @@SESSION.character_set_client,
    @compra_collation = @@SESSION.collation_connection, @compra_results = @@SESSION.character_set_results;
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} PROCEDURE sp_generar_movimientos_cuenta_inventario_compra(
    IN p_documento INT
)
SQL SECURITY DEFINER
BEGIN
    DECLARE v_usuario, v_proveedor, v_vendedor, v_establecimiento, v_bodega INT;
    DECLARE v_cxp, v_cuenta_iva, v_caja, v_cuenta_rete, v_cuenta_descuento INT;
    DECLARE v_compra, v_pago BIGINT;
    DECLARE v_fecha DATE;
    DECLARE v_codigo VARCHAR(45);
    DECLARE v_total, v_iva, v_retencion, v_descuento, v_abono DECIMAL(16,2);
    DECLARE v_producto VARCHAR(100);
    DECLARE v_cantidad, v_precio, v_costo_anterior, v_existencia, v_costo DECIMAL(16,2);
    DECLARE v_fin BOOLEAN DEFAULT FALSE;
    DECLARE v_safe_updates BOOLEAN DEFAULT @@SESSION.sql_safe_updates;
    DECLARE inventario CURSOR FOR
        SELECT l.idProducto, SUM(l.cant_real_descontada),
               SUM(l.presioVenta * l.cant_real_descontada) / SUM(l.cant_real_descontada)
        FROM documentos_listado_productos l
        JOIN inv_mst_producto p ON p.id = l.idProducto AND p.tipo_producto <> 2
        WHERE l.orden = p_documento AND l.estado_linea_venta = 'A' AND l.cant_real_descontada > 0
        GROUP BY l.idProducto ORDER BY l.idProducto;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_fin = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        SET SESSION sql_safe_updates = v_safe_updates;
        RESIGNAL;
    END;

    SELECT usuario, cliente, cod_vendedor, establecimiento, idBodegaStock, fecha, idDocumentoFinal,
           idCCntCPagar, idCCntIvaCompra, idCCntCajaGeneral, idRetefuenteCompra, idDescuentoCompra,
           valorTotal, valorIVA, retefuente, descuento
      INTO v_usuario, v_proveedor, v_vendedor, v_establecimiento, v_bodega, v_fecha, v_codigo,
           v_cxp, v_cuenta_iva, v_caja, v_cuenta_rete, v_cuenta_descuento,
           v_total, v_iva, v_retencion, v_descuento
    FROM vw_documentos WHERE orden = p_documento;

    SELECT COALESCE(SUM(valorPagado), 0) INTO v_abono
    FROM documentos_pagos WHERE idDocumento = p_documento AND movimiento = 'I' AND idMedioDePago > 0;
    IF v_fin OR v_total < 0 OR v_abono < 0 OR v_abono > v_total
       OR NOT EXISTS (SELECT 1 FROM documentos_listado_productos
                      WHERE orden = p_documento AND estado_linea_venta = 'A' AND cant_real_descontada > 0)
       OR EXISTS (SELECT 1 FROM documentos_pagos d
                  LEFT JOIN vw_medios m ON m.id = d.idMedioDePago AND m.establecimiento = v_establecimiento
                  WHERE d.idDocumento = p_documento AND d.movimiento = 'I'
                    AND (d.idMedioDePago <= 0 OR d.valorPagado <= 0 OR m.id IS NULL)) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'Compra o abonos iniciales no válidos';
    END IF;

    SET SESSION sql_safe_updates = 0;
    INSERT INTO cnt_operaciones (usuario, fechaOperacion, fechaCreacion, nombre, descripcion,
                                  idDocumento, idPersona, vendedor, establecimiento)
    VALUES (v_usuario, NOW(), NOW(), CONCAT('Opr. auto. POS - Mov. Cnt. por pagar compra-Doc => ', v_codigo),
            CONCAT('Compra => ', v_codigo), p_documento, v_proveedor, v_vendedor, v_establecimiento);
    SET v_compra = LAST_INSERT_ID();

    INSERT INTO cnt_transacciones (descripcion, id_cuenta, valor_debito, valor_credito, fecha_transaccion,
                                    relacion_tabla, usuario, fecha_ingreso, cod_comprobante, origen_comprobante, cod_tercero)
    SELECT concepto, cuenta, debito, credito, v_fecha, 'documentos', v_usuario, NOW(), v_compra, 'venta', v_proveedor
    FROM (
        SELECT 'Cuentas por pagar' AS concepto, v_cxp AS cuenta, 0 AS debito, v_total AS credito
        UNION ALL SELECT 'Iva descontable', v_cuenta_iva, v_iva, 0 WHERE v_iva > 0
        UNION ALL SELECT 'Descuento en compra', v_cuenta_descuento, 0, v_descuento WHERE v_descuento > 0
        UNION ALL SELECT 'Retefuente', v_cuenta_rete, 0, v_retencion WHERE v_retencion > 0
        UNION ALL
        SELECT p.nombre, c.idCuentaContable, SUM(l.total_presioSinIVa), 0
        FROM documentos_listado_productos l
        JOIN inv_mst_producto p ON p.id = l.idProducto
        JOIN inv_categorias c ON c.id = p.idCategoria
        WHERE l.orden = p_documento AND l.estado_linea_venta = 'A' AND l.cant_real_descontada > 0
        GROUP BY p.id, p.nombre, c.idCuentaContable
    ) AS movimientos;

    IF v_abono > 0 THEN
        INSERT INTO cnt_operaciones (usuario, fechaOperacion, fechaCreacion, nombre, descripcion,
                                      idDocumento, idPersona, vendedor, establecimiento)
        VALUES (v_usuario, NOW(), NOW(), CONCAT('Opr. auto. POS - Mov. abono cuenta por pagar-Doc => ', v_codigo),
                CONCAT('Compra => ', v_codigo), p_documento, v_proveedor, v_vendedor, v_establecimiento);
        SET v_pago = LAST_INSERT_ID();
        INSERT INTO cnt_transacciones (descripcion, id_cuenta, valor_debito, valor_credito, fecha_transaccion,
                                        relacion_tabla, usuario, fecha_ingreso, cod_comprobante, origen_comprobante, cod_tercero)
        SELECT concepto, cuenta, debito, credito, v_fecha, 'documentos', v_usuario, NOW(), v_pago, 'COMPRA', v_proveedor
        FROM (
            SELECT 'Abono inicial a cxp' AS concepto, v_cxp AS cuenta, v_abono AS debito, 0 AS credito
            UNION ALL
            SELECT CONCAT('Abono por ', m.nombre), COALESCE(NULLIF(m.cuentaContable, 0), v_caja), 0, d.valorPagado
            FROM documentos_pagos d
            JOIN vw_medios m ON m.id = d.idMedioDePago AND m.establecimiento = v_establecimiento
            WHERE d.idDocumento = p_documento AND d.movimiento = 'I' AND d.idMedioDePago > 0
        ) AS movimientos;
    END IF;

    IF EXISTS (SELECT 1 FROM cnt_operaciones WHERE id IN (v_compra, v_pago) AND totalDebito <> totalCredito) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'La contabilización de la compra no cuadra';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM documento_iva_retenciones WHERE orden = p_documento) THEN
        INSERT INTO documento_iva_retenciones (orden) VALUES (p_documento);
    END IF;
    UPDATE documento_iva_retenciones SET IVA = v_iva, retencion = v_retencion WHERE orden = p_documento;
    IF v_iva > 0 THEN
        IF NOT EXISTS (SELECT 1 FROM resumen_iva_en_compra_y_venta WHERE mes = MONTH(v_fecha) AND anio = YEAR(v_fecha)) THEN
            INSERT INTO resumen_iva_en_compra_y_venta (fecha_creacion, mes, anio)
            VALUES (v_fecha, MONTH(v_fecha), YEAR(v_fecha));
        END IF;
        UPDATE resumen_iva_en_compra_y_venta SET valor_iva_compra = valor_iva_compra + v_iva,
               fecha_ultimo_insert_compra = v_fecha
        WHERE mes = MONTH(v_fecha) AND anio = YEAR(v_fecha);
        IF ROW_COUNT() <> 1 THEN
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'Resumen de IVA de compras ambiguo';
        END IF;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM documentos_compra_datos_productos_aux WHERE orden = p_documento) THEN
        OPEN inventario;
        registro: LOOP
            FETCH inventario INTO v_producto, v_cantidad, v_precio;
            IF v_fin THEN LEAVE registro; END IF;
            SELECT precioCompra INTO v_costo_anterior FROM inv_mst_producto WHERE id = v_producto FOR UPDATE;
            SELECT COALESCE(SUM(cant_actual), 0) INTO v_existencia
            FROM inv_mst_producto_existencias WHERE id_producto = v_producto FOR UPDATE;
            SET v_costo = CASE WHEN v_existencia <= 0 THEN v_precio
                ELSE ROUND((v_existencia * v_costo_anterior + v_cantidad * v_precio) / (v_existencia + v_cantidad), 2) END;
            INSERT INTO inv_mst_producto_existencias (id_producto, id_bodega, ult_mov, usuario_creacion, compras, cant_actual)
            VALUES (v_producto, v_bodega, 'Compra inicial', v_usuario, v_cantidad, v_cantidad)
            ON DUPLICATE KEY UPDATE compras = compras + VALUES(compras), cant_actual = cant_actual + VALUES(cant_actual);
            INSERT INTO documentos_compra_datos_productos_aux
                (producto, precioCompraInicial, cantidadInicial, cantInsertada, precioFinal, orden, bodega)
            VALUES (v_producto, v_costo_anterior, v_existencia, v_cantidad, v_costo, p_documento, v_bodega);
            UPDATE inv_mst_producto SET precioCompra = v_costo WHERE id = v_producto;
        END LOOP;
        CLOSE inventario;
    END IF;
    SET SESSION sql_safe_updates = v_safe_updates;
END//
DELIMITER ;

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET NAMES utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
DELIMITER //
-- El trigger ya posee el bloqueo exclusivo de la fila de documentos.
-- Esta rutina interna no se concede al runtime.
CREATE DEFINER={{DEFINER_OBJETOS_QA}} PROCEDURE sp_registrar_compra_bloqueada(
    IN p_documento INT, IN p_solicitud VARCHAR(128), IN p_huella CHAR(64),
    IN p_usuario INT, IN p_revision INT, IN p_edicion BOOLEAN, IN p_fecha_anterior DATE,
    OUT p_resultado INT, OUT p_mensaje VARCHAR(255)
)
SQL SECURITY DEFINER
aplicacion: BEGIN
    DECLARE v_existente INT;
    DECLARE v_huella CHAR(64);
    DECLARE v_estado VARCHAR(20);
    DECLARE v_bodega INT;
    DECLARE v_activa INT;
    DECLARE v_iva_anterior DECIMAL(16,2);
    DECLARE v_operacion BIGINT;
    DECLARE v_fin BOOLEAN DEFAULT FALSE;
    DECLARE v_safe_updates BOOLEAN DEFAULT @@SESSION.sql_safe_updates;
    DECLARE operaciones CURSOR FOR SELECT id FROM cnt_operaciones WHERE idDocumento = p_documento ORDER BY id;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_fin = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        SET SESSION sql_safe_updates = v_safe_updates;
        RESIGNAL;
    END;

    SET p_resultado = 100, p_mensaje = 'Compra aplicada';
    IF p_solicitud IS NULL OR TRIM(p_solicitud) = '' OR p_huella IS NULL
       OR LOWER(TRIM(p_huella)) NOT REGEXP '^[0-9a-f]{64}$'
       OR COALESCE(p_revision, 0) < 1 OR COALESCE(p_usuario, 0) <= 0 THEN
        SET p_resultado = 422, p_mensaje = 'Solicitud, huella, operador o revisión de compra inválidos';
        LEAVE aplicacion;
    END IF;
    SELECT id_documento, content_hash, estado INTO v_existente, v_huella, v_estado
    FROM documentos_compra_aplicaciones WHERE request_id = p_solicitud FOR UPDATE;
    IF v_existente IS NOT NULL THEN
        IF v_existente <> p_documento OR v_huella <> p_huella OR v_estado <> 'APLICADA' THEN
            SET p_resultado = 409, p_mensaje = 'La solicitud de compra ya está en uso';
        END IF;
        LEAVE aplicacion;
    END IF;
    SELECT MAX(content_hash) INTO v_huella FROM documentos_compra_aplicaciones
    WHERE id_documento = p_documento AND estado = 'APLICADA' FOR UPDATE;
    IF v_huella IS NOT NULL THEN
        IF v_huella <> p_huella OR p_edicion THEN
            SET p_resultado = 409, p_mensaje = 'La compra aplicada requiere reversión autorizada';
        END IF;
        LEAVE aplicacion;
    END IF;

    SELECT idBodegaStock INTO v_bodega FROM vw_documentos WHERE orden = p_documento;
    SELECT id INTO v_activa FROM inv_bodegas WHERE id = v_bodega AND estado = 1 FOR UPDATE;
    IF v_activa IS NULL THEN
        SET p_resultado = 422, p_mensaje = 'La bodega de compra no existe o no está activa';
        LEAVE aplicacion;
    END IF;
    SET SESSION sql_safe_updates = 0;
    INSERT INTO documentos_compra_aplicaciones (id_documento, revision, request_id, content_hash, estado, id_usuario)
    VALUES (p_documento, p_revision, p_solicitud, LOWER(TRIM(p_huella)), 'PENDIENTE', p_usuario);

    IF p_edicion THEN
        -- Solo conservar inventario legado si los efectos identificados coinciden con las líneas y la bodega.
        IF EXISTS (
            SELECT producto FROM (
                SELECT l.idProducto AS producto, SUM(l.cant_real_descontada) AS cantidad
                FROM documentos_listado_productos l JOIN inv_mst_producto p ON p.id = l.idProducto AND p.tipo_producto <> 2
                WHERE l.orden = p_documento AND l.estado_linea_venta = 'A' AND l.cant_real_descontada > 0
                GROUP BY l.idProducto
                UNION ALL
                SELECT a.producto, -SUM(a.cantInsertada)
                FROM documentos_compra_datos_productos_aux a WHERE a.orden = p_documento AND a.bodega = v_bodega
                GROUP BY a.producto
            ) AS comparacion GROUP BY producto HAVING SUM(cantidad) <> 0
        ) AND (EXISTS (SELECT 1 FROM documentos_compra_datos_productos_aux WHERE orden = p_documento)
               OR EXISTS (SELECT 1 FROM cnt_operaciones WHERE idDocumento = p_documento)) THEN
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'El inventario previo requiere conciliación y reversión autorizada';
        END IF;
        IF EXISTS (SELECT 1 FROM documentos_compra_datos_productos_aux WHERE orden = p_documento AND bodega <> v_bodega) THEN
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'La bodega contabilizada requiere reversión autorizada';
        END IF;

        SELECT COALESCE(SUM(t.valor_debito), 0) INTO v_iva_anterior
        FROM cnt_transacciones t JOIN cnt_operaciones o ON o.id = t.cod_comprobante
        WHERE o.idDocumento = p_documento AND t.descripcion = 'Iva descontable';
        IF v_iva_anterior > 0 THEN
            UPDATE resumen_iva_en_compra_y_venta SET valor_iva_compra = valor_iva_compra - v_iva_anterior
            WHERE mes = MONTH(p_fecha_anterior) AND anio = YEAR(p_fecha_anterior)
              AND valor_iva_compra >= v_iva_anterior;
            IF ROW_COUNT() <> 1 THEN
                SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'El IVA previo requiere conciliación';
            END IF;
        END IF;
        SET v_fin = FALSE;
        OPEN operaciones;
        retirar: LOOP
            FETCH operaciones INTO v_operacion;
            IF v_fin THEN LEAVE retirar; END IF;
            DELETE FROM cnt_transacciones WHERE cod_comprobante = v_operacion;
        END LOOP;
        CLOSE operaciones;
        DELETE FROM cnt_operaciones WHERE idDocumento = p_documento;
    ELSEIF EXISTS (SELECT 1 FROM cnt_operaciones WHERE idDocumento = p_documento)
       OR EXISTS (SELECT 1 FROM documentos_compra_datos_productos_aux WHERE orden = p_documento) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'La compra tiene efectos previos sin revisión';
    END IF;

    CALL sp_generar_movimientos_cuenta_inventario_compra(p_documento);
    UPDATE documentos_compra_aplicaciones SET estado = 'APLICADA', fecha_aplicacion = NOW()
    WHERE id_documento = p_documento AND revision = p_revision AND request_id = p_solicitud;
    SET SESSION sql_safe_updates = v_safe_updates;
END//

CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} PROCEDURE sp_aplicar_compra_idempotente(
    IN p_id_documento INT, IN p_request_id VARCHAR(128), IN p_content_hash CHAR(64),
    IN p_usuario INT, IN p_revision INT, OUT p_result INT, OUT p_message VARCHAR(255)
)
SQL SECURITY DEFINER
aplicacion: BEGIN
    DECLARE v_documento INT;
    IF COALESCE(p_id_documento, 0) <= 0 OR NOT @@in_transaction THEN
        SET p_result = 422, p_message = 'Se requiere documento y transacción de compra';
        LEAVE aplicacion;
    END IF;
    SELECT orden INTO v_documento FROM documentos
    WHERE orden = p_id_documento AND tipoDocumentoFinal = getIdContadorByName('comprobante_compras') FOR UPDATE;
    IF v_documento IS NULL THEN
        SET p_result = 404, p_message = 'Documento de compra inexistente';
        LEAVE aplicacion;
    END IF;
    CALL sp_registrar_compra_bloqueada(v_documento, NULLIF(TRIM(p_request_id), ''), LOWER(TRIM(p_content_hash)),
                                      p_usuario, COALESCE(p_revision, 1), FALSE, NULL, p_result, p_message);
END//
DELIMITER ;
SET SESSION sql_mode = @compra_sql_mode, character_set_client = @compra_charset,
    collation_connection = @compra_collation, character_set_results = @compra_results;
