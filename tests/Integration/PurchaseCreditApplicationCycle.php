<?php
declare(strict_types=1);

use App\Core\Http\Request;
use App\Modules\Ventas\Repositories\VentasRepository;
use App\Modules\Ventas\Services\VentasService;

function cycleService(PDO $connection, string $db): VentasService
{
    $context = runtimeContext($connection, $db);
    return new VentasService(new Request('POST', [], [], [], []), runtimeAuth($context), new VentasRepository($context));
}

function initialPayments(string $transfer, string $card): array
{
    return [
        ['idMedioDePago' => 1, 'valorPagado' => $transfer, 'referencia' => 'Transferencia fixture'],
        ['idMedioDePago' => 2, 'valorPagado' => $card, 'referencia' => 'Tarjeta fixture'],
    ];
}

function closePurchase(VentasService $service, int $order = 701, string $key = 'purchase-cycle'): array
{
    return $service->assignPurchaseCreditPayments($order, initialPayments('2.25', '1.50'), 2, 30, $key);
}

function editPurchase(VentasService $service, int $order = 801, string $key = 'edit-cycle', string $transfer = '4.50'): array
{
    return $service->updatePurchaseCreditPayments($order, initialPayments($transfer, '2.25'), 3, 20, 'FX-008', 1, 1, '2026-12-24', $key);
}

function snapshotPurchases(PDO $admin): array
{
    return $admin->query('CHECKSUM TABLE documentos, documentos_pagos, documentos_listado_productos,
        documentos_compra_aplicaciones, documentos_compra_ediciones, mst_mov_credito, mst_mov_credito_cuotas,
        mst_mov_credito_abonos, cnt_operaciones, cnt_transacciones, cnt_saldo_cuenta, cnt_saldo_grupo,
        cnt_saldo_clases, inv_mst_producto, inv_mst_producto_existencias,
        documentos_compra_datos_productos_aux, documento_iva_retenciones, resumen_iva_en_compra_y_venta')->fetchAll();
}

function purchaseFailure(callable $operation, int $expected): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        $code = $error instanceof PDOException ? (int) ($error->errorInfo[1] ?? 0) : $error->getCode();
        if ($code === $expected) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected purchase rejection $expected");
}

function runPurchaseWriters(PDO $admin, int $order, string $action, ?int $secondOrder = null): array
{
    $workers = [];
    $orders = [$order, $secondOrder ?? $order];
    $admin->beginTransaction();
    try {
        $admin->query('SELECT orden FROM documentos WHERE orden IN (' . implode(',', $orders) . ') ORDER BY orden FOR UPDATE')->closeCursor();
        foreach ($orders as $workerOrder) {
            $process = proc_open([PHP_BINARY, '-c', php_ini_loaded_file(), __DIR__ . '/PurchaseCreditQaPaths.php',
                'purchase-worker', $action, (string) $workerOrder],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            expect(is_resource($process), 'Purchase worker could not start');
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
        }
        for ($i = 0; $i < 100; ++$i) {
            $waiting = (int) $admin->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE USER='codex_credit_runtime' AND DB=DATABASE() AND INFO LIKE '%FROM documentos%FOR UPDATE%'")->fetchColumn();
            if ($waiting === 2) {
                break;
            }
            usleep(50000);
        }
        $admin->commit();
        $results = [];
        foreach ($workers as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            expect($output !== '' && $error === '', "Purchase worker failed: $error $output");
            $results[] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        }
        expect($waiting === 2, 'Both purchase writers must reach the held document rows');
        return $results;
    } finally {
        if ($admin->inTransaction()) {
            $admin->rollBack();
        }
        foreach ($workers as [$process, $pipes]) {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }
}

function seedPurchase(PDO $admin, int $order, int $type): void
{
    $admin->exec("INSERT INTO documentos (orden,tipoDocumentoFinal,establecimiento,caja,fecha,hora,usuario,cliente)
        VALUES ($order,$type,1,1,CURDATE(),CURTIME(),2,1);
        INSERT INTO documentos_listado_productos (orden,tipoDocumento,idDocumento,idProducto,nombreProducto,presioVenta,
            presioSinIVa,porcent_iva,IVA,cantidadVendida,valorTotal,usuario,hora,cant_real_descontada,id_existencia)
        VALUES ($order,$type,$order,'FIX','Fixture',12,10,20,2,2,24,2,CURTIME(),2,1),
               ($order,$type,$order,'SERV','Servicio fixture',5,5,0,0,1,5,2,CURTIME(),1,0);");
    $actual = $admin->query("SELECT valorTotal,valorIVA FROM documentos WHERE orden=$order")->fetch();
    expect(array_map('floatval', array_values($actual)) === [29.0, 4.0], 'Unexpected fixture gross or VAT: ' . json_encode($actual));
}

function assertPurchaseBooks(PDO $admin, int $order, float $initial, array $media): void
{
    $operations = $admin->query("SELECT totalDebito,totalCredito FROM cnt_operaciones WHERE idDocumento=$order ORDER BY id")->fetchAll();
    expect(array_map(static fn (array $row): array => array_map('floatval', array_values($row)), $operations)
        === [[29.0, 29.0], [$initial, $initial]], 'Purchase or initial settlement does not balance');
    $credits = $admin->query("SELECT t.id_cuenta,t.valor_credito FROM cnt_transacciones t
        JOIN cnt_operaciones o ON o.id=t.cod_comprobante
        WHERE o.idDocumento=$order AND t.descripcion LIKE 'Abono por %' ORDER BY t.id_cuenta")->fetchAll();
    expect(array_map(static fn (array $row): array => [(int) $row['id_cuenta'], (float) $row['valor_credito']], $credits)
        === $media, 'Initial settlements were not booked per medium');
}

function creditFor(PDO $admin, int $order): int
{
    return (int) $admin->query("SELECT id FROM mst_mov_credito WHERE idFacturaVenta=$order")->fetchColumn();
}

function assertPurchaseCredit(PDO $admin, int $credit, float $initial, float $paid, float $balance, int $installments): void
{
    $row = $admin->query("SELECT valorInicial,abonoInicial,totalAbonos,totalActual FROM mst_mov_credito WHERE id=$credit")->fetch();
    expect(array_map('floatval', array_values($row)) === [29.0, $initial, $paid, $balance], 'Purchase credit header differs');
    $quotas = $admin->query("SELECT COUNT(*) cantidad,SUM(totalPagado) pagado,SUM(totalActual) saldo
        FROM mst_mov_credito_cuotas WHERE id_cartera=$credit")->fetch();
    expect((int) $quotas['cantidad'] === $installments && (float) $quotas['pagado'] === $paid
        && (float) $quotas['saldo'] === $balance, 'Rebuilt purchase quotas differ');
}

function seedLegacyPurchase(PDO $admin, PDO $runtime, int $order): void
{
    seedPurchase($admin, $order, 5);
    $admin->exec("INSERT INTO documentos_pagos (idDocumento,idMedioDePago,valorPagado,valorTotalAPagar)
        VALUES ($order,1,3,3)");
    $admin->beginTransaction();
    $admin->query("CALL sp_generar_movimientos_cuenta_inventario_compra($order)")->closeCursor();
    $admin->commit();
    $admin->exec("INSERT INTO documentos (tipoDocumentoFinal,establecimiento,caja,fecha,hora,usuario,cliente,valorParcial,
        descuento,valorTotal,campo_info_3,campo_auxiliar_2,campo_auxiliar_3)
        SELECT 2,1,1,fecha,hora,2,1,29,3,26,idDocumentoFinal,2,30 FROM documentos WHERE orden=$order");
    $movement = creditFor($admin, $order);
    $admin->beginTransaction();
    $admin->query("CALL reconstruir_cuotas_compra_credito($movement)")->closeCursor();
    $admin->commit();
    closePayment($runtime, paymentDraft($runtime, $movement, 5, 1, $order));
}

if ($mode === 'purchase-worker') {
    $service = cycleService($pdo, $db);
    $result = match ($argv[2]) {
        'open' => closePurchase($service),
        'distinct' => closePurchase($service, (int) $argv[3], 'contention-' . $argv[3]),
        default => editPurchase($service),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    return;
}

if ($mode === 'purchase-contention') {
    require __DIR__ . '/PurchaseCreditContention.php';
    return;
}

if ($mode === 'purchase-permissions') {
    require __DIR__ . '/PurchaseCreditPermissions.php';
    return;
}

$runtime = connectReplica('codex_credit_runtime');
expect(str_starts_with((string) $runtime->query('SELECT CURRENT_USER()')->fetchColumn(), 'codex_credit_runtime@'),
    'Purchase operations must use the restricted runtime');
$service = cycleService($runtime, $db);
$pdo->exec("INSERT INTO cajas (id,nombre,establecimiento) VALUES (905,'Fixture compras',1);
    INSERT INTO rel_usuario_cajas (idUsuario,idCaja) VALUES (1,905);
    INSERT INTO rel_usuario_bodegas (id_usuario,id_bodega) VALUES (1,5);
    INSERT INTO establecimiento_medios_de_pago (id,nombre,estado,cuentaContable,establecimiento)
    VALUES (2,'Tarjeta',1,4,1);");

$stock = (float) $pdo->query('SELECT cant_actual FROM inv_mst_producto_existencias WHERE id=1')->fetchColumn();
seedPurchase($pdo, 701, 7);
$opened = runPurchaseWriters($pdo, 701, 'open');
$flags = array_map(static fn (array $r): bool => $r['data']['documentoFinal']['resumen']['idempotente'] ?? false, $opened);
expect($flags[0] !== $flags[1], 'Concurrent opening did not produce one fresh receipt and one replay');
assertPurchaseBooks($pdo, 701, 3.75, [[1, 2.25], [4, 1.50]]);
expect((int) $pdo->query('SELECT COUNT(*) FROM vw_documentos_pagos p JOIN documentos d ON d.orden=p.idDocumento
    WHERE d.orden=701 AND p.idMedioDePago>0 AND p.refDoc=d.idDocumentoFinal')->fetchColumn() === 2,
    'Initial payments no longer expose the final purchase reference');
assertPurchaseCredit($pdo, creditFor($pdo, 701), 3.75, 0.0, 25.25, 2);
expect((float) $pdo->query('SELECT cant_actual FROM inv_mst_producto_existencias WHERE id=1')->fetchColumn() === $stock + 2,
    'Fresh purchase stock did not increase once');
expect((int) $pdo->query("SELECT COUNT(*) FROM inv_mst_producto_existencias WHERE id_producto='SERV' AND compras<>0")->fetchColumn() === 0,
    'A service generated physical inventory');
$before = snapshotPurchases($pdo);
expect(closePurchase($service)['data']['documentoFinal']['resumen']['idempotente'], 'Purchase replay failed');
purchaseFailure(fn () => editPurchase($service, 701), 409);
expect(snapshotPurchases($pdo) === $before, 'Replay or applied guard changed purchase state');
echo "Fresh purchase: concurrent replay, one inventory receipt, balanced VAT and two exact initial payment media\n";

// Build a previously booked but unregistered legacy purchase through the real accounting writer.
foreach ([801, 901] as $order) {
    seedLegacyPurchase($pdo, $runtime, $order);
}

$stockBefore = $pdo->query("SELECT cant_actual,compras FROM inv_mst_producto_existencias WHERE id=1")->fetch();
$ivaBefore = $pdo->query('SELECT SUM(valor_iva_compra) FROM resumen_iva_en_compra_y_venta')->fetchColumn();
$priorHistory = $pdo->query('SELECT * FROM mst_mov_credito_abonos ORDER BY id')->fetchAll();
[$edited, $replayed] = runPurchaseWriters($pdo, 801, 'edit');
expect($edited === $replayed && $edited === editPurchase($service), 'Edit replay differs from its actual confirmed receipt');
assertPurchaseBooks($pdo, 801, 6.75, [[1, 4.50], [4, 2.25]]);
assertPurchaseCredit($pdo, creditFor($pdo, 801), 6.75, 5.0, 17.25, 3);
expect($stockBefore === $pdo->query('SELECT cant_actual,compras FROM inv_mst_producto_existencias WHERE id=1')->fetch()
    && $ivaBefore === $pdo->query('SELECT SUM(valor_iva_compra) FROM resumen_iva_en_compra_y_venta')->fetchColumn()
    && $priorHistory === $pdo->query('SELECT * FROM mst_mov_credito_abonos ORDER BY id')->fetchAll(),
    'Editing repeated previously booked inventory, VAT or payment history');
$before = snapshotPurchases($pdo);
$pdo->exec('UPDATE rel_usuario_bodegas SET estado=0 WHERE id_usuario=1 AND id_bodega=5');
purchaseFailure(fn () => editPurchase($service), 403);
$pdo->exec('UPDATE rel_usuario_bodegas SET estado=1 WHERE id_usuario=1 AND id_bodega=5');
expect(snapshotPurchases($pdo) === $before, 'Revoked replay changed purchase state');
echo "Fresh legacy edit: concurrent replay, unchanged inventory and prior payments, reconciled VAT, accounts and installments\n";

$before = snapshotPurchases($pdo);
purchaseFailure(fn () => editPurchase($service, 901, 'purchase-rollback', '24.75'), 422);
expect(snapshotPurchases($pdo) === $before && !$runtime->inTransaction(), 'Late credit failure did not restore all purchase effects');
expect((int) $pdo->query('SELECT COUNT(*) FROM cnt_operaciones WHERE totalDebito<>totalCredito')->fetchColumn() === 0
    && (int) $pdo->query('SELECT SUM(valor_debito)=SUM(valor_credito) FROM cnt_transacciones')->fetchColumn() === 1,
    'Purchase cycle violates accounting balance');
echo "Late quota failure restored documents, journal, inventory, ledger, VAT and credit; accounting remained balanced\n";
