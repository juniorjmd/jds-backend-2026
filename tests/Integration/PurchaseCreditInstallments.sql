-- Run against a disposable MariaDB instance. First create this fixture
-- schema, then load the candidate routines into it using the client.
CREATE DATABASE jds_credit_offline_fixture;
USE jds_credit_offline_fixture;

CREATE TABLE mst_mov_credito (
    id INT PRIMARY KEY,
    valorInicial DECIMAL(10,2) NOT NULL,
    abonoInicial DECIMAL(10,2) NOT NULL,
    totalActual DECIMAL(10,2) NOT NULL,
    cuotas INT NOT NULL,
    plazos INT NOT NULL,
    fecha_inicio DATE NOT NULL,
    usuario_creacion INT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE mst_mov_credito_abonos (
    id INT PRIMARY KEY,
    id_cartera INT NOT NULL,
    fecha_creacion DATETIME NOT NULL,
    totalAbonos DECIMAL(10,2) NOT NULL,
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

INSERT INTO mst_mov_credito VALUES
    (1, 125.05, 25, 100.05, 2, 0, '2027-01-01', 1),
    (2, 10, 0, 10, 1, 30, '2027-01-01', 1),
    (3, 25, 0, 25, 1, 30, '2027-01-01', 1);

INSERT INTO mst_mov_credito_abonos VALUES
    (1, 1, '2027-01-03 10:00:00', 45),
    (2, 1, '2027-01-02 10:00:00', 20),
    (3, 2, '2027-01-02 10:00:00', 3),
    (4, 2, '2027-01-03 10:00:00', 8);

INSERT INTO mst_mov_credito_cuotas (id_cartera, numero_cuota, fecha_max_pago, valorCuota)
VALUES (2, 1, '2027-01-31', 10), (3, 1, '2027-01-31', 25);
