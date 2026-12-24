<?php
declare(strict_types=1);

use App\Core\Http\Request;
use App\Modules\Compras\Support\PurchaseContentCanonicalizer;
use App\Modules\Ventas\Repositories\VentasRepository;
use App\Modules\Ventas\Services\VentasService;

function assertDenied(callable $operation, int $code): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        if ($error->getCode() === $code) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected rejection $code");
}

function businessSnapshot(PDO $pdo): array
{
    return $pdo->query('CHECKSUM TABLE documentos, documentos_listado_productos, documentos_pagos,
        mst_mov_credito, mst_mov_credito_cuotas, mst_mov_credito_abonos, cnt_operaciones,
        cnt_transacciones, inv_mst_producto_existencias, documentos_compra_ediciones,
        mst_per_empleados, contadores, documentos_compra_aplicaciones')->fetchAll();
}

function raceFirstSeller(PDO $pdo): array
{
    $workers = [];
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT id FROM inv_bodegas WHERE id=6 FOR UPDATE')->closeCursor();
        foreach (['seller-first', 'seller-second'] as $key) {
            $process = proc_open([PHP_BINARY, '-c', php_ini_loaded_file(), __DIR__ . '/PurchaseCreditQaPaths.php', 'seller', $key],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            expect(is_resource($process), 'Seller worker could not start');
            fclose($pipes[0]);
            $workers[$key] = [$process, $pipes];
        }
        for ($attempt = 0; $attempt < 80; ++$attempt) {
            $waiting = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE USER='codex_credit_runtime' AND DB=DATABASE() AND INFO LIKE '%inv_bodegas%FOR UPDATE%'")->fetchColumn();
            if ($waiting === 2) {
                break;
            }
            usleep(50000);
        }
        $pdo->commit();
        $outcomes = [];
        foreach ($workers as $key => [$process, $pipes]) {
            stream_set_timeout($pipes[1], 12);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            expect($output !== false && $output !== '' && $error === '', "Seller worker $key failed: $error");
            $outcomes[$key] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        }
        expect($waiting === 2, 'Expected two simultaneous warehouse waits. Observed ' . $waiting
            . '. Outcomes: ' . json_encode(array_column($outcomes, 'status'), JSON_THROW_ON_ERROR));
        return $outcomes;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($workers as [$process, $pipes]) {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }
}

$runtime = connectReplica('codex_credit_runtime');
expect(str_starts_with((string) $runtime->query('SELECT CURRENT_USER()')->fetchColumn(), 'codex_credit_runtime@'),
    'The PHP paths must execute as the restricted runtime');
$pdo->exec("INSERT INTO inv_bodegas (id,nombre,usuario_creacion,estado) VALUES (6,'Fixture secundaria',1,1);
    INSERT INTO establecimiento (id,nombre,idAuxiliar,nombreAuxiliar,idBodegaStock,idBodegaVitual,NameBodegaStock,
        NameBodegaVirtual,estockExistencia,NameBodegaExistencia,direccion,logo)
    VALUES (906,'Fixture secundaria',1,'QA',6,6,'Fixture 2','Fixture 2',6,'Fixture 2','','');
    INSERT INTO cajas (id,nombre,establecimiento) VALUES (905,'Fixture origen',1),(906,'Fixture secundaria',906);
    INSERT INTO rel_usuario_cajas (idUsuario,idCaja) VALUES (1,905),(1,906);
    INSERT INTO rel_usuario_bodegas (id_usuario,id_bodega) VALUES (1,5),(1,6);
    UPDATE inv_mst_producto_existencias SET cant_actual=5,compras=5 WHERE id_producto='FIX' AND id_bodega=6;
    UPDATE documentos_listado_productos SET id_existencia=(
        SELECT id FROM inv_mst_producto_existencias WHERE id_producto='FIX' AND id_bodega=6
    ) WHERE id=502;
    INSERT INTO documentos_pagos (idDocumento,idMedioDePago,valorPagado,valorTotalAPagar) VALUES (501,1,1,1);
    INSERT INTO documentos_compra_aplicaciones (id_documento,request_id,content_hash,estado,id_usuario)
    VALUES (501,'fixture-applied',REPEAT('a',64),'APLICADA',2);");

expect((int) $pdo->query('SELECT COUNT(*) FROM mst_per_empleados WHERE idPersona=1')->fetchColumn() === 0,
    'First-seller condition missing');
$beforeDocumentCount = (int) $pdo->query('SELECT COUNT(*) FROM documentos')->fetchColumn();
$outcomes = raceFirstSeller($pdo);
$status = array_column($outcomes, 'status');
sort($status);
expect($status === [200, 422], 'Expected one confirmed note and one quantity rejection: '
    . json_encode(array_column($outcomes, 'reason'), JSON_THROW_ON_ERROR));
$winner = array_key_first(array_filter($outcomes, static fn (array $result): bool => $result['status'] === 200));
$receipt = $outcomes[$winner]['receipt'];
expect((int) $pdo->query('SELECT COUNT(*) FROM documentos')->fetchColumn() === $beforeDocumentCount + 1
    && (int) $pdo->query('SELECT COUNT(*) FROM mst_per_empleados WHERE idPersona=1')->fetchColumn() === 1
    && (int) $pdo->query('SELECT COUNT(*) FROM documentos_compra_ediciones')->fetchColumn() === 1
    && (int) $pdo->query("SELECT cant_actual FROM inv_mst_producto_existencias WHERE id_producto='FIX' AND id_bodega=6")->fetchColumn() === 4,
    'Concurrent writer left extra vendor, inventory, document or receipt effects');
assertWallet($pdo, $credit, 0, 10, 90);
echo "Two first-seller writers reconciled: one 200, one 422, one seller and one confirmed note\n";

$refund = refundService($runtime, $db, true);
$payload = refundPayload($runtime, 1, 502);
$before = businessSnapshot($pdo);
expect($refund->createNotaDebitoDocument($payload, $winner) === $receipt, 'Replay required remaining quantity');
$pdo->exec('DELETE FROM rel_usuario_cajas WHERE idUsuario=1 AND idCaja=906');
assertDenied(fn () => $refund->createNotaDebitoDocument($payload, $winner), 403);
$pdo->exec('INSERT INTO rel_usuario_cajas (idUsuario,idCaja) VALUES (1,906); DELETE FROM rel_usuario_cajas WHERE idUsuario=1 AND idCaja=905');
assertDenied(fn () => $refund->createNotaDebitoDocument($payload, $winner), 403);
$pdo->exec('INSERT INTO rel_usuario_cajas (idUsuario,idCaja) VALUES (1,905)');
expect(businessSnapshot($pdo) === $before, 'Authorization or replay mutated journal or commercial tables');
echo "Journal replay requires current document and line scopes, and succeeds with exhausted quantity\n";

$pdo->exec('UPDATE inv_mst_producto_existencias SET cant_actual=1 WHERE id=1');
$before = businessSnapshot($pdo);
assertDenied(fn () => $refund->createNotaDebitoDocument(refundPayload($runtime, 2, 501), 'late-stock-failure'), 422);
expect(businessSnapshot($pdo) === $before && !$runtime->inTransaction(), 'Late stock failure changed business data');
echo "Late rejection rolled back the whole note and journal claim\n";

$context = runtimeContext($runtime, $db);
$purchaseRepository = new VentasRepository($context);
$purchase = new VentasService(new Request('POST', [], [], [], []), runtimeAuth($context), $purchaseRepository);
$payments = $purchaseRepository->getDocumentPayments(501);
$first = $purchase->assignPurchaseCreditPayments(501, $payments, 2, 30, 'fixture-applied');
expect(($first['data']['documentoFinal']['resumen']['idempotente'] ?? false) === true, 'Legacy purchase receipt was not saved');
$before = businessSnapshot($pdo);
$pdo->exec('UPDATE rel_usuario_bodegas SET estado=0 WHERE id_usuario=1 AND id_bodega=6');
assertDenied(fn () => $purchase->assignPurchaseCreditPayments(501, $payments, 2, 30, 'fixture-applied'), 403);
$pdo->exec('UPDATE rel_usuario_bodegas SET estado=1 WHERE id_usuario=1 AND id_bodega=6');
expect($purchase->assignPurchaseCreditPayments(501, $payments, 2, 30, 'fixture-applied') === $first
    && businessSnapshot($pdo) === $before, 'Purchase application replay changed data');

$pdo->exec("INSERT INTO documentos (orden,tipoDocumentoFinal,establecimiento,caja,fecha,hora,usuario,cliente,valorTotal)
    VALUES (601,5,1,1,CURDATE(),CURTIME(),2,1,30);
    INSERT INTO documentos (orden,tipoDocumentoFinal,establecimiento,caja,fecha,hora,usuario,cliente,valorParcial,valorTotal,
        campo_info_3,campo_auxiliar_2,campo_auxiliar_3)
    SELECT 602,2,1,1,CURDATE(),CURTIME(),2,1,30,30,idDocumentoFinal,2,30 FROM documentos WHERE orden=601;");
$edit = fn () => $purchase->updatePurchaseCreditPayments(601, $payments, 2, 30, 'FX', 1, 1, '2026-12-23', 'fixture-edit');
$before = businessSnapshot($pdo);
try {
    $edit();
    throw new RuntimeException('Expected the inherited fresh edit failure in this replica');
} catch (PDOException $error) {
    expect((int) ($error->errorInfo[1] ?? 0) === 1442, 'Fresh edit failed with an unexpected SQL error');
}
expect(businessSnapshot($pdo) === $before, 'Fresh edit failure did not roll back');

// Seed a historical receipt through the actual journal to isolate replay from the inherited editing trigger.
$document = json_decode($purchaseRepository->getDocumentObjectRow(601, true)['objeto'], true, 512, JSON_THROW_ON_ERROR);
$edited = ['error' => 'ok', 'numdata' => 1, 'data' => ['documentoFinal' => $document]];
$key = hash('sha256', 'fixture-edit');
$fingerprint = hash('sha256', json_encode([1, 601, 2, 30, 'FX', 1, 1, '2026-12-23',
    PurchaseContentCanonicalizer::hash([], [], $payments),
], JSON_THROW_ON_ERROR));
$purchaseRepository->beginTransaction();
expect($purchaseRepository->claimPurchaseCreditRequest($key, $fingerprint) === null, 'Rollback left the edit key in use');
$purchaseRepository->savePurchaseCreditResponse($key, $edited);
$purchaseRepository->commitTransaction();
$before = businessSnapshot($pdo);
$pdo->exec('UPDATE rel_usuario_bodegas SET estado=0 WHERE id_usuario=1 AND id_bodega=5');
assertDenied($edit, 403);
$pdo->exec('UPDATE rel_usuario_bodegas SET estado=1 WHERE id_usuario=1 AND id_bodega=5');
expect($edit() === $edited && businessSnapshot($pdo) === $before, 'Purchase edit replay changed data');
echo "Purchase application and historical edit replay enforce current stock scope; fresh legacy edit SQL 1442 rolled back\n";

$next = paymentDraft($runtime, $credit, 5, 1);
closePayment($runtime, $next);
assertWallet($pdo, $credit, 5, 10, 85);

echo "Restricted runtime completed actual note, purchase journal and payment paths\n";
