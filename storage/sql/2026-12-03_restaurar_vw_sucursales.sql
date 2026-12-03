-- Restaura la proyección final si el respaldo dejó la vista temporal.
CREATE OR REPLACE SQL SECURITY INVOKER VIEW `vw_sucursales` AS
SELECT
    `id_suc`,
    `nombre_suc`,
    `tel1`,
    `tel2`,
    `dir`,
    `mail`,
    `ciudad`,
    `cod_resolucion`,
    `nit_sucursal`,
    `tip_regimen`,
    `retefuente_aplica`,
    `base_retefuente`,
    `galeria`,
    `retefuente_aplica_ventas`,
    `base_retefuente_venta`,
    `porcent_retefuente_venta`,
    `nombre_sucursal_sec`,
    `tipo_retefuente_ventas`,
    `tipo_retefuente_compras`,
    `descripcion`,
    `logo`
FROM `sucursales`;
