-- CANDIDATO DE REVISION. NO EJECUTAR.
-- Capturado el cuerpo instalado en:
-- 2026-12-03_definiciones_instaladas_local_fase_02_1.sql
--
-- Este archivo no contiene CREATE OR REPLACE deliberadamente. La rutina
-- instalada se invoca desde documentos_AFTER_UPDATE, cuyo flujo de edicion
-- puede borrar operaciones contables y volver a llamar la rutina. No se hallo
-- una clave persistente y unica de aplicacion por compra:
--   * documentos_compra_datos_productos_aux solo tiene PK(id);
--   * la rutina elimina sus filas por orden antes de reconstruirlas;
--   * cnt_operaciones solo tiene PK(id);
--   * el trigger puede invocar la rutina en su rama de cambio de tipo y en
--     otra rama independiente cuando campo_info_5 = 'Editada'.
-- Por tanto, el upsert de stock no basta para hacer idempotente la compra.
-- Requiere resolver el contrato de re-edicion y aprobar/reutilizar un marcador
-- durable antes de preparar una rutina reemplazable.
--
-- Preserve sin cambios los bloques contables, la formula de costo promedio,
-- valores de IVA/retenciones/abonos, lineas de asiento, auxiliar y precioCompra
-- del cuerpo instalado. El cursor y el calculo _nuevo_costo no se modifican.
--
-- REEMPLAZO CANDIDATO DEL BLOQUE DE STOCK DENTRO DEL CURSOR:
-- Sustituye el SELECT COUNT(*) + INSERT/SELECT/UPDATE actual. Depende de la
-- clave UNIQUE (id_producto, id_bodega) aprobada y ya instalada. No ejecutarlo
-- hasta resolver idempotencia, duplicados, tablas InnoDB y ventana de corte.
--
-- La primera compra crea saldo inicial cero y suma la cantidad comprada. Si el
-- par ya existe, solo incrementa los acumuladores; no usa el saldo leido antes
-- por el cursor para sobrescribirlo.

IF COALESCE(_cant_real_descontada, 0) <= 0 THEN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Cantidad de compra debe ser mayor que cero';
END IF;

INSERT INTO inv_mst_producto_existencias (
    id_producto,
    id_bodega,
    cant_inicial,
    compras,
    cant_actual,
    ult_mov,
    usuario_creacion
) VALUES (
    _idProducto,
    _id_bodega,
    0,
    _cant_real_descontada,
    _cant_real_descontada,
    CONCAT('Compra documento ', p_idDocumento),
    _idUsuario
)
ON DUPLICATE KEY UPDATE
    compras = compras + _cant_real_descontada,
    cant_actual = cant_actual + _cant_real_descontada,
    usuario_edicion = _idUsuario,
    fecha_actualizacion = NOW(),
    ult_mov = CONCAT('Compra documento ', p_idDocumento);

-- CONTRATO DE IDEMPOTENCIA A RESOLVER ANTES DE UNA VERSION COMPLETA:
-- 1) Reclamar atomica y univocamente (documento, operacion de compra) antes
--    del primer asiento o incremento de stock.
-- 2) Si ya fue aplicado con el mismo payload, devolver resultado idempotente
--    sin repetir contabilidad, costo ni inventario.
-- 3) Si el request/documento existe con payload distinto, rechazarlo; una
--    compra editada debe usar un flujo explicito que revierta el efecto previo
--    y vuelva a aplicar el nuevo payload en la misma transaccion.
-- 4) El marcador y todos los efectos deben compartir la transaccion del UPDATE
--    de documentos que dispara el trigger. No agregar START TRANSACTION,
--    COMMIT ni ROLLBACK; no capturar silenciosamente errores SQL.
--
-- Bloqueo encontrado: no se puede implementar esta reclamacion con las tablas
-- locales verificadas sin definir una clave/estado existente que no sea
-- borrado por el flujo de edicion. No inventar una tabla duplicada ni reutilizar
-- campos de documento con semantica no aprobada.
