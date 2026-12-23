INSERT INTO estado_registro VALUES (1,'A','Activo');
INSERT INTO tipos_de_documentos (id,nombre,prefijoAux) VALUES
 (1,'Borrador','BOR'),(2,'comprobante_cuentas_por_pagar','CXP'),(3,'Pagos_cuenta_por_pagar','PAG'),
 (4,'Borrador_pagos_cuenta_por_pagar','BPP'),(5,'comprobante_compras','CMP'),(6,'comprobante_nota_debito','NDB'),
 (7,'compra_activa','BCP'),(8,'cuentas_por_pagar','CTP');
INSERT INTO usuarios (ID,estado,usr_registro,Fecha_Registro,pass,idPersona,Nombre1)
VALUES (1,'A',1,'2026-12-23','','1','Operador sintético'),(2,'A',1,'2026-12-23','','2','Operador de abonos');
INSERT INTO mst_per_clientes (id,numIdentificacion,nombre) VALUES (1,'fixture','Proveedor sintético'),(2,'fixture-operador','Operador sintético');
INSERT INTO mst_per_empleados_tipos (id,nombre) VALUES (1,'vendedor');
INSERT INTO parametros (cod_parametro,par_id,par_numerico) VALUES
 ('ID_CLIENTE_GENERICO',1,0),('ID_CUENTA_BONOS_EMITIDOS',1,0),('CANT_UVT_BASE_RETEFUENTE',0,0),
 ('VLR_UVT',0,0),('VLR_RETEFUENTE_COMPRA',0,0),('VLR_RETEFUENTE_VENTA',0,0);
INSERT INTO establecimiento (id,nombre,idAuxiliar,nombreAuxiliar,idBodegaStock,idBodegaVitual,NameBodegaStock,
 NameBodegaVirtual,estockExistencia,NameBodegaExistencia,direccion,logo,idCCntCPagar,idCCntIvaCompra,
 idCCntCCobrar,idCCnttIvaVenta,idCCntCostoVenta,idCCntVenta,idCCntCajaGeneral)
VALUES (1,'Fixture',1,'QA',5,5,'bodega fixture','bodega fixture',5,'bodega fixture','','',1,1,1,1,1,1,1);
INSERT INTO cnt_clase (cod_clase,nombre_clase) VALUES (1,'Fixture');
INSERT INTO cnt_grupos (cod_clase,cod_grupo,nombre_grupo) VALUES (1,11,'Fixture');
INSERT INTO cnt_cuenta (cod_grupo,cod_cuenta,nombre_cuenta) VALUES (11,110505,'Fixture');
INSERT INTO cnt_cuentas (id_cuenta,cod_cuenta,nro_cuenta,nombre_cuenta) VALUES (1,110505,110505,'Cuenta fixture');
INSERT INTO establecimiento_medios_de_pago (id,nombre,estado,cuentaContable,establecimiento) VALUES (1,'Transferencia',1,1,1);
INSERT INTO inv_mst_producto (id,usuario_creacion,idCategoria,idMarca,nombre,precioVenta,porcent_iva,precioCompra,fecha_creacion,cod_prd_externo,tipo_producto)
VALUES ('FIX',1,1,1,'Fixture',10,0,10,NOW(),'FIX',2);
INSERT INTO inv_mst_producto_existencias (id,id_producto,id_bodega,cant_actual,compras,fecha_creacion,ult_mov)
VALUES (1,'FIX',5,50,20,NOW(),'fixture');
INSERT INTO documentos (orden,tipoDocumentoFinal,establecimiento,caja,fecha,hora,usuario,cliente)
VALUES (501,5,1,1,CURDATE(),CURTIME(),2,1);
INSERT INTO documentos_listado_productos (id,orden,tipoDocumento,idDocumento,idProducto,nombreProducto,presioVenta,
 presioSinIVa,IVA,cantidadVendida,valorTotal,usuario,hora,cant_real_descontada,id_existencia)
VALUES (501,501,5,501,'FIX','Fixture',10,10,0,10,100,2,CURTIME(),10,0);
INSERT INTO documentos (orden,tipoDocumentoFinal,establecimiento,caja,fecha,hora,usuario,cliente,valorParcial,valorTotal,
 campo_info_3,campo_auxiliar_2,campo_auxiliar_3)
SELECT 502,2,1,1,CURDATE(),CURTIME(),2,1,100,100,idDocumentoFinal,2,30 FROM documentos WHERE orden=501;
START TRANSACTION;
SET @fixture_credit=(SELECT id FROM mst_mov_credito WHERE comprobante=502);
CALL reconstruir_cuotas_compra_credito(@fixture_credit);
COMMIT;


