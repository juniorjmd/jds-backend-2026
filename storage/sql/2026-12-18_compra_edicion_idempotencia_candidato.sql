-- Candidato fuera de operación. Requiere aprobación de esquema antes de aplicar.
-- Usar exclusivamente en el esquema empresarial seleccionado.
CREATE TABLE documentos_compra_ediciones (
    request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    response_json JSON NULL,
    PRIMARY KEY (request_key)
) ENGINE=InnoDB;
