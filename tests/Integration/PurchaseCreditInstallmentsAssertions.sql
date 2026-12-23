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
    CALL assert_credit((SELECT totalActual = 12 AND valorInicial = 12 AND totalAbonos = 11 FROM mst_mov_credito WHERE id = 2),
        'Rollback must restore the credit');
    CALL assert_credit((SELECT COUNT(*) = 1 AND SUM(totalPagado) = 0 AND SUM(totalActual) = 12
        FROM mst_mov_credito_cuotas WHERE id_cartera = 2), 'Rollback must restore prior installments');
END//

CREATE PROCEDURE assert_pending_legacy_payment()
BEGIN
    DECLARE rechazado BOOLEAN DEFAULT FALSE;
    DECLARE CONTINUE HANDLER FOR 30021 SET rechazado = TRUE;
    START TRANSACTION;
    UPDATE mst_mov_credito_cuotas SET abono = 2 WHERE id_cartera = 3;
    SET @id_anterior = (SELECT id FROM mst_mov_credito_cuotas WHERE id_cartera = 3);
    CALL reconstruir_cuotas_compra_credito(3);
    CALL assert_credit(rechazado, 'Historical unposted payment must require a rebuild');
    CALL assert_credit((SELECT id = @id_anterior AND abono = 2 AND totalPagado = 0
        FROM mst_mov_credito_cuotas WHERE id_cartera = 3), 'Historical amount must be preserved');
    ROLLBACK;
END//

CREATE PROCEDURE assert_no_transaction_or_unrecorded_payment()
BEGIN
    DECLARE requiere_transaccion BOOLEAN DEFAULT FALSE;
    DECLARE requiere_abono BOOLEAN DEFAULT FALSE;
    DECLARE CONTINUE HANDLER FOR 30022 SET requiere_transaccion = TRUE;
    DECLARE CONTINUE HANDLER FOR 30021 SET requiere_abono = TRUE;
    CALL distribuir_abono_en_cuotas_credito(5, 3, '2027-01-03');
    CALL assert_credit(requiere_transaccion, 'Direct CALL must require a transaction');
    START TRANSACTION;
    CALL distribuir_abono_en_cuotas_credito(5, 3, '2027-01-03');
    CALL assert_credit(requiere_abono, 'Direct CALL requires a posted ledger event');
    ROLLBACK;
END//

CREATE PROCEDURE assert_inconsistent_ledger()
BEGIN
    DECLARE rechazado BOOLEAN DEFAULT FALSE;
    DECLARE CONTINUE HANDLER FOR 30024 SET rechazado = TRUE;
    START TRANSACTION;
    UPDATE mst_mov_credito SET totalAbonos = 1 WHERE id = 3;
    CALL reconstruir_cuotas_compra_credito(3);
    CALL assert_credit(rechazado, 'Unbacked header payments must stop reconstruction');
    ROLLBACK;
END//

CREATE TRIGGER fail_second_installment BEFORE INSERT ON mst_mov_credito_cuotas FOR EACH ROW
BEGIN
    IF NEW.id_cartera = 4 AND NEW.numero_cuota = 2 THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30023, MESSAGE_TEXT = 'Synthetic failure after DELETE';
    END IF;
END//

CREATE PROCEDURE assert_rollback_after_delete()
BEGIN
    DECLARE rechazado BOOLEAN DEFAULT FALSE;
    DECLARE cuota_previa INT;
    DECLARE CONTINUE HANDLER FOR 30023 SET rechazado = TRUE;
    START TRANSACTION;
    SELECT id INTO cuota_previa FROM mst_mov_credito_cuotas WHERE id_cartera = 4;
    UPDATE mst_mov_credito SET cuotas = 2 WHERE id = 4;
    CALL reconstruir_cuotas_compra_credito(4);
    ROLLBACK;
    CALL assert_credit(rechazado, 'Expected failure after deleting old installment rows');
    CALL assert_credit((SELECT id = cuota_previa AND totalActual = 25 FROM mst_mov_credito_cuotas WHERE id_cartera = 4),
        'Rollback must restore the original row after a mid-rebuild failure');
END//
DELIMITER ;

CALL assert_pending_legacy_payment();
CALL assert_no_transaction_or_unrecorded_payment();
CALL assert_inconsistent_ledger();
CALL assert_rollback_after_delete();
DROP TRIGGER fail_second_installment;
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
CALL assert_credit((SELECT totalActual = 35.05 AND totalAbonos = 60 AND totalDevolucion = 5
    FROM mst_mov_credito WHERE id = 1),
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

-- Mirror the established registration contract. The trigger writes the
-- parent counters before the distributor reads the new ledger row.
DELIMITER //
CREATE TRIGGER register_credit_payment AFTER INSERT ON mst_mov_credito_abonos FOR EACH ROW
BEGIN
    UPDATE mst_mov_credito
    SET totalAbonos = totalAbonos + IF(NEW.origen = 'pagos', NEW.totalAbonos, 0),
        totalDevolucion = COALESCE(totalDevolucion, 0) + IF(NEW.origen = 'pagos', 0, NEW.totalAbonos)
    WHERE id = NEW.id_cartera;
    CALL distribuir_abono_en_cuotas_credito(NEW.totalAbonos, NEW.id_cartera, NEW.fecha_creacion);
END//
DELIMITER ;

START TRANSACTION;
INSERT INTO mst_mov_credito_abonos VALUES (10, 5, '2027-01-03 10:00:00', 6, 'pagos');
COMMIT;
START TRANSACTION;
CALL distribuir_abono_en_cuotas_credito(6, 5, '2027-01-03 10:00:00');
COMMIT;
CALL assert_credit((SELECT totalPagado = 6 AND totalActual = 19
    FROM mst_mov_credito_cuotas WHERE id_cartera = 5), 'Trigger and retry must post the same event exactly once');
CALL assert_credit((SELECT totalAbonos = 6 AND totalActual = 19 FROM mst_mov_credito WHERE id = 5),
    'Normal registration must reconcile its parent');
SELECT 'purchase credit SQL assertions passed' AS result;
