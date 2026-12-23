-- Candidate generated from the real, sanitized ORQ4-SEG-005 definitions.
-- Bind the target and backed-up catalog hashes before execution. See the report
-- for approved scope, exact context and restoration. Stop on the first error.
DELIMITER //
BEGIN NOT ATOMIC
    IF NOT (DATABASE() <=> {{ESQUEMA}}) OR @@hostname <> {{SERVIDOR}}
       OR @@port <> {{PUERTO}} OR @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Esquema incorrecto o transacción activa';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'documentos_AFTER_UPDATE'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ACTION_STATEMENT, 256) = '{{HUELLA_1}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El objeto documentos_AFTER_UPDATE difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'sp_devolver_producto_nota_debito'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ROUTINE_DEFINITION, 256) = '{{HUELLA_2}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El objeto sp_devolver_producto_nota_debito difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.VIEWS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vw_documentos_pagos'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(VIEW_DEFINITION, 256) = '{{HUELLA_3}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El objeto vw_documentos_pagos difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.VIEWS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vw_obj_documentos_pagos'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(VIEW_DEFINITION, 256) = '{{HUELLA_4}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El objeto vw_obj_documentos_pagos difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'crearNuevoDocumentoAbonoCxP'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ROUTINE_DEFINITION, 256) = '{{HUELLA_5}}'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'documentos_listado_productos_AFTER_INSERT'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ACTION_STATEMENT, 256) = '{{HUELLA_6}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los objetos del borrador de pago difieren del respaldo SEG-005';
    END IF;
END//
DELIMITER ;
SET @codex_mode = @@SESSION.sql_mode, @codex_charset = @@SESSION.character_set_client,
    @codex_collation = @@SESSION.collation_connection, @codex_results = @@SESSION.character_set_results;

SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} TRIGGER documentos_AFTER_UPDATE AFTER UPDATE ON documentos FOR EACH ROW
BEGIN
    DECLARE countPersona INT;
    DECLARE v_request_id VARCHAR(128);
    DECLARE v_hash CHAR(64);
    DECLARE v_revision INT;
    DECLARE v_result INT;
    DECLARE v_message VARCHAR(255);
    DECLARE v_applied_count INT DEFAULT 0;

    SET v_request_id = COALESCE(@jds_purchase_request_id, '');
    SET v_hash = COALESCE(@jds_purchase_content_hash, '');
    SET v_revision = COALESCE(@jds_purchase_revision, 1);

    IF new.tipoDocumentoFinal != old.tipoDocumentoFinal THEN
        IF NOT (getIdContadorByName('Pagos_cuenta_por_pagar') <=> new.tipoDocumentoFinal) THEN
            SET SQL_SAFE_UPDATES = 0;
            UPDATE documentos_pagos
            SET refDoc = new.idDocumentoFinal
            WHERE idDocumento = new.orden;
            SET SQL_SAFE_UPDATES = 1;
        END IF;

        IF getIdContadorByName('venta') = new.tipoDocumentoFinal
           OR getIdContadorByName('venta_por_domicilio') = new.tipoDocumentoFinal
           OR getIdContadorByName('cuentas_por_cobrar') = new.tipoDocumentoFinal
           OR getIdContadorByName('libranza') = new.tipoDocumentoFinal
           OR getIdContadorByName('remision') = new.tipoDocumentoFinal
           OR getIdContadorByName('remision_cuentas_por_cobrar') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_cuenta_inventario(new.orden);
        END IF;

        IF (SELECT COUNT(0) FROM tipos_de_documentos
            WHERE id = new.tipoDocumentoFinal
              AND nombre NOT IN ('cotizacion','eliminado','domicilio','Borrador','EnBlanco',
                                 'comprobante_cuentas_por_pagar','cuentas_por_pagar',
                                 'comprobante_compras','Pagos_cuenta_por_pagar',
                                 'compra_activa','comprovante_nota_debito')) > 0 THEN
            CALL sp_generar_movimientos_cuenta_pagos(new.orden);
        END IF;

        IF getIdContadorByName('RecaudosCuentaXCobrar') = new.tipoDocumentoFinal THEN
            CALL sp_generar_abonos_cartera(new.orden);
            INSERT INTO documentos_pagos (
                idDocumento, idMedioDePago, referencia, valorPagado,
                valorTotalAPagar, valorRecibido, vueltos
            )
            SELECT idDocBase, -1, CONCAT('Abono # ', new.idDocumentoFinal),
                   valorTotal, 0, 0, 0
            FROM documentos_listado_productos
            WHERE idDocumento = new.orden;
        END IF;

        IF getIdContadorByName('Pagos_cuenta_por_pagar') = new.tipoDocumentoFinal THEN
            IF EXISTS (SELECT 1 FROM mst_mov_credito_abonos
                       WHERE comprobante = new.orden AND origen = 'pagos') THEN
                SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024,
                    MESSAGE_TEXT = 'El comprobante ya registró los abonos de compra';
            END IF;
            CALL sp_generar_abonos_credito(new.orden);
        END IF;

        IF getIdContadorByName('comprobante_devolucion') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_devolucion(new.orden);
        END IF;

        IF getIdContadorByName('comprobante_nota_debito') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_nota_debito(new.orden);
        END IF;

        IF getIdContadorByName('comprobante_compras') = new.tipoDocumentoFinal THEN
            CALL sp_aplicar_compra_idempotente(
                new.orden,
                NULLIF(v_request_id, ''),
                NULLIF(v_hash, ''),
                new.usuario,
                v_revision,
                v_result,
                v_message
            );

            IF v_result <> 100 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = v_message;
            END IF;

            SELECT COUNT(0) INTO countPersona
            FROM mst_per_proveedores
            WHERE idPersona = old.cliente;
            IF countPersona = 0 THEN
                INSERT INTO mst_per_proveedores (idPersona, usuario_creacion)
                VALUES (old.cliente, old.usuario);
            END IF;
        END IF;
    END IF;

    IF new.campo_info_5 = 'Editada' THEN
        IF getIdContadorByName('comprobante_compras') = new.tipoDocumentoFinal THEN
            SELECT COUNT(0) INTO v_applied_count
            FROM documentos_compra_aplicaciones
            WHERE id_documento = new.orden
              AND estado = 'APLICADA';

            IF v_applied_count > 0 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Edicion de compra aplicada bloqueada; se requiere reversión y reaplicación autorizada';
            END IF;

            CREATE TEMPORARY TABLE tmp_ids (id INT);
            INSERT INTO tmp_ids (id)
            SELECT id
            FROM cnt_operaciones
            WHERE idDocumento = new.orden;
            DELETE FROM cnt_transacciones
            WHERE cod_comprobante IN (SELECT id FROM tmp_ids);
            DROP TEMPORARY TABLE IF EXISTS tmp_ids;

            DELETE FROM cnt_operaciones
            WHERE idDocumento = new.orden;

            CALL sp_aplicar_compra_idempotente(
                new.orden,
                NULLIF(v_request_id, ''),
                NULLIF(v_hash, ''),
                new.usuario,
                v_revision,
                v_result,
                v_message
            );

            IF v_result <> 100 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = v_message;
            END IF;

            SELECT COUNT(0) INTO countPersona
            FROM mst_per_proveedores
            WHERE idPersona = old.cliente;
            IF countPersona = 0 THEN
                INSERT INTO mst_per_proveedores (idPersona, usuario_creacion)
                VALUES (old.cliente, old.usuario);
            END IF;
        END IF;
    END IF;
END//
DELIMITER ;

SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} PROCEDURE `sp_devolver_producto_nota_debito`( in _id_linea_devolucion int , in _cnt  DECIMAL(16,2) )
BEGIN
  declare existenciaId , _movimiento int ;
  declare cntDevolucion decimal(10 , 2 );
     DECLARE errorCode INT;
   declare  _nombre_esta ,  _descripcion_esta ,  _idDocumentoFinal text;
    declare    v_idCCntCxPagar, v_idCCnttIvaCompra,  v_idCCntCajaGeneral, _idTercero , p_idDocumento, _idUsuario int;

    DECLARE errorMessage VARCHAR(255);
    declare _total , _iva , _total_S_iva decimal(16,2) ;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN

        GET DIAGNOSTICS CONDITION 1 errorCode = MYSQL_ERRNO, errorMessage = MESSAGE_TEXT;

        select errorCode as _result , errorMessage as msg ;
    END;



   SELECT ( (presioVenta - IVA ) *  _cnt  ) as total_sin_iva ,
   ( ( IVA ) *   _cnt   ) as total_iva ,
   ( (presioVenta ) *  _cnt   )  total  , cant_real_descontada , id_existencia , orden
  into   _total_S_iva , _iva , _total ,
  cntDevolucion , existenciaId , p_idDocumento
 FROM documentos_listado_productos where id  = _id_linea_devolucion ;

    select  idCCntCPagar,  idCCntIvaCompra, idCCntCajaGeneral,
                cliente  , nombre , descripcion ,idDocumentoFinal , usuario
        into  v_idCCntCxPagar, v_idCCnttIvaCompra, v_idCCntCajaGeneral,
        _idTercero ,
         _nombre_esta ,  _descripcion_esta ,  _idDocumentoFinal , _idUsuario
    FROM vw_documentos where orden = p_idDocumento;


          select coalesce(max(id), 0 )  into _movimiento
          from cnt_operaciones where idDocumento =p_idDocumento and nombre like '%Nota Debito%';
          select _movimiento;
          if _movimiento = 0 then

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



			insert into cnt_transacciones
			(  id_cuenta,  valor_debito,valor_credito, fecha_transaccion,
			relacion_tabla,   usuario, fecha_ingreso,  cod_comprobante, origen_comprobante  , cod_tercero)
			values
			( v_idCCnttIvaCompra  , 0, _iva , now()  ,
			'documentos',   _idUsuario ,  now() , _movimiento ,'nota_credito' , _idTercero );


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
END//
DELIMITER ;

SET SESSION sql_mode=''; SET NAMES utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
DELIMITER //
CREATE OR REPLACE ALGORITHM=UNDEFINED DEFINER={{DEFINER_OBJETOS_QA}} SQL SECURITY DEFINER VIEW `vw_documentos_pagos` AS select `documentos_pagos`.`id` AS `id`,`documentos_pagos`.`idDocumento` AS `idDocumento`,`documentos_pagos`.`idMedioDePago` AS `idMedioDePago`,`documentos_pagos`.`valorPagado` AS `valorPagado`,`documentos_pagos`.`valorTotalAPagar` AS `valorTotalAPagar`,`documentos_pagos`.`valorRecibido` AS `valorRecibido`,`documentos_pagos`.`vueltos` AS `vueltos`,`documentos_pagos`.`referencia` AS `referencia`,CASE WHEN pago_cxp.orden IS NOT NULL THEN pago_cxp.idDocumentoFinal ELSE documentos_pagos.refDoc END AS refDoc,`vw_medios`.`nombre` AS `nombreMedioDePago`,`vw_medios`.`descripcion` AS `descripcionMedioDePago`,`vw_medios`.`cuentaContable` AS `cuentaContable`,`vw_medios`.`nombreCuentaContable` AS `nombreCuentaContable` from (`documentos_pagos` left join `vw_medios` on(`documentos_pagos`.`idMedioDePago` = `vw_medios`.`id`)) LEFT JOIN documentos AS pago_cxp ON pago_cxp.orden = documentos_pagos.idDocumento AND pago_cxp.tipoDocumentoFinal = getIdContadorByName('Pagos_cuenta_por_pagar')
UNION ALL
SELECT -abono.id, cartera.idFacturaVenta, -1, abono.totalAbonos, 0, 0, 0,
       CONCAT('Abono # ', comprobante.idDocumentoFinal), comprobante.idDocumentoFinal,
       NULL, NULL, NULL, NULL
FROM mst_mov_credito_abonos AS abono
JOIN mst_mov_credito AS cartera ON cartera.id = abono.id_cartera
JOIN documentos AS comprobante ON comprobante.orden = abono.comprobante
WHERE abono.origen = 'pagos'
  AND NOT EXISTS (
      SELECT 1 FROM documentos_pagos AS historico
      WHERE historico.idDocumento = cartera.idFacturaVenta AND historico.idMedioDePago = -1
        AND historico.referencia = CONCAT('Abono # ', comprobante.idDocumentoFinal)
  )//
DELIMITER ;

SET SESSION sql_mode=''; SET NAMES utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
DELIMITER //
CREATE OR REPLACE ALGORITHM=UNDEFINED DEFINER={{DEFINER_OBJETOS_QA}} SQL SECURITY DEFINER VIEW `vw_obj_documentos_pagos` AS select `documentos_pagos`.`id` AS `id`,`documentos_pagos`.`idDocumento` AS `idDocumento`,`documentos_pagos`.`idMedioDePago` AS `idMedioDePago`,`documentos_pagos`.`valorPagado` AS `valorPagado`,`documentos_pagos`.`valorTotalAPagar` AS `valorTotalAPagar`,`documentos_pagos`.`valorRecibido` AS `valorRecibido`,`documentos_pagos`.`vueltos` AS `vueltos`,`documentos_pagos`.`referencia` AS `referencia`,`documentos_pagos`.`refDoc` AS `refDoc`,json_object('id',coalesce(`documentos_pagos`.`id`,0),'idDocumento',coalesce(`documentos_pagos`.`idDocumento`,0),'idMedioDePago',coalesce(`documentos_pagos`.`idMedioDePago`,0),'valorPagado',coalesce(`documentos_pagos`.`valorPagado`,1),'valorTotalAPagar',coalesce(`documentos_pagos`.`valorTotalAPagar`,0),'valorRecibido',coalesce(`documentos_pagos`.`valorRecibido`,0),'vueltos',coalesce(`documentos_pagos`.`vueltos`,0),'nombreMedio',coalesce(`vw_medios`.`nombre`,''),'referencia',coalesce(`documentos_pagos`.`referencia`,0),'refDoc',coalesce(`documentos_pagos`.`refDoc`,0)) AS `obj` from (vw_documentos_pagos AS documentos_pagos left join `vw_medios` on(`documentos_pagos`.`idMedioDePago` = `vw_medios`.`id`))//
DELIMITER ;

SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} PROCEDURE `crearNuevoDocumentoAbonoCxP`(IN `_usuario` INT , in idCliente int , in _establecimiento int)
BEGIN
declare _esta int;
declare _caja int;
declare _documento_creado int;
declare _clienteNombre text;
SELECT coalesce(nombreCompleto, 'NA')  into _clienteNombre FROM  mst_per_clientes where id = idCliente ;
    SET SQL_SAFE_UPDATES = 0;
    UPDATE documentos SET estado = 2
    WHERE usuario = _usuario
      AND NOT EXISTS (SELECT 1 FROM documentos_compra_aplicaciones
                      WHERE id_documento = documentos.orden AND estado = 'APLICADA');
    SET SQL_SAFE_UPDATES = 1;


    insert into documentos(     tipoDocumentoFinal , id_cliente , cliente , caja, establecimiento,  usuario, cod_vendedor, campo_info_5, campo_info_6 ,campo_info_1,campo_info_2)
          values( getIdTipoDocumentoPorNombre('Borrador_pagos_cuenta_por_pagar'), idCliente, idCliente ,0, _establecimiento ,_usuario,_usuario,   'NO_FACTURABLE' , 'Pagos_cuenta_por_pagar' , 'Comprobante' , _clienteNombre);
          SET SESSION group_concat_max_len = 1000000;
	set  _documento_creado = LAST_INSERT_ID() ;
    	select 100 as _result , 'Documento creador con exito' as msg , _documento_creado as idIngresado ;
END//
DELIMITER ;

SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} TRIGGER `documentos_listado_productos_AFTER_INSERT` AFTER INSERT ON `documentos_listado_productos` FOR EACH ROW BEGIN
 SET SQL_SAFE_UPDATES = 0;
  if   getIdContadorByName('comprobante_cuentas_por_pagar') <>  new.tipoDocumento and
		 getIdContadorByName('cuentas_por_pagar') <>  new.tipoDocumento and
		  getIdContadorByName('comprobante_compras') <>  new.tipoDocumento and
		   getIdContadorByName('Pagos_cuenta_por_pagar') <>  new.tipoDocumento and
		    getIdContadorByName('compra_activa') <>  new.tipoDocumento then
             UPDATE documentos SET estado = 2
             WHERE usuario = new.usuario
               AND NOT EXISTS (SELECT 1 FROM documentos_compra_aplicaciones
                               WHERE id_documento = documentos.orden AND estado = 'APLICADA');
    else
             UPDATE documentos SET estado = 2
             WHERE tipoDocumentoFinal IN (
                 getIdContadorByName('comprobante_cuentas_por_pagar'),
                 getIdContadorByName('cuentas_por_pagar'), getIdContadorByName('comprobante_compras'),
                 getIdContadorByName('Pagos_cuenta_por_pagar'), getIdContadorByName('compra_activa'))
               AND NOT EXISTS (SELECT 1 FROM documentos_compra_aplicaciones
                               WHERE id_documento = documentos.orden AND estado = 'APLICADA');
    end if;

		update documentos
		set cantidadVendida = cantidadVendida + new.cant_real_descontada,
		valorParcial = valorParcial + new.total_presioSinIVa ,
		descuento = (new.total_descuento  ) + descuento,
		estado = 1 ,
		valorIVA = valorIVA + new.total_IVA,
		valorTotal = new.valorTotal + valorTotal  where orden = new.orden ;

END//
DELIMITER ;

SET SESSION sql_mode = @codex_mode, character_set_client = @codex_charset,
    collation_connection = @codex_collation, character_set_results = @codex_results;
