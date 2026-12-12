-- Apply only after confirming duplicate product/warehouse pairs are resolved.
-- Do not run this script against production without an approved backup and change window.
-- Preflight: SELECT id_producto, id_bodega, COUNT(*) AS filas
-- FROM inv_mst_producto_existencias GROUP BY id_producto, id_bodega HAVING COUNT(*) > 1;
ALTER TABLE inv_mst_producto_existencias
    ADD UNIQUE KEY uq_inv_existencia_producto_bodega (id_producto, id_bodega);

CREATE TABLE inv_traslado_bodegas (
    id BIGINT NOT NULL AUTO_INCREMENT,
    numero VARCHAR(32) NOT NULL,
    id_bodega_origen BIGINT NOT NULL,
    id_bodega_destino BIGINT NOT NULL,
    descripcion VARCHAR(500) NOT NULL,
    observaciones TEXT NULL,
    estado VARCHAR(20) NOT NULL,
    request_id CHAR(36) NOT NULL,
    usuario_creacion BIGINT NOT NULL,
    fecha_creacion DATETIME NOT NULL,
    usuario_despacho BIGINT NULL,
    fecha_despacho DATETIME NULL,
    usuario_recepcion BIGINT NULL,
    fecha_recepcion DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inv_traslado_numero (numero),
    UNIQUE KEY uq_inv_traslado_request (request_id),
    KEY ix_inv_traslado_estado_fecha (estado, fecha_creacion),
    KEY ix_inv_traslado_bodegas (id_bodega_origen, id_bodega_destino),
    CONSTRAINT fk_inv_traslado_bodega_origen
        FOREIGN KEY (id_bodega_origen) REFERENCES inv_bodegas (id),
    CONSTRAINT fk_inv_traslado_bodega_destino
        FOREIGN KEY (id_bodega_destino) REFERENCES inv_bodegas (id)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

CREATE TABLE inv_traslado_bodegas_detalle (
    id BIGINT NOT NULL AUTO_INCREMENT,
    id_traslado BIGINT NOT NULL,
    id_producto VARCHAR(10) NOT NULL,
    cantidad DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inv_traslado_producto (id_traslado, id_producto),
    CONSTRAINT fk_inv_traslado_detalle_encabezado
        FOREIGN KEY (id_traslado) REFERENCES inv_traslado_bodegas (id),
    CONSTRAINT fk_inv_traslado_detalle_producto
        FOREIGN KEY (id_producto) REFERENCES inv_mst_producto (id)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

CREATE TABLE inv_traslado_bodegas_historial (
    id BIGINT NOT NULL AUTO_INCREMENT,
    id_traslado BIGINT NOT NULL,
    estado_anterior VARCHAR(20) NULL,
    estado_nuevo VARCHAR(20) NOT NULL,
    usuario BIGINT NOT NULL,
    fecha DATETIME NOT NULL,
    observaciones TEXT NULL,
    PRIMARY KEY (id),
    KEY ix_inv_traslado_historial (id_traslado, fecha),
    CONSTRAINT fk_inv_traslado_historial_encabezado
        FOREIGN KEY (id_traslado) REFERENCES inv_traslado_bodegas (id)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;
