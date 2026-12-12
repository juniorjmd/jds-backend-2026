-- SOLO LECTURA. No modifica datos ni saldos.
-- Ejecutar en la base aprobada y conservar el resultado junto con DATABASE()
-- y VERSION(). Los resultados de la auditoria anterior fueron locales; no
-- deben extrapolarse a produccion.
--
-- La consulta 2 marca explicitamente si el enlace con un documento es directo
-- por id_existencia o solo una coincidencia por producto. La segunda no prueba
-- que el documento afectara esa bodega.
-- La tabla inv_inventario_ingreso_aplicado no conserva bodega en su esquema
-- historico; por ello sus filas se reportan como evidencia de producto, no como
-- causa probada de una bodega concreta.

SELECT
    DATABASE() AS base_consultada,
    VERSION() AS version_servidor,
    CURRENT_TIMESTAMP AS fecha_consulta;

-- 1) Existencias negativas, formula de conciliacion y metadatos disponibles.
SELECT
    e.id AS id_existencia,
    e.id_producto,
    p.nombre AS producto,
    e.id_bodega,
    b.nombre AS bodega,
    e.cant_inicial,
    e.compras,
    e.ventas,
    e.devoluciones,
    e.ajustes,
    e.trasladoIn AS traslados_entrada,
    e.trasladoOut AS traslados_salida,
    e.reversiones,
    e.cant_actual AS existencia_actual,
    e.ult_mov AS ultimo_movimiento,
    e.fecha_creacion AS existencia_creada,
    e.fecha_actualizacion AS existencia_actualizada,
    (
        e.cant_inicial + e.compras - e.ventas + e.ajustes
        + e.trasladoIn - e.trasladoOut
    ) AS existencia_segun_formula_auditada,
    e.cant_actual - (
        e.cant_inicial + e.compras - e.ventas + e.ajustes
        + e.trasladoIn - e.trasladoOut
    ) AS diferencia_formula
FROM inv_mst_producto_existencias AS e
LEFT JOIN inv_mst_producto AS p
    ON p.id = e.id_producto
LEFT JOIN inv_bodegas AS b
    ON b.id = e.id_bodega
WHERE e.cant_actual < 0
ORDER BY e.id_bodega, e.id_producto, e.id;

-- 2) Lineas documentales del mismo producto. Solo el enlace por
-- documentos_listado_productos.id_existencia = existencia.id es directo;
-- las coincidencias restantes requieren confirmar bodega y tipo documental.
SELECT
    e.id AS id_existencia,
    e.id_producto,
    p.nombre AS producto,
    e.id_bodega,
    b.nombre AS bodega,
    e.cant_actual AS existencia_actual,
    l.id AS id_linea_documento,
    l.id_existencia AS id_existencia_en_linea,
    CASE
        WHEN l.id_existencia = e.id THEN 'ENLACE_DIRECTO_POR_ID_EXISTENCIA'
        ELSE 'COINCIDENCIA_POR_PRODUCTO; BODEGA_NO_CONFIRMADA'
    END AS calidad_del_enlace,
    d.orden AS id_documento_interno,
    d.idDocumentoFinal AS numero_documento,
    d.tipoDocumentoFinal AS tipo_documento,
    d.establecimiento,
    d.caja,
    d.fecha AS fecha_documento,
    d.hora AS hora_documento,
    d.usuario AS usuario_documento,
    d.estado AS estado_documento,
    l.cantidadVendida,
    l.cant_real_descontada,
    l.estado_venta,
    l.estado_linea_venta,
    l.fecha AS fecha_linea,
    l.hora AS hora_linea
FROM inv_mst_producto_existencias AS e
JOIN inv_mst_producto AS p
    ON p.id = e.id_producto
JOIN inv_bodegas AS b
    ON b.id = e.id_bodega
JOIN documentos_listado_productos AS l
    ON l.idProducto = e.id_producto
LEFT JOIN documentos AS d
    ON d.orden = l.orden
WHERE e.cant_actual < 0
ORDER BY e.id_bodega, e.id_producto, d.fecha, d.orden, l.id;

-- 3) Aplicaciones historicas de inventario/ajuste por producto.
-- Esta tabla no tiene id_bodega; ninguna fila puede atribuirse por si sola
-- a una bodega. cantidadAnterios es el nombre historico de la columna.
SELECT
    e.id AS id_existencia,
    e.id_producto,
    p.nombre AS producto,
    e.id_bodega,
    b.nombre AS bodega,
    e.cant_actual AS existencia_actual,
    a.id AS id_aplicacion,
    a.idInventario,
    i.nombre AS nombre_inventario,
    i.id_tipo AS tipo_inventario,
    i.estado AS estado_inventario,
    i.fechaCreacion,
    i.fechaAplicacion,
    i.usuario AS usuario_inventario,
    a.cantidad AS cantidad_capturada,
    a.cantidadAnterios AS cantidad_anterior_historica,
    a.cantidadAjuste,
    a.referencia,
    a.usuario_creacion AS usuario_aplicacion,
    a.fecha_creacion AS fecha_aplicacion,
    'BODEGA_NO_PERSISTIDA_EN_LA_APLICACION_HISTORICA' AS limitacion
FROM inv_mst_producto_existencias AS e
JOIN inv_mst_producto AS p
    ON p.id = e.id_producto
JOIN inv_bodegas AS b
    ON b.id = e.id_bodega
JOIN inv_inventario_ingreso_aplicado AS a
    ON a.cod_producto = e.id_producto
LEFT JOIN inv_inventario AS i
    ON i.id = a.idInventario
WHERE e.cant_actual < 0
ORDER BY e.id_bodega, e.id_producto, a.fecha_creacion, a.id;

-- 4) Precargas pendientes del mismo producto y bodega. Una precarga actual
-- no demuestra que haya causado el saldo historico negativo.
SELECT
    e.id AS id_existencia,
    e.id_producto,
    p.nombre AS producto,
    e.id_bodega,
    b.nombre AS bodega,
    e.cant_actual AS existencia_actual,
    x.id AS id_precarga,
    x.cod_usuario AS usuario_precarga,
    x.cantidad AS cantidad_precargada,
    x.referencia,
    x.fecha_creacion,
    x.fecha_actualizacion,
    x.estado AS estado_precarga,
    'PENDIENTE; NO ES EVIDENCIA DE APLICACION' AS interpretacion
FROM inv_mst_producto_existencias AS e
JOIN inv_mst_producto AS p
    ON p.id = e.id_producto
JOIN inv_bodegas AS b
    ON b.id = e.id_bodega
JOIN inv_inventario_ingreso_auxiliar AS x
    ON x.cod_producto = e.id_producto
   AND x.bodega = e.id_bodega
WHERE e.cant_actual < 0
ORDER BY e.id_bodega, e.id_producto, x.fecha_creacion, x.id;
