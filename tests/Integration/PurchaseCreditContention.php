<?php
declare(strict_types=1);

$runtime = connectReplica('codex_credit_runtime');
$service = cycleService($runtime, $db);
$pdo->exec("INSERT INTO cajas (id,nombre,establecimiento) VALUES (905,'Fixture compras',1);
    INSERT INTO rel_usuario_cajas (idUsuario,idCaja) VALUES (1,905);
    INSERT INTO rel_usuario_bodegas (id_usuario,id_bodega) VALUES (1,5);
    INSERT INTO establecimiento_medios_de_pago (id,nombre,estado,cuentaContable,establecimiento)
    VALUES (2,'Tarjeta',1,4,1);");
seedPurchase($pdo, 701, 7);
seedPurchase($pdo, 702, 7);
$deadlocksBeforePair = (int) $pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->fetchColumn(1);
try {
    runPurchaseWriters($pdo, 701, 'distinct', 702);
} catch (RuntimeException $error) {
    $engine = $pdo->query('SHOW ENGINE INNODB STATUS')->fetch()['Status'];
    if (preg_match('/LATEST DETECTED DEADLOCK\R-+\R(.*?)\R-+\RTRANSACTIONS/s', $engine, $match)) {
        fwrite(STDERR, $match[1] . PHP_EOL);
    }
    throw $error;
}
expect((int) $pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->fetchColumn(1) === $deadlocksBeforePair,
    'The original distinct-purchase scenario still deadlocked');
$rows = $pdo->query('SELECT orden,idDocumentoFinal FROM documentos WHERE orden IN (701,702) ORDER BY orden')->fetchAll();
expect(count($rows) === 2 && $rows[0]['idDocumentoFinal'] !== $rows[1]['idDocumentoFinal'], 'Purchase numbers were duplicated');
foreach ([701, 702] as $order) {
    assertPurchaseBooks($pdo, $order, 3.75, [[1, 2.25], [4, 1.50]]);
    assertPurchaseCredit($pdo, creditFor($pdo, $order), 3.75, 0.0, 25.25, 2);
}
$before = snapshotPurchases($pdo);
foreach ([701, 702] as $order) {
    $receipt = closePurchase($service, $order, "contention-$order");
    expect($receipt['data']['documentoFinal']['resumen']['idempotente'] === true, 'Confirmed purchase receipt did not replay');
}
expect(snapshotPurchases($pdo) === $before, 'Concurrent replay changed committed stock, credit or ledger');
expect((int) $pdo->query('SELECT COUNT(*) FROM documentos_compra_ediciones WHERE response_json IS NOT NULL')->fetchColumn() === 2
    && (float) $pdo->query('SELECT cant_actual FROM inv_mst_producto_existencias WHERE id=1')->fetchColumn() === 54.0
    && (int) $pdo->query('SELECT SUM(valor_debito)=SUM(valor_credito) FROM cnt_transacciones')->fetchColumn() === 1,
    'Distinct purchases did not commit exactly once each');
echo "Distinct concurrent purchases committed two unique numbers, two receipts, stock 54 and balanced accounts\n";

seedPurchase($pdo, 711, 7);
$pdo->exec('INSERT INTO documentos_pagos (idDocumento,idMedioDePago,valorPagado,valorTotalAPagar) VALUES (711,1,1,1)');
$deadlocksBefore = $pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->fetchColumn(1);
$pdo->beginTransaction();
$process = null;
try {
    $pdo->exec("UPDATE log_debug_trigger SET mensaje=CONCAT(mensaje,' x') LIMIT 40");
    $pdo->query('SELECT id FROM documentos_pagos WHERE idDocumento=711 FOR UPDATE')->closeCursor();
    $process = proc_open([PHP_BINARY, '-c', php_ini_loaded_file(), __DIR__ . '/PurchaseCreditQaPaths.php',
        'purchase-worker', 'distinct', '711'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    expect(is_resource($process), 'Retry worker could not start');
    fclose($pipes[0]);
    for ($i = 0; $i < 100; ++$i) {
        $waiting = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST
            WHERE USER='codex_credit_runtime' AND INFO LIKE 'DELETE FROM documentos_pagos%'")->fetchColumn();
        if ($waiting === 1) {
            break;
        }
        usleep(50000);
    }
    expect($waiting === 1, 'Retry worker did not reach the held payment row');
    $pdo->query('SELECT orden FROM documentos WHERE orden=711 FOR UPDATE')->closeCursor();
    $pdo->rollBack();
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    expect($output !== '' && $error === '', 'The deadlock victim did not finish automatically: ' . $error);
    expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['data']['documentoFinal']['orden'] == 711,
        'Recovered worker returned the wrong document');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (is_resource($process)) {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
}
$deadlocksAfter = $pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->fetchColumn(1);
expect((int) $deadlocksAfter === (int) $deadlocksBefore + 1, 'A real InnoDB deadlock was not observed');
assertPurchaseBooks($pdo, 711, 3.75, [[1, 2.25], [4, 1.50]]);
assertPurchaseCredit($pdo, creditFor($pdo, 711), 3.75, 0.0, 25.25, 2);
expect((int) $pdo->query('SELECT COUNT(*) FROM documentos_compra_ediciones WHERE response_json IS NOT NULL')->fetchColumn() === 3
    && (float) $pdo->query('SELECT cant_actual FROM inv_mst_producto_existencias WHERE id=1')->fetchColumn() === 56.0
    && (int) $pdo->query('SELECT COUNT(DISTINCT idDocumentoFinal) FROM documentos WHERE orden IN (701,702,711)')->fetchColumn() === 3
    && (int) $pdo->query('SELECT SUM(valor_debito)=SUM(valor_credito) FROM cnt_transacciones')->fetchColumn() === 1,
    'Deadlock retry left duplicate receipts or inventory effects');
echo "A genuine 1213 victim retried the complete purchase without duplicate effects\n";
