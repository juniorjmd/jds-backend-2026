-- QA distributor body transcribed by the PO and compared by SEG-002.
-- Fixture only. For QA use its backed-up SHOW CREATE and catalog fingerprint.
SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE DEFINER={{DEFINER_QA_1}} PROCEDURE distribuir_abono_en_cuotas_credito(
    IN p_abono DECIMAL(16,2), IN p_id_cartera INT, IN _fechaPago DATETIME
)
SQL SECURITY DEFINER
BEGIN
 DECLARE remaining_abono DECIMAL(16,2);
 DECLARE cuota_id INT;
 DECLARE cuota_total_actual DECIMAL(16,2);
 DECLARE cuota_total_pagado DECIMAL(16,2);
 DECLARE done INT DEFAULT 0;
 DECLARE cur CURSOR FOR SELECT id,totalActual,totalPagado FROM mst_mov_credito_cuotas WHERE id_cartera=p_id_cartera AND totalActual>0 ORDER BY fecha_max_pago ASC;
 DECLARE CONTINUE HANDLER FOR NOT FOUND SET done=1;
 SET remaining_abono=p_abono; set done=false; OPEN cur;
 read_loop: LOOP
 FETCH cur INTO cuota_id,cuota_total_actual,cuota_total_pagado;
 IF done THEN LEAVE read_loop; END IF;
 if remaining_abono>0 then
 IF remaining_abono>=cuota_total_actual THEN
 UPDATE mst_mov_credito_cuotas SET abono=cuota_total_actual,fechaPago=_fechaPago WHERE id=cuota_id;
 SET remaining_abono=remaining_abono-cuota_total_actual;
 ELSE
 UPDATE mst_mov_credito_cuotas SET abono=remaining_abono,fechaPago=_fechaPago WHERE id=cuota_id;
 SET remaining_abono=0; set done=true;
 END IF; END IF; END LOOP; CLOSE cur;
END
//
DELIMITER ;
