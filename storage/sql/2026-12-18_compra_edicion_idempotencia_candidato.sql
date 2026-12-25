-- Candidato fuera de operación. Requiere aprobación de esquema antes de aplicar.
-- Usar exclusivamente en el esquema empresarial seleccionado.
CREATE TABLE documentos_compra_ediciones (
    request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    response_json JSON NULL,
    receipt_for CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    legacy_format BOOLEAN NOT NULL DEFAULT FALSE,
    PRIMARY KEY (request_key),
    UNIQUE KEY uq_compra_journal_reservation (request_key, fingerprint),
    UNIQUE KEY uq_compra_journal_receipt (receipt_for),
    CONSTRAINT fk_compra_journal_reservation FOREIGN KEY (receipt_for, fingerprint)
        REFERENCES documentos_compra_ediciones (request_key, fingerprint),
    CONSTRAINT ck_compra_journal_receipt CHECK (
        (receipt_for IS NULL AND response_json IS NULL AND legacy_format = FALSE)
        OR (receipt_for IS NULL AND response_json IS NOT NULL AND legacy_format = TRUE)
        OR (receipt_for IS NOT NULL AND receipt_for <> request_key AND response_json IS NOT NULL AND legacy_format = FALSE)
    )
) ENGINE=InnoDB;
