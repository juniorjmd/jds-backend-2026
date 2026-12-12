-- Read-only reference: installed definitions from local WAMP.
-- Database: jds_carwash; server: 11.5.2-MariaDB; captured: 2026-12-03 22:41:17.
-- Source: SHOW CREATE PROCEDURE and SHOW CREATE TRIGGER.
-- Do not execute. Only the local DEFINER account attribute is omitted;
-- routine/trigger bodies and available SQL mode/collation metadata are retained.

-- SHOW CREATE PROCEDURE sp_generar_movimientos_cuenta_inventario_compra
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE PROCEDURE `sp_generar_movimientos_cuenta_inventario_compra`(IN p_idDocumento INT)
BEGIN
    DECLARE done INT DEFAULT FALSE; 
    DECLARE _idUsuario, id_resumen_iva , _idPersona , _id_hst_iva_rete INT;
    DECLARE  _idProducto VARCHAR(10);  
    DECLARE  _cant_real_descontada DECIMAL(10,2);  
    
    DECLARE _descuento_antes,  _iva_antes ,  _retencion_Antes DECIMAL(16,2); 
    DECLARE v_total_IVA_g , _presioVenta , _existencia , _precioCompra, _nuevo_costo , _porc_retefuente , totalDescuentoCompra  , _retefuente DECIMAL(16,2); 
    DECLARE v_total_presioSinIVa_g , v_total_venta_g DECIMAL(10,2); 
    
    DECLARE v_costo , _abono_inicial , _cant_actual DECIMAL(10,2); 
    declare _movimiento , _idCuentaContable ,   _id_existencia int ; 
    declare fechaDocumento date;
    declare   v_idCCntCxPagar,
              v_idCCntCPagar, 
              v_idCCnttIvaCompra,
              v_idCCntCajaGeneral ,
              v_idCuentaReteF ,
              v_id_cuenta_inventario ,
              cuentaRetefuente  ,  _establecimiento , _cod_vendedor,
              cuentaDescuento int;
    
    declare _idTercero int ; 
    declare _nombre_esta varchar(50) ; 
    declare _tipoDocumento , _id_bodega bigint ; 
     
    declare _idDocumentoFinal , _descripcion_esta , _nombre_producto   text ; 
    declare _caja int ; 
    
    
    DECLARE cur CURSOR FOR 
    SELECT coalesce(`cant_actual` , 0 ) , (presioSinIVa * cant_real_descontada ) , idProducto, nombre ,   cant_real_descontada , presioVenta , coalesce(`cant_actual` , 0 )    , precioCompra ,
       case when  coalesce(`cant_actual` , 0 )  <= 0 then presioVenta else
      cast( (( ( presioVenta * cant_real_descontada ) + (coalesce(`cant_actual` , 0 )  * precioCompra ) ) / ( coalesce(`cant_actual` , 0 )  + cant_real_descontada ))   
            AS DECIMAL(16, 2)) end 
            , idCuentaContable
    FROM  documentos_listado_productos 
      inner join vw_inv_mst_producto_existencias_resumen on vw_inv_mst_producto_existencias_resumen.id = documentos_listado_productos.idProducto
    WHERE   orden = p_idDocumento  and estado_linea_venta = 'A' ; 

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = TRUE;
    
    
    
    SET done = false;
      SET SQL_SAFE_UPDATES = 0;
      select porc_retefuente  , retefuente ,
      idCCntCPagar,  idCCntIvaCompra, idCCntCajaGeneral,  
            tipoDocumentoFinal , nombre , descripcion , idBodegaStock , 
                cliente ,  
             (totalFactura - valorIVA ) , valorIVA , totalFactura , usuario , idDocumentoFinal , caja , fecha ,
             idRetefuenteCompra , idDescuentoCompra , descuento ,  establecimiento , cod_vendedor
        into _porc_retefuente  , _retefuente , v_idCCntCxPagar, v_idCCnttIvaCompra,  v_idCCntCajaGeneral ,  
             _tipoDocumento , _nombre_esta , _descripcion_esta , _id_bodega , _idTercero ,
			  v_total_presioSinIVa_g , v_total_IVA_g, v_total_venta_g  , _idUsuario , _idDocumentoFinal , _caja , fechaDocumento ,
                cuentaRetefuente  , cuentaDescuento , totalDescuentoCompra ,  _establecimiento , _cod_vendedor
    FROM vw_documentos where orden = p_idDocumento;  
    
     
    -- operacion cuenta por pagar
        insert into cnt_operaciones ( 
               usuario, fechaOperacion, fechaCreacion, nombre, descripcion, idDocumento , idPersona, vendedor , establecimiento )
        values ( _idUsuario ,now() , now(), 
           concat( 'Opr. auto. POS - Mov. Cnt. por pagar compra','-Doc => ',_idDocumentoFinal ) ,
           concat('Documento creado desde Compras : ', _nombre_esta , '-', _descripcion_esta , '- Compra => ',_idDocumentoFinal)
           ,p_idDocumento , _idTercero, _cod_vendedor , _establecimiento  ) ;  
           
          select max(id)  into _movimiento  
          from cnt_operaciones where idDocumento =p_idDocumento;
      
    -- genera cuenta por pagar   
			insert into cnt_transacciones 
			( descripcion, id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero) 
			values
			( 'Cuentas por pagar' , v_idCCntCxPagar , 0 ,  v_total_venta_g , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero);
            
          if   totalDescuentoCompra  > 0 then
          -- cuentaDescuento , totalDescuentoCompra
            insert into cnt_transacciones 
			( descripcion, id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero) 
			values
			( 'Descuento en compra' , cuentaDescuento , 0 ,  totalDescuentoCompra , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero);
            end if     ;
         -- genera iva  
         /*
    DECLARE _descuento_antes,  _iva_antes ,  _retencion_Antes DECIMAL(16,2); _id_hst_iva_rete*/
         select count(0) into _id_hst_iva_rete from 
         documento_IVA_retenciones where orden = p_idDocumento;
         if _id_hst_iva_rete = 0 then
            insert into documento_IVA_retenciones (orden) values (p_idDocumento) ; 
         end if;
         select id , IVA , retencion into _id_hst_iva_rete , _iva_antes ,  _retencion_Antes from 
         documento_IVA_retenciones where orden = p_idDocumento;
         
         if v_total_IVA_g > 0 then 
         
 /*   select 'genera iva  ' ,   v_idCCnttIvaCompra  ,  v_total_IVA_g, 0 , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero;*/
            
			insert into cnt_transacciones 
			(descripcion,  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante  , cod_tercero) 
			values
			('Iva descontable', v_idCCnttIvaCompra  ,  v_total_IVA_g , 0 , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero );  
            -- -----------------------------------------------------------------------------------
            
					select count(0) into id_resumen_iva from 
					resumen_iva_en_compra_y_venta where 
					mes = month(fechaDocumento)  and  
					anio  =   year(fechaDocumento) ;
                    if id_resumen_iva  = 0 then
                       insert into resumen_iva_en_compra_y_venta (valor_iva_venta ,valor_iva_compra,fecha_creacion,mes ,anio) values (
                       0,0, fechaDocumento , month(fechaDocumento)  ,   year(fechaDocumento)               );
                    end if;
                    select id into id_resumen_iva from 
					resumen_iva_en_compra_y_venta where 
					mes = month(fechaDocumento)  and  
					anio  =   year(fechaDocumento) ;
                    
                    update resumen_iva_en_compra_y_venta set valor_iva_compra =   valor_iva_compra + v_total_IVA_g - _iva_antes ,
                    fecha_ultimo_insert_venta = fechaDocumento
                    where id = id_resumen_iva;
            -- -----------------------------------------------------------------------------------
            end if;
              -- genera compra (inventario) 
     /*     select 'genera compra  ' , v_idCuentaReteF  ,v_total_presioSinIVa_g , 0   , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero ;    */ 
		-- validar si el cliente tiene activo el cobro de retefuente en compra y si la base supera la minima
        -- _porc_retefuente  , _retefuente
        if _retefuente > 0 then
           insert into cnt_transacciones 
			( descripcion, id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero) 
			values
			(concat('Retefuente ',_porc_retefuente , '%' ) , cuentaRetefuente , 0   ,_retefuente  , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero );  
       end if     ;
           --   v_idCCntCajaGeneral ,  
        --    abono inicial 
            SELECT coalesce(sum(valorPagado),0)  into _abono_inicial FROM documentos_pagos where idDocumento = p_idDocumento; 
             -- genera cuenta por pagar  
           --   select 'abono inicial ' ,_abono_inicial;
             if _abono_inicial > 0 then
             
               -- operacion cuenta por pagar
				insert into cnt_operaciones ( 
					   usuario, fechaOperacion, fechaCreacion, nombre, descripcion, idDocumento , idPersona, vendedor , establecimiento )
				values ( _idUsuario ,now() , now(), 
				   concat( 'Opr. auto. POS - Mov. abono cuenta por pagar','-Doc => ',_idDocumentoFinal ) ,
				   concat('Documento creado desde Compras : ', _nombre_esta , '-', _descripcion_esta , '- Compra => ',_idDocumentoFinal)
				   ,p_idDocumento , _idTercero, _cod_vendedor , _establecimiento  ) ;  
				   
				  select max(id)  into _movimiento  
				  from cnt_operaciones where idDocumento =p_idDocumento;
             
				insert into cnt_transacciones 
				(descripcion,  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
				relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero) 
				values
				('Abono inicial a cxp', v_idCCntCxPagar ,_abono_inicial ,  0 , now()  , 
				'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero); 
                
                
       -- debes crear la cuenta por pagar en la tabla de cuentas por pagar y generar tambien los pagos iniciales, 
                insert into cnt_transacciones 
				( descripcion ,  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
				relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero)   
                SELECT concat('Abono por ',nombreMedioDePago ) , case cuentaContable when 0 then v_idCCntCajaGeneral else cuentaContable end ,0 ,
                 _abono_inicial  ,  curdate() , 'documentos' ,   _idUsuario  , curdate() ,   _movimiento
                 , 'COMPRA' ,   _idTercero  
                FROM vw_documentos_pagos    where idDocumento = p_idDocumento ;  
            end if;
            
    -- Open the cursor  
                 delete from documentos_compra_datos_productos_aux where orden =  p_idDocumento;
    OPEN cur;

    read_loop: LOOP
        FETCH cur INTO _cant_actual , v_total_presioSinIVa_g ,  _idProducto,_nombre_producto , _cant_real_descontada , 
        _presioVenta , _existencia   , _precioCompra , _nuevo_costo , v_id_cuenta_inventario;
        IF done THEN
            LEAVE read_loop;
        END IF;  
        
        -- documentos_compra_datos_productos_aux tabla donde se guardan los valores iniciales antes de ingresar el producto
        -- para que si mas adelante estos se modifican el producto regresa a sus valores iniciales y se le agregan los nuevos
       set _id_existencia = 0; 
       -- _id_bodega _id_existencia
       select count(0) into _id_existencia from  inv_mst_producto_existencias where  id_producto = _idProducto and 
       id_bodega  = _id_bodega ; 
        -- debes validar que exista existencia en la bodega a la que estas apuntando, esta debe ser extraida utilizando el establecimiento
       -- si no existe debes crear el registro en existencia  
       if _id_existencia = 0 then
	       insert into inv_mst_producto_existencias(id_producto , id_bodega  ,ult_mov , usuario_creacion ,
           cant_inicial , compras , cant_actual) values ( _idProducto ,
           _id_bodega , 'Compra inicial' , _idUsuario , _cant_actual ,_cant_real_descontada , _cant_real_descontada 
           );
		else         
      -- debes actualizar la existencia del nuevo producto 
         select id into _id_existencia from  inv_mst_producto_existencias where  id_producto = _idProducto and 
        id_bodega  = _id_bodega ; 
          update inv_mst_producto_existencias set 
          compras = compras + _cant_real_descontada , 
          cant_actual= cant_actual + _cant_real_descontada 
          where id = _id_existencia ;  
	   end if;
       
       
       insert into documentos_compra_datos_productos_aux
       (producto, precioCompraInicial, cantidadInicial, cantInsertada, precioFinal, orden, bodega)
       values (_idProducto , _precioCompra , 0 , _cant_real_descontada , _nuevo_costo, p_idDocumento , _id_bodega   );
       
       
       
       insert into cnt_transacciones 
			( descripcion ,  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero) 
			values
			( _nombre_producto ,  v_id_cuenta_inventario  ,v_total_presioSinIVa_g , 0   , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero );  
      
       update inv_mst_producto set precioCompra = _nuevo_costo 
       where id = _idProducto; 
    
    END LOOP;

    -- Close the cursor
    CLOSE cur;  
    SET SQL_SAFE_UPDATES = 1; 
END$$
DELIMITER ;

-- SHOW CREATE PROCEDURE sp_cerrar_inventario
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE PROCEDURE `sp_cerrar_inventario`(
    IN _id_usuario INT,
    IN _id_bodega INT,
    IN nombre_inventario VARCHAR(45),
    IN descripcion_del_inventario TEXT,
    IN tipo_inventario INT
)
BEGIN
    DECLARE done INT DEFAULT FALSE;
    DECLARE v_id_producto VARCHAR(255);
    DECLARE v_cantidad DECIMAL(10,2);
    DECLARE v_referencia VARCHAR(255);
    DECLARE v_fecha_creacion DATETIME;
    DECLARE v_id_inventario INT;
    DECLARE v_cantidad_anterior DECIMAL(10,2);
    DECLARE v_ajuste DECIMAL(10,2);
    DECLARE v_existencia INT;
    DECLARE v_count INT;
    Declare _ult_mov text ; 

    DECLARE cur CURSOR FOR
        SELECT cod_producto, cantidad, referencia
        FROM inv_inventario_ingreso_auxiliar
        WHERE cod_usuario = _id_usuario AND bodega = _id_bodega;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = TRUE;

    main_block: BEGIN
        -- Obtener la menor fecha de creación
        SELECT MIN(fecha_creacion)
        INTO v_fecha_creacion
        FROM inv_inventario_ingreso_auxiliar
        WHERE cod_usuario = _id_usuario AND bodega = _id_bodega;

        -- Validar si existen datos a ingresar
        SELECT COUNT(*)
        INTO v_count
        FROM inv_inventario_ingreso_auxiliar
        WHERE cod_usuario = _id_usuario AND bodega = _id_bodega;

        IF v_count = 0 THEN
            SELECT  104 AS _result , 'No existen datos para ingresar' AS msg;
            LEAVE main_block;
        END IF;

        -- Crear el registro en la tabla inv_inventario
        INSERT INTO inv_inventario (nombre, descripcion, id_tipo, estado, fechaCreacion, fechaAplicacion ,usuario)
        VALUES (nombre_inventario, descripcion_del_inventario, tipo_inventario, 'APL', v_fecha_creacion, CURDATE() , _id_usuario );

        -- Obtener el ID del inventario recién creado
        SET v_id_inventario = LAST_INSERT_ID();

    set _ult_mov = concat("inventario # " , v_id_inventario , " por el usuario :  " , _id_usuario ) ; 
        -- Abrir el cursor
        OPEN cur;

        read_loop: LOOP
            FETCH cur INTO v_id_producto, v_cantidad, v_referencia;
            IF done THEN
                LEAVE read_loop;
            END IF;

            -- Verificar si el producto ya tiene existencias en la bodega
            SELECT COUNT(*)
            INTO v_existencia
            FROM inv_mst_producto_existencias
            WHERE id_producto = v_id_producto AND id_bodega = _id_bodega;

            IF v_existencia > 0 THEN
                -- Obtener la cantidad anterior si existe el producto
                SELECT cant_actual
                INTO v_cantidad_anterior
                FROM inv_mst_producto_existencias
                WHERE id_producto = v_id_producto AND id_bodega = _id_bodega; 
                IF tipo_inventario = 2 THEN
                    -- Suma a la cantidad actual
                    SET v_ajuste = v_cantidad;
                    SET v_cantidad_anterior = v_cantidad_anterior + v_ajuste;
                ELSE
                    -- Reemplazo de la cantidad actual
                    SET v_ajuste = v_cantidad - v_cantidad_anterior;
                    SET v_cantidad_anterior = v_cantidad;
                END IF;

                -- Actualizar en la tabla de existencias
                UPDATE inv_mst_producto_existencias
                SET cant_actual = v_cantidad_anterior, 
					ajustes = ajustes + v_ajuste , 
                    usuario_edicion = _id_usuario,
                    fecha_actualizacion = NOW() ,
                    ult_mov =  _ult_mov
                WHERE id_producto = v_id_producto AND id_bodega = _id_bodega;
            ELSE
                -- Si no existe, insertar en la tabla de existencias
                INSERT INTO inv_mst_producto_existencias (
                    id_producto, id_bodega, cant_inicial, cant_actual, stock, usuario_creacion, fecha_creacion,ult_mov
                ) VALUES (
                    v_id_producto, _id_bodega , v_cantidad, v_cantidad,v_cantidad, _id_usuario, NOW(),  _ult_mov
                );
                SET v_cantidad_anterior = v_cantidad;
            END IF;

            -- Insertar en la tabla inv_inventario_ingreso_aplicado
            INSERT INTO inv_inventario_ingreso_aplicado (
                cod_producto, cantidad, idInventario, referencia, usuario_creacion, fecha_creacion, estado, cantidadAnterios, cantidadAjuste
            ) VALUES (
                v_id_producto, v_cantidad, v_id_inventario, v_referencia, _id_usuario, NOW(), 1, v_cantidad_anterior, v_ajuste
            );

        END LOOP;
			delete
			FROM inv_inventario_ingreso_auxiliar
			WHERE cod_usuario = _id_usuario AND bodega = _id_bodega;
        CLOSE cur;

        -- Devolver resultado exitoso
        SELECT 100 AS _result;

    END main_block;
END$$
DELIMITER ;

-- SHOW CREATE PROCEDURE sp_trasladar_Producto
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE PROCEDURE `sp_trasladar_Producto`(
    IN p_id_bodega_origen BIGINT,
    IN p_id_bodega_destino BIGINT,
    IN p_id_producto VARCHAR(10),
    IN p_cantidad DECIMAL(10, 2),
    IN p_id_usuario BIGINT
)
BEGIN
    DECLARE v_cant_actual_origen DECIMAL(10, 2);
    DECLARE v_cant_actual_destino DECIMAL(10, 2);
    DECLARE v_existe_bodega_origen INT;
    DECLARE v_existe_bodega_destino INT;
    DECLARE v_existe_producto_destino INT;
    DECLARE v_errorCode INT;
    DECLARE v_errorMessage VARCHAR(255);
    DECLARE v_resultado VARCHAR(255);

    -- Manejo de errores
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        -- Obtener el código de error y el mensaje de error
        GET DIAGNOSTICS CONDITION 1 v_errorCode = MYSQL_ERRNO, v_errorMessage = MESSAGE_TEXT;
        -- Formatear el mensaje de error en JSON
        SET v_resultado = CONCAT('{ "estado" : "error", "codigo" : ', v_errorCode, ', "mensaje" : "', v_errorMessage, '" }');
        SELECT v_resultado AS obj;
    END;

    -- Validación de la existencia de bodegas y producto
    bodega_validacion: BEGIN
        -- Verificar existencia de la bodega de origen
        SELECT COUNT(*) INTO v_existe_bodega_origen
        FROM bodegas
        WHERE id = p_id_bodega_origen;

        IF v_existe_bodega_origen = 0 THEN
            SET v_resultado = '{ "estado" : "error", "codigo" : 102, "mensaje" : "Bodega de origen no existe" }';
            SELECT v_resultado AS obj;
            LEAVE bodega_validacion;
        END IF;

        -- Verificar existencia de la bodega de destino
        SELECT COUNT(*) INTO v_existe_bodega_destino
        FROM bodegas
        WHERE id = p_id_bodega_destino;

        IF v_existe_bodega_destino = 0 THEN
            SET v_resultado = '{ "estado" : "error", "codigo" : 103, "mensaje" : "Bodega de destino no existe" }';
            SELECT v_resultado AS obj;
            LEAVE bodega_validacion;
        END IF;

        -- Verificar existencia suficiente en la bodega de origen
        SELECT cant_actual INTO v_cant_actual_origen
        FROM inv_mst_producto_existencias
        WHERE id_producto = p_id_producto AND id_bodega = p_id_bodega_origen;

        IF v_cant_actual_origen < p_cantidad THEN
            SET v_resultado = '{ "estado" : "error", "codigo" : 101, "mensaje" : "Cantidad insuficiente en bodega de origen" }';
            SELECT v_resultado AS obj;
            LEAVE bodega_validacion;
        END IF;

        -- Actualizar existencias en la bodega de origen (disminuir)
        UPDATE inv_mst_producto_existencias
        SET 
            cant_actual = cant_actual - p_cantidad,
            trasladoOut = trasladoOut + p_cantidad,
            fecha_actualizacion = NOW(),
            usuario_edicion = p_id_usuario
        WHERE id_producto = p_id_producto AND id_bodega = p_id_bodega_origen;

        -- Verificar si el producto ya existe en la bodega de destino
        SELECT COUNT(*) INTO v_existe_producto_destino
        FROM inv_mst_producto_existencias
        WHERE id_producto = p_id_producto AND id_bodega = p_id_bodega_destino;

        IF v_existe_producto_destino > 0 THEN
            -- Si el producto ya existe en la bodega de destino, actualizar las existencias
            UPDATE inv_mst_producto_existencias
            SET 
                cant_actual = cant_actual + p_cantidad,
                trasladoIn = trasladoIn + p_cantidad,
                fecha_actualizacion = NOW(),
                usuario_edicion = p_id_usuario
            WHERE id_producto = p_id_producto AND id_bodega = p_id_bodega_destino;
        ELSE
            -- Si el producto no existe en la bodega de destino, insertarlo
            INSERT INTO inv_mst_producto_existencias (
                id_producto, id_bodega, cant_inicial, compras, ventas, devoluciones, remisiones, cant_actual, stock, usuario_creacion, usuario_edicion, fecha_creacion, fecha_actualizacion, ult_mov, trasladoIn
            ) VALUES (
                p_id_producto, p_id_bodega_destino, 0.00, 0.00, 0.00, 0.00, 0.00, p_cantidad, p_cantidad, p_id_usuario, NULL, NOW(), NOW(), 'Traslado inicial', p_cantidad
            );
        END IF;

        -- Indicar que todo fue correcto
        SET v_resultado = '{ "estado" : "ok", "codigo" : 100, "mensaje" : "Traslado realizado correctamente" }';
        SELECT v_resultado AS obj;
    END bodega_validacion;
END$$
DELIMITER ;

-- SHOW CREATE PROCEDURE sp_devolver_producto
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE PROCEDURE `sp_devolver_producto`( in _id_linea_devolucion int)
BEGIN
  declare existenciaId int ;
  declare cntDevolucion decimal(10 , 2 );  
     DECLARE errorCode INT;
    DECLARE errorMessage VARCHAR(255); 
       -- Manejo de errores
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        -- Obtener el código de error y el mensaje de error
        GET DIAGNOSTICS CONDITION 1 errorCode = MYSQL_ERRNO, errorMessage = MESSAGE_TEXT;
        -- Formatear el mensaje de error en JSON 
        select errorCode as _result , errorMessage as msg ; 
    END;   
    
    
  SELECT   cant_real_descontada , id_existencia
  into cntDevolucion , existenciaId
 FROM documentos_listado_productos where id  = _id_linea_devolucion ;
  
  
  update inv_mst_producto_existencias
  set   cant_actual = cant_actual + cntDevolucion  , 
  ventas = ventas - cntDevolucion
      
  where id = existenciaId ; 
  
  
  delete  FROM documentos_listado_productos where id  = _id_linea_devolucion ;
  
  select 100 as _result ,  'ok' as msg;
END$$
DELIMITER ;

-- SHOW CREATE PROCEDURE sp_devolver_producto_cotizacion
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE PROCEDURE `sp_devolver_producto_cotizacion`( in _id_linea_devolucion int)
BEGIN
  declare existenciaId int ;
  declare cntDevolucion decimal(10 , 2 );  
     DECLARE errorCode INT;
    DECLARE errorMessage VARCHAR(255); 
       -- Manejo de errores
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        -- Obtener el código de error y el mensaje de error
        GET DIAGNOSTICS CONDITION 1 errorCode = MYSQL_ERRNO, errorMessage = MESSAGE_TEXT;
        -- Formatear el mensaje de error en JSON 
        select errorCode as _result , errorMessage as msg ; 
    END;   
    
    
  SELECT   cant_real_descontada , id_existencia
  into cntDevolucion , existenciaId
 FROM documentos_listado_productos where id  = _id_linea_devolucion ;
  
  
  update inv_mst_producto_existencias
  set   cant_actual = cant_actual + cntDevolucion  , 
  ventas = ventas - cntDevolucion 
  where id = existenciaId ; 
   
  
  select 100 as _result ,  'ok' as msg;
END$$
DELIMITER ;

-- SHOW CREATE PROCEDURE sp_devolver_producto_devolucion
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE PROCEDURE `sp_devolver_producto_devolucion`( in _id_linea_devolucion int , in _cnt  DECIMAL(16,2) )
BEGIN
  declare existenciaId int ;
  declare cntDevolucion decimal(10 , 2 );  
     DECLARE errorCode INT;
    DECLARE errorMessage VARCHAR(255); 
       -- Manejo de errores
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        -- Obtener el código de error y el mensaje de error
        GET DIAGNOSTICS CONDITION 1 errorCode = MYSQL_ERRNO, errorMessage = MESSAGE_TEXT;
        -- Formatear el mensaje de error en JSON 
        select errorCode as _result , errorMessage as msg ; 
    END;   
    
    
  SELECT   cant_real_descontada , id_existencia
  into cntDevolucion , existenciaId
 FROM documentos_listado_productos where id  = _id_linea_devolucion ;
  
  update documentos_listado_productos 
  set cant_real_descontada = cant_real_descontada - _cnt
   where id  = _id_linea_devolucion ;
  
  update inv_mst_producto_existencias
  set   cant_actual = cant_actual + _cnt  , 
  ventas = ventas - _cnt ,
  devoluciones = devoluciones + _cnt
  where id = existenciaId ; 
   
  
  select 100 as _result ,  'ok' as msg;
END$$
DELIMITER ;

-- SHOW CREATE PROCEDURE sp_devolver_producto_nota_debito
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE PROCEDURE `sp_devolver_producto_nota_debito`( in _id_linea_devolucion int , in _cnt  DECIMAL(16,2) )
BEGIN
  declare existenciaId , _movimiento int ;
  declare cntDevolucion decimal(10 , 2 );  
     DECLARE errorCode INT;
   declare  _nombre_esta ,  _descripcion_esta ,  _idDocumentoFinal text;
    declare    v_idCCntCxPagar, v_idCCnttIvaCompra,  v_idCCntCajaGeneral ,  v_idCCntCompra , _idTercero , p_idDocumento, _idUsuario int;
              
    DECLARE errorMessage VARCHAR(255); 
    declare _total , _iva , _total_S_iva decimal(16,2) ;
       -- Manejo de errores
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        -- Obtener el código de error y el mensaje de error
        GET DIAGNOSTICS CONDITION 1 errorCode = MYSQL_ERRNO, errorMessage = MESSAGE_TEXT;
        -- Formatear el mensaje de error en JSON 
        select errorCode as _result , errorMessage as msg ; 
    END;   
    
   
    
   SELECT ( (presioVenta - IVA ) *  _cnt  ) as total_sin_iva , 
   ( ( IVA ) *   _cnt   ) as total_iva , 
   ( (presioVenta ) *  _cnt   )  total  , cant_real_descontada , id_existencia , orden
  into   _total_S_iva , _iva , _total ,
  cntDevolucion , existenciaId , p_idDocumento
 FROM documentos_listado_productos where id  = _id_linea_devolucion ;
  
    select  idCCntCPagar,  idCCntIvaCompra, idCCntCajaGeneral, idCCntCompras ,
                cliente  , nombre , descripcion ,idDocumentoFinal , usuario  
        into  v_idCCntCxPagar, v_idCCnttIvaCompra,  v_idCCntCajaGeneral ,  v_idCCntCompra ,
        _idTercero ,
         _nombre_esta ,  _descripcion_esta ,  _idDocumentoFinal , _idUsuario
    FROM vw_documentos where orden = p_idDocumento;  
    
    
          select coalesce(max(id), 0 )  into _movimiento  
          from cnt_operaciones where idDocumento =p_idDocumento and nombre like '%Nota Debito%';
          select _movimiento;
          if _movimiento = 0 then
            -- select 'operacion cuenta por pagar'
				insert into cnt_operaciones ( 
					   usuario, fechaOperacion, fechaCreacion, nombre, descripcion, idDocumento , idPersona)
				values ( _idUsuario ,now() , now(), 
				   concat( 'Opr. auto. POS - Mov. inventario Nota Debito','-Doc => ',_idDocumentoFinal ) ,
				   concat('Documento creado desde Nota Debito : ', _nombre_esta , '-', _descripcion_esta , '- Compra => ',_idDocumentoFinal)
				   ,p_idDocumento , _idTercero ) ;  
                     select max(id)  into _movimiento  
					from cnt_operaciones where idDocumento =p_idDocumento and nombre like '%Nota Debito%';
           
           end if;
           
           	insert into cnt_transacciones 
			(  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero) 
			values
			( v_idCCntCxPagar , _total ,  0 , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero);
            
           
        --  _total_S_iva , _iva , _total     
			insert into cnt_transacciones 
			(  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante  , cod_tercero) 
			values
			( v_idCCnttIvaCompra  , 0, _iva , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'nota_credito' , _idTercero );  
            
         /*   insert into cnt_transacciones 
			(  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero) 
			values
			( v_idCCntCompra  ,0, _total_S_iva  , now()  , 
			'documentos',   _idUsuario ,  now() , _movimiento ,'venta' , _idTercero );  */
           insert into cnt_transacciones 
			(  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante , cod_tercero) 
			SELECT idCuentaContable , 0 , (     presioSinIVa * cant_real_descontada )  , now() 
            , 'documentos',   _idUsuario ,  now() , _movimiento ,'nota_credito' , _idTercero
				FROM  documentos_listado_productos 
				  left join vw_inv_mst_producto_existencias_resumen 
				  on vw_inv_mst_producto_existencias_resumen.id = documentos_listado_productos.idProducto
			  WHERE   orden = p_idDocumento   and estado_linea_venta = 'D' ;
  
  update documentos_listado_productos 
  set cant_real_descontada = cant_real_descontada - _cnt
   where id  = _id_linea_devolucion ; 
  
   select * from  documentos_listado_productos  
   where id  = _id_linea_devolucion ; 
   
   
  update inv_mst_producto_existencias
  set   cant_actual = cant_actual - _cnt  , 
  compras = compras - _cnt ,
  reversiones = reversiones + _cnt
  where id = existenciaId ; 
   
  
  select 100 as _result ,  'ok' as msg;
END$$
DELIMITER ;

-- SHOW CREATE TRIGGER inv_mst_producto_AFTER_INSERT
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE TRIGGER `inv_mst_producto_AFTER_INSERT` AFTER INSERT ON `inv_mst_producto` FOR EACH ROW BEGIN
  declare _id int;  
   
   if new.tipo_producto = 2 then
       select count(0 )  into _id from inv_mst_tipos_servicios where nombre = 'Servicio producto'; 
       if _id = 0 then
			insert into inv_mst_tipos_servicios (nombre ,descripcion, usuario_creacion ,  estado ) values(
		'Servicio producto' ,  'Servicios generados desde el modulo de productos' ,  new.usuario_creacion ,
        COALESCE((SELECT id FROM estado_registro WHERE estado = 'A'), 1)
		);
		
	   end if;
       select coalesce( id , 0 )  into _id from inv_mst_tipos_servicios where nombre = 'Servicio producto';
       insert into inv_mst_servicios (  nombre,  tipo_servicio, precio_general, descripcion, usuario_creacion, fecha_creacion , id_externo , estado )
       values(
	   new.nombre , _id , new.precioVenta , concat( new.nombre2 , '- ', new.nombre3) ,  new.usuario_creacion , now() , new.id , 
       COALESCE((SELECT id FROM estado_registro WHERE estado = 'A'), 1));
  end if;
  
	insert into inv_mst_producto_existencias (id_producto , id_bodega , ult_mov , usuario_creacion )  
	select new.id , id ,'Creacion Producto' , new.usuario_creacion  FROM inv_bodegas;




END$$
DELIMITER ;

-- SHOW CREATE TRIGGER inv_bodegas_AFTER_INSERT
-- sql_mode: STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE TRIGGER `inv_bodegas_AFTER_INSERT` AFTER INSERT ON `inv_bodegas` FOR EACH ROW BEGIN
insert into inv_mst_producto_existencias ( id_producto , id_bodega , ult_mov , usuario_creacion ) 
 select id , new.id ,concat('Creacion bodega ', new.nombre), new.usuario_creacion  FROM inv_mst_producto where id != '';
END$$
DELIMITER ;

-- SHOW CREATE TRIGGER documentos_AFTER_UPDATE
-- sql_mode: 
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE TRIGGER `documentos_AFTER_UPDATE` AFTER UPDATE ON `documentos` FOR EACH ROW BEGIN 
    declare countPersona int;
    
   IF new.tipoDocumentoFinal != old.tipoDocumentoFinal  then 

	 set SQL_SAFE_UPDATES  = 0 ; 
	   update documentos_pagos set 
		refDoc = new.idDocumentoFinal  
        where idDocumento = new.orden ;
	  set SQL_SAFE_UPDATES  = 1 ;  
   
     IF getIdContadorByName('venta') = new.tipoDocumentoFinal OR 
        getIdContadorByName('venta_por_domicilio') = new.tipoDocumentoFinal  OR 
        getIdContadorByName('cuentas_por_cobrar') = new.tipoDocumentoFinal  OR 
        getIdContadorByName('libranza') = new.tipoDocumentoFinal OR 
        getIdContadorByName('remision') = new.tipoDocumentoFinal or 
        getIdContadorByName('remision_cuentas_por_cobrar') = new.tipoDocumentoFinal  THEN
         call sp_generar_movimientos_cuenta_inventario( new.orden ); 
     end if;
     IF ( SELECT count(0)  FROM  tipos_de_documentos 
     where  id = new.tipoDocumentoFinal
     and  nombre not in ('cotizacion'  , 'eliminado'   , 'domicilio'  , 
                         'Borrador'  ,'EnBlanco'  , 'comprobante_cuentas_por_pagar' ,
                         'cuentas_por_pagar'  , 'comprobante_compras'  , 
                         'Pagos_cuenta_por_pagar' ,'compra_activa' , 
                         'comprovante_nota_debito'  , 'Pagos_cuenta_por_pagar'  )  ) > 0  THEN
         call sp_generar_movimientos_cuenta_pagos( new.orden ); 
     end if;
     -- RecaudosCuentaXCobrar
     if getIdContadorByName('RecaudosCuentaXCobrar') = new.tipoDocumentoFinal THEN
         call sp_generar_abonos_cartera( new.orden ); 
         insert into documentos_pagos (idDocumento , idMedioDePago , referencia , valorPagado,  valorTotalAPagar, valorRecibido, vueltos)
			select idDocBase , -1 , concat('Abono #' , ' ', new.idDocumentoFinal ) , valorTotal, 0, 0, 0
			from documentos_listado_productos where idDocumento = new.orden;
     end if;
      if getIdContadorByName('Pagos_cuenta_por_pagar') = new.tipoDocumentoFinal THEN
         call sp_generar_abonos_credito( new.orden ); 
         insert into documentos_pagos (idDocumento , idMedioDePago , referencia , valorPagado,  valorTotalAPagar, valorRecibido, vueltos)
         select  idDocBase , -1 , concat('Abono #' , ' ', new.idDocumentoFinal  ) , valorTotal, 0, 0, 0
         from documentos_listado_productos where idDocumento = new.orden; 
     end if;
      if getIdContadorByName('comprobante_devolucion') = new.tipoDocumentoFinal THEN
         call sp_generar_movimientos_devolucion( new.orden );  
     end if;
     
      if getIdContadorByName('comprobante_nota_debito') = new.tipoDocumentoFinal THEN
         call sp_generar_movimientos_nota_debito( new.orden );  
     end if;
     
      if getIdContadorByName('comprobante_compras') = new.tipoDocumentoFinal THEN
         call sp_generar_movimientos_cuenta_inventario_compra( new.orden );  
         select count(0) into countPersona from mst_per_proveedores  where idPersona 
         =  old.cliente;
         if countPersona = 0   then
           insert into mst_per_proveedores (idPersona , usuario_creacion ) values (
            old.cliente , old.usuario
           )  ; 
         end if;  
     end if;
 
 end if;  

	if  new.campo_info_5 = 'Editada' then 
        if getIdContadorByName('comprobante_compras') = new.tipoDocumentoFinal THEN 
        
        -- borramos las transacciones iniciales generadas
            CREATE TEMPORARY TABLE tmp_ids (    id INT);
			INSERT INTO tmp_ids (id)
			SELECT id
			FROM cnt_operaciones
			WHERE idDocumento = new.orden; 
			DELETE FROM cnt_transacciones
			WHERE cod_comprobante IN (SELECT id FROM tmp_ids);
			DROP TEMPORARY TABLE IF EXISTS tmp_ids;
           -- borramos las operaciones iniciales generadas 
           delete
           FROM cnt_operaciones
			WHERE idDocumento = new.orden;  
         -- documentos_compra_datos_productos_aux tabla donde se guardan los valores iniciales antes de ingresar el producto
        -- para que si mas adelante estos se modifican el producto regresa a sus valores iniciales y se le agregan los nuevos
         -- reseteamos los valores iniciales del producto antes de ser modificado por la compra
         
         
         
         call sp_generar_movimientos_cuenta_inventario_compra( new.orden );  
         select count(0) into countPersona from mst_per_proveedores  where idPersona 
         =  old.cliente;
         if countPersona = 0   then
           insert into mst_per_proveedores (idPersona , usuario_creacion ) values (
            old.cliente , old.usuario
           )  ; 
         end if;  
     end if;
 
    end if;
END$$
DELIMITER ;

-- SHOW CREATE TRIGGER auxiliar_Creacion_inicial_productos_AFTER_INSERT
-- sql_mode: 
-- character_set_client: utf8mb4
-- collation_connection: utf8mb4_unicode_520_ci
-- Database Collation: latin1_swedish_ci
DELIMITER $$
CREATE TRIGGER `auxiliar_Creacion_inicial_productos_AFTER_INSERT` AFTER INSERT ON `auxiliar_Creacion_inicial_productos` FOR EACH ROW BEGIN
   
    declare _idbodega , _idexistencia , _idMarca , _idCategoria, _idPresentacion , _cuentaCat , countLetra , pos , auxCont ,
            count_prd int ; 
    declare _letra text;
    declare _antes_de_iva ,_iva decimal(10,2);
    
    
     select count(0) into count_prd from inv_mst_producto where upper(id) = upper( new.codigo );
     select count(0) into _idCategoria from inv_categorias where upper(nombre) = upper( new.categoria );
    -- set _idCategoria = 0;
    
    if _idCategoria = 0 then
    SELECT par_id into _cuentaCat FROM parametros where cod_parametro = 'ID_CUENTA_INVENTARIO_CATEGORIA'; 
		set countLetra = 1 ; 
		set auxCont = 0;
		set pos = 0 ; 
		while countLetra > 0  do  
		   set pos = pos + 1 ; 
		   set _letra =  upper( substr( new.categoria , pos , 1  ));
		  
		   if auxCont > 0 then
			set  _letra = concat( auxCont ,  _letra ) ;
		   end if;
            if pos =  length( new.categoria ) then
			  set pos = 0;
			  set auxCont = auxCont + 1;
		   end if;
		   select count(0) into countLetra from inv_categorias where upper(letra) = _letra; 
		end while;  
		  insert into inv_categorias (nombre , idCuentaContable , idPadreCategoria, letra , descripcion , usuario_creacion ) values (new.categoria , _cuentaCat , 0 , _letra 
      ,concat('Categoria ' , new.categoria ) , 1 );
    end if;
     select count(0) into _idMarca from inv_marcas where upper(nombre) = upper( new.marca );
    
    if _idMarca = 0 then 
      insert into inv_marcas (nombre,  descripcion , usuario_creacion ) values(new.marca , concat('Marca ', new.marca ) , 1 );
    end if;
    
    select count(0) into _idPresentacion from inv_mst_producto_presentacion where upper(nombre) = upper( new.presentacion );
   
    if _idPresentacion = 0 then 
    -- id, nombre, descripcion, sigla
      insert into inv_mst_producto_presentacion (nombre, descripcion, sigla) values(new.presentacion , concat('Presentacion ', new.presentacion ) , 
      substr(new.presentacion , 1 , 3)
      );
    end if;
    
    select id into _idPresentacion from inv_mst_producto_presentacion where upper(nombre) = upper( new.presentacion );
    select id into _idMarca from inv_marcas where upper(nombre) = upper( new.marca ); 
    select id into   _idCategoria from inv_categorias where upper(nombre) = upper( new.categoria );
    set _antes_de_iva = new.precioVenta  / (1 + new.porcentajeIva ); 
    set  _iva = new.precioVenta - _antes_de_iva ;
    if count_prd = 0 then 
    insert into inv_mst_producto (
		id, usuario_creacion, 
		idCategoria, idMarca, nombre,
		  precioVenta, porcent_iva,
		  precioCompra, 
		  barcode, descripcion,
		  infoTributaria, presentacion
		  , cod_prd_externo ) values(  new.codigo, 1,_idCategoria, _idMarca , new.nombre , new.precioVenta , new.porcentajeIva , new.precioCompra ,
		   new.codigo, concat('producto ' ,  new.codigo) , case   when new.porcentajeIva > 0 then 'GRABADO' else 'EXENTO' end , _idPresentacion , 
			NEW.referencia 
		  ); 
  
   insert into inv_mst_producto_images (id_producto) values(new.codigo);
   insert into inv_mst_producto_precios (valor_iva,precio_antes_de_iva,precio_con_iva,usuario_creacion, id_producto ) values(
  _iva , _antes_de_iva , new.precioVenta  , 1 , new.codigo  ) ; 
  else 
     update inv_mst_producto set usuario_edicion = 1 , porcent_iva =  new.porcentajeIva,
		  precioCompra =  new.precioCompra ,  
		  infoTributaria = case   when new.porcentajeIva > 0 then 'GRABADO' else 'EXENTO' end , presentacion = _idPresentacion where  upper(id) = upper( new.codigo ); 
  end if ; 
  
  select min( id ) into _idbodega FROM inv_bodegas;
  select id into _idexistencia from inv_mst_producto_existencias  where 
    id_producto = new.codigo and  id_bodega = _idbodega ; 
   update inv_mst_producto_existencias 
    set cant_inicial = new.cantidad ,  cant_actual= new.cantidad 
    where id = _idexistencia ;  
END$$
DELIMITER ;
