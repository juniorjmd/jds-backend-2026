-- Run against a disposable MariaDB instance. First create this fixture
-- schema, then load the candidate routines into it using the client.
CREATE DATABASE jds_credit_offline_fixture;
USE jds_credit_offline_fixture;

CREATE TABLE mst_mov_credito (
    id INT PRIMARY KEY,
    valorInicial DECIMAL(10,2) NOT NULL,
    abonoInicial DECIMAL(10,2) NOT NULL,
    totalActual DECIMAL(10,2) NOT NULL,
    totalAbonos DECIMAL(10,2) NOT NULL DEFAULT 0,
    totalDevolucion DECIMAL(10,2) DEFAULT 0,
    cuotas INT NOT NULL,
    plazos INT NOT NULL,
    fecha_inicio DATE NOT NULL,
    usuario_creacion INT NOT NULL,
    idFacturaVenta INT,
    comprobante INT,
    edicionCompra TINYINT,
    idTercero INT,
    INDEX (idFacturaVenta)
) ENGINE=InnoDB;

CREATE TABLE mst_mov_credito_abonos (
    id INT PRIMARY KEY,
    id_cartera INT NOT NULL,
    fecha_creacion DATETIME,
    totalAbonos DECIMAL(10,2) NOT NULL,
    origen VARCHAR(45) DEFAULT 'pagos',
    INDEX (id_cartera)
) ENGINE=InnoDB;

CREATE TABLE mst_mov_credito_cuotas (
    id INT PRIMARY KEY AUTO_INCREMENT,
    id_cartera BIGINT NOT NULL,
    numero_cuota INT NOT NULL,
    usuarioCreador BIGINT,
    fecha_max_pago DATE NOT NULL,
    fechaPago DATE,
    fechaEdicion DATETIME,
    valorCuota DECIMAL(16,2) NOT NULL,
    totalPagado DECIMAL(16,2) NOT NULL DEFAULT 0,
    totalActual DECIMAL(16,2) AS (valorCuota - totalPagado) STORED,
    abono DECIMAL(16,2) NOT NULL DEFAULT 0,
    ultimoAbono DECIMAL(16,2) NOT NULL DEFAULT 0,
    estadoCuota VARCHAR(50) DEFAULT 'INTIME',
    INDEX (id_cartera)
) ENGINE=InnoDB;

INSERT INTO mst_mov_credito (id, valorInicial, abonoInicial, totalActual, totalAbonos, totalDevolucion, cuotas, plazos,
                            fecha_inicio, usuario_creacion) VALUES
    (1, 125.05, 25, 100.05, 60, 5, 2, 0, '2027-01-01', 1),
    (2, 12, 0, 12, 11, 0, 1, 30, '2027-01-01', 1),
    (3, 25, 0, 25, 0, 0, 1, 30, '2027-01-01', 1),
    (4, 25, 0, 25, 0, 0, 1, 30, '2027-01-01', 1),
    (5, 25, 0, 25, 0, 0, 1, 30, '2027-01-01', 1);

INSERT INTO mst_mov_credito_abonos VALUES
    (1, 1, '2027-01-03 10:00:00', 45, 'pagos'),
    (2, 1, '2027-01-02 10:00:00', 15, 'pagos'),
    (3, 2, '2027-01-02 10:00:00', 3, 'pagos'),
    (4, 2, '2027-01-03 10:00:00', 8, 'pagos'),
    (5, 1, '2027-01-02 10:00:00', 5, 'devoluciones');

INSERT INTO mst_mov_credito_cuotas (id_cartera, numero_cuota, fecha_max_pago, valorCuota)
VALUES (2, 1, '2027-01-31', 12), (3, 1, '2027-01-31', 25),
       (4, 1, '2027-01-31', 25), (5, 1, '2027-01-31', 25);

-- Minimal application schema for the native PDO service regression.
CREATE TABLE documentos (
    orden INT PRIMARY KEY, idDocumentoFinal VARCHAR(30), tipoDocumentoFinal INT,
    campo_info_1 VARCHAR(40), campo_info_2 VARCHAR(40), campo_info_3 VARCHAR(40),
    campo_auxiliar_2 INT, campo_auxiliar_3 INT, estadoFactura VARCHAR(10), cliente INT,
    id_cliente INT, establecimiento INT, fecha DATE, valorParcial DECIMAL(10,2),
    descuento DECIMAL(10,2), valorTotal DECIMAL(10,2)
) ENGINE=InnoDB;

CREATE TABLE documentos_pagos (
    idDocumento INT, idMedioDePago INT, valorPagado DECIMAL(10,2), valorTotalAPagar DECIMAL(10,2),
    valorRecibido DECIMAL(10,2), vueltos DECIMAL(10,2), referencia VARCHAR(40)
) ENGINE=InnoDB;

CREATE TABLE documentos_compra_aplicaciones (
    id INT PRIMARY KEY, id_documento INT, revision INT, request_id VARCHAR(128), content_hash CHAR(64),
    estado VARCHAR(12), id_usuario INT, fecha_aplicacion DATETIME, fecha_reversion DATETIME
) ENGINE=InnoDB;

CREATE VIEW vw_obj_documentos_compra AS
SELECT orden, JSON_OBJECT('orden', orden, 'referencia', campo_info_3) AS objeto FROM documentos;
CREATE FUNCTION getIdContadorByName(nombre VARCHAR(80)) RETURNS INT DETERMINISTIC RETURN 8;
CREATE FUNCTION getIngresosByDoc(documento INT) RETURNS DECIMAL(10,2) READS SQL DATA
RETURN (SELECT COALESCE(SUM(valorPagado), 0) FROM documentos_pagos WHERE idDocumento = documento);

INSERT INTO documentos VALUES
    (600, 'CMP-600', 7, 'Comprobante', 'Compra', 'ORIGINAL', NULL, NULL, 'A', 3, 3, 1, '2027-01-01', 100, 0, 100),
    (601, 'CXP-601', 8, 'Comprobante', 'Crédito', 'CMP-600', 1, 30, 'A', 3, 3, 1, '2027-01-01', 100, 10, 90);
INSERT INTO documentos_pagos VALUES (600, 1, 10, 0, 0, 0, '');

INSERT INTO mst_mov_credito (id, valorInicial, abonoInicial, totalActual, totalAbonos, totalDevolucion, cuotas, plazos,
                            fecha_inicio, usuario_creacion, idFacturaVenta, comprobante) VALUES
    (6, 100, 10, 30, 60, 0, 1, 30, '2027-01-01', 1, 600, 601),
    (8, 100, 0, 100, 0, 0, 2, 30, '2027-01-01', 1, NULL, NULL);
INSERT INTO mst_mov_credito_abonos VALUES (6, 6, '2027-01-02 10:00:00', 60, 'pagos');
INSERT INTO mst_mov_credito_cuotas (id_cartera, numero_cuota, fecha_max_pago, valorCuota, totalPagado) VALUES
    (6, 1, '2027-01-31', 90, 60), (8, 1, '2027-01-31', 50, 0), (8, 2, '2027-03-02', 50, 0);
