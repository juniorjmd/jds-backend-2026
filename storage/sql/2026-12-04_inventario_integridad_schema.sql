-- CANDIDATO FASE 3. Aplicar solo con jds_phase3_test, conectado a
-- jds_carwash_test en el puerto local 3307. No ejecutar contra jds_carwash.
-- DDL no es transaccional; ejecutar por bloques y verificar despues de cada uno.

CREATE TABLE IF NOT EXISTS rel_usuario_bodegas (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_usuario INT NOT NULL,
    id_bodega BIGINT NOT NULL,
    estado TINYINT UNSIGNED NOT NULL DEFAULT 1,
    creado_por INT NULL,
    fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rel_usuario_bodegas_usuario_bodega (id_usuario, id_bodega),
    KEY ix_rel_usuario_bodegas_bodega_estado (id_bodega, estado),
    CONSTRAINT fk_rel_usuario_bodegas_usuario
        FOREIGN KEY (id_usuario) REFERENCES usuarios (ID)
        ON UPDATE RESTRICT ON DELETE CASCADE,
    CONSTRAINT fk_rel_usuario_bodegas_bodega
        FOREIGN KEY (id_bodega) REFERENCES inv_bodegas (id)
        ON UPDATE RESTRICT ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inv_stock_init_lock (
    id TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB;

INSERT INTO inv_stock_init_lock (id)
VALUES (1)
ON DUPLICATE KEY UPDATE id = VALUES(id);

-- Each action is a separate profile resource. No profiles are granted these
-- permissions automatically; administrators must assign the approved actions.
INSERT INTO recurso (
    tipo_recurso, nombre_recurso, estado, padreId, display_nombre
)
SELECT parent.tipo_recurso, actions.nombre_recurso, 1, parent.id, actions.display_nombre
FROM recurso AS parent
CROSS JOIN (
    SELECT 'inventario_consultar' AS nombre_recurso, 'Consultar inventario' AS display_nombre
    UNION ALL SELECT 'inventario_conteo_editar', 'Editar conteo de inventario'
    UNION ALL SELECT 'inventario_cerrar', 'Cerrar inventario'
    UNION ALL SELECT 'inventario_ajuste_negativo', 'Aplicar ajustes negativos'
    UNION ALL SELECT 'inventario_traslados_crear', 'Crear traslados'
    UNION ALL SELECT 'inventario_traslados_editar', 'Editar traslados'
    UNION ALL SELECT 'inventario_traslados_cancelar', 'Cancelar traslados'
    UNION ALL SELECT 'inventario_traslados_despachar', 'Despachar traslados'
    UNION ALL SELECT 'inventario_traslados_recibir', 'Recibir traslados'
    UNION ALL SELECT 'inventario_traslados_consultar', 'Consultar traslados'
) AS actions
WHERE LOWER(parent.nombre_recurso) = 'inventarios'
  AND NOT EXISTS (
      SELECT 1
      FROM recurso AS existing
      WHERE existing.padreId = parent.id
        AND existing.nombre_recurso = actions.nombre_recurso
  );
