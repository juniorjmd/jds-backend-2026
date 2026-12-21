-- Run after loading the synthetic fixture and candidate routines.
DELIMITER //
CREATE PROCEDURE assert_credit(IN ok BOOLEAN, IN failure VARCHAR(128))
BEGIN
    IF ok IS NULL OR NOT ok THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = failure;
    END IF;
END//

CREATE PROCEDURE assert_excess_purchase_rollback()
BEGIN
    DECLARE rechazado BOOLEAN DEFAULT FALSE;
    DECLARE CONTINUE HANDLER FOR 30021 SET rechazado = TRUE;
    START TRANSACTION;
    UPDATE mst_mov_credito SET valorInicial = 9 WHERE id = 2;
    CALL reconstruir_cuotas_compra_credito(2);
    ROLLBACK;
    CALL assert_credit(rechazado, 'Excess payment must fail');
    CALL assert_credit((SELECT totalActual = 10 AND valorInicial = 10 FROM mst_mov_credito WHERE id = 2),
        'Rollback must restore the credit');
    CALL assert_credit((SELECT COUNT(*) = 1 AND SUM(totalPagado) = 0 AND SUM(totalActual) = 10
        FROM mst_mov_credito_cuotas WHERE id_cartera = 2), 'Rollback must restore prior installments');
END//

CREATE PROCEDURE assert_pending_legacy_payment()
BEGIN
    DECLARE rechazado BOOLEAN DEFAULT FALSE;
    DECLARE CONTINUE HANDLER FOR 30021 SET rechazado = TRUE;
    START TRANSACTION;
    UPDATE mst_mov_credito_cuotas SET abono = 2 WHERE id_cartera = 3;
    CALL distribuir_abono_en_cuotas_credito(5, 3, '2027-01-03');
    CALL assert_credit(rechazado, 'Historical unposted payment must require a rebuild');
    CALL assert_credit((SELECT abono = 2 AND totalPagado = 0
        FROM mst_mov_credito_cuotas WHERE id_cartera = 3), 'Historical amount must be preserved');
    ROLLBACK;
END//
DELIMITER ;

CALL assert_pending_legacy_payment();
START TRANSACTION;
CALL reconstruir_cuotas_compra_credito(1);
CALL assert_credit((SELECT totalPagado = 50.03 AND totalActual = 0 AND ultimoAbono = 30.03
    AND fechaPago = '2027-01-03' AND estadoCuota = 'OUTTIME_PAGADO' AND abono = 0
    FROM mst_mov_credito_cuotas WHERE id_cartera = 1 AND numero_cuota = 1),
    'First installment at shared due date');
CALL assert_credit((SELECT totalPagado = 14.97 AND totalActual = 35.05
    AND fechaPago = '2027-01-03' AND estadoCuota = 'OUTTIME_ABONADO'
    FROM mst_mov_credito_cuotas WHERE id_cartera = 1 AND numero_cuota = 2),
    'Partial second installment from chronological replay');
CALL assert_credit((SELECT totalActual = 35.05 FROM mst_mov_credito WHERE id = 1),
    'Credit must match the remaining installment balance');
COMMIT;

-- Simulate the legacy accumulator. Direct allocation writes abono = 0.
DELIMITER //
CREATE TRIGGER legacy_accumulator BEFORE UPDATE ON mst_mov_credito_cuotas FOR EACH ROW
BEGIN
    IF NEW.abono > 0 THEN
        SET NEW.totalPagado = NEW.totalPagado + NEW.abono, NEW.abono = 0;
    END IF;
END//
DELIMITER ;

START TRANSACTION;
CALL reconstruir_cuotas_compra_credito(1);
CALL assert_credit((SELECT SUM(totalPagado) = 65 AND SUM(totalActual) = 35.05
    FROM mst_mov_credito_cuotas WHERE id_cartera = 1),
    'Rebuild and legacy accumulator must not double-count');
COMMIT;

CALL assert_excess_purchase_rollback();
SELECT 'purchase credit SQL assertions passed' AS result;
