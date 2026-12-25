<?php
declare(strict_types=1);
require __DIR__ . '/../../vendor/autoload.php';
use App\Core\Http\Request;
use App\Core\Tenancy\TenantConfig;
use App\Core\Tenancy\TenantContext;
use App\Modules\Auth\Repositories\AuthRepository;
use App\Modules\Documentos\Repositories\DocumentosRepository;
use App\Modules\Documentos\Services\DocumentosService;
use App\Modules\Ventas\Repositories\VentasRepository;
use App\Modules\Ventas\Services\VentasService;
$db = 'jds_credit_debit_offline';
$pipe = '\\\\.\\pipe\\JdsOrq4CreditOffline';
$mode = $argv[1] ?? '';
$pdo = connectReplica(in_array($mode, ['seller', 'purchase-worker'], true) ? 'codex_credit_runtime' : 'root');
function connectReplica(string $user, ?string $schema = null): PDO
{
    global $pipe, $db;
    $schema ??= $db;
    $connection = new PDO("mysql:host=.;unix_socket=$pipe;dbname=$schema;charset=utf8mb4", $user, '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($user === 'codex_credit_runtime') {
        $connection->exec("SET @jds_purchase_session_token = 'fixture-purchase-operator'");
    }
    return $connection;
}
$identity = $pdo->query('SELECT DATABASE() db, @@skip_networking offline,@@datadir datadir')->fetch();
if ($identity['db'] !== $db || (int) $identity['offline'] !== 1
    || basename(rtrim(str_replace('\\', '/', $identity['datadir']), '/')) !== 'orq4-mariadb-offline') {
    throw new RuntimeException('Expected isolated database');
}
$pdo->exec('SET SQL_SAFE_UPDATES=0');
$credit = (int) $pdo->query('SELECT id FROM mst_mov_credito WHERE comprobante=502')->fetchColumn();
function callId(PDO $pdo, string $sql): int {
    $stmt = $pdo->query($sql);
    $id = (int) ($stmt->fetch()['idIngresado'] ?? 0);
    $stmt->closeCursor();
    if ($id <= 0) throw new RuntimeException('No issued document');
    return $id;
}
function wallet(PDO $pdo, int $credit): array {
    return $pdo->query("SELECT totalAbonos,totalDevolucion,totalActual FROM mst_mov_credito WHERE id=$credit")->fetch();
}
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function paymentDraft(PDO $pdo, int $credit, int $amount, int $user = 1, int $invoice = 501): int
{
    $pdo->beginTransaction();
    $id = callId($pdo, "CALL crearNuevoDocumentoAbonoCxP($user,1,1)");
    $pdo->exec("INSERT INTO documentos_listado_productos (orden,tipoDocumento,idDocumento,idProducto,nombreProducto,presioVenta,presioSinIVa,IVA,cantidadVendida,valorTotal,usuario,hora,cant_real_descontada,id_externo_auxiliar,idDocBase,estado_linea_venta)
        VALUES ($id,4,$id,'FIX','Fixture',$amount,$amount,0,1,$amount,$user,CURTIME(),1,$credit,$invoice,'C')");
    $pdo->exec("INSERT INTO documentos_pagos (idDocumento,idMedioDePago,valorPagado,valorTotalAPagar,referencia)
        VALUES ($id,1,$amount,$amount,'Fixture transferencia')");
    $pdo->commit();
    return $id;
}
function closePayment(PDO $pdo, int $id): void
{
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE documentos SET tipoDocumentoFinal=3 WHERE orden=$id");
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}
function runtimeContext(PDO $pdo, string $db, bool $purchaseRuntime = true): TenantContext
{
    $tenant = new TenantConfig('qa-fixture', true, ['localhost'], ['http://localhost'], '.', 3306, $db, 'codex_credit_runtime', 'unused');
    return new TenantContext($tenant, $pdo, purchaseRuntime: $purchaseRuntime);
}
function runtimeAuth(TenantContext $context): object
{
    return new class(new AuthRepository($context)) {
        public function __construct(private AuthRepository $repository) {}
        public function resolve(Request $request): array {return ['success' => true, 'compact_user' => ['id' => 1]];}
        public function getUserWarehouseScopes(int $userId, bool $lock = false): array {return $this->repository->getUserWarehouseScopes($userId, $lock);}
        public function getUserSalesWarehouseScopes(int $userId, bool $lock = false): array {return $this->repository->getUserSalesWarehouseScopes($userId, $lock);}
    };
}
function refundService(PDO $pdo, string $db, bool $actualScopes = false): DocumentosService
{
    if ($actualScopes) {
        $context = runtimeContext($pdo, $db);
        return new DocumentosService(new Request('POST', [], [], [], []), runtimeAuth($context), new DocumentosRepository($context));
    }
    $tenant = new TenantConfig('qa-fixture', true, ['localhost'], ['http://localhost'], '.', 3306, $db, 'root', 'unused');
    $repository = new DocumentosRepository(new TenantContext($tenant, $pdo));
    $auth = new class {
        public function resolve(Request $request): array {return ['success' => true, 'compact_user' => ['id' => 1]];}
        public function getUserWarehouseScopes(int $userId): array {return [['idBodega' => 5, 'idEstablecimiento' => 1]];}
        public function getUserSalesWarehouseScopes(int $userId): array {return [['idBodega' => 5]];}
    };
    return new DocumentosService(new Request('POST', [], [], [], []), $auth, $repository);
}
function refundPayload(PDO $pdo, int $quantity, int $lineId = 501): array
{
    return [
        'idDocF' => $pdo->query('SELECT idDocumentoFinal FROM documentos WHERE orden=501')->fetchColumn(),
        'pdrReturn' => [['id' => $lineId, 'cnt' => $quantity]], 'payReturn' => [], 'exedente' => 0,
    ];
}
function assertWallet(PDO $pdo, int $credit, float $paid, float $returned, float $balance): void
{
    expect(array_map('floatval', array_values(wallet($pdo, $credit))) === [(float) $paid, (float) $returned, (float) $balance], 'Credit header did not reconcile');
    $quota = $pdo->query("SELECT SUM(totalPagado) pagado,SUM(totalActual) saldo,COUNT(*) cantidad FROM mst_mov_credito_cuotas WHERE id_cartera=$credit")->fetch();
    expect((float) $quota['pagado'] === (float) ($paid + $returned) && (float) $quota['saldo'] === (float) $balance && (int) $quota['cantidad'] === 2, 'Credit schedule did not reconcile');
}
function concurrentWithReconstruction(PDO $pdo, int $credit, string $operation, int $document = 0): void
{
    $pdo->beginTransaction();
    $pdo->query("CALL reconstruir_cuotas_compra_credito($credit)")->closeCursor();
    $process = proc_open([PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, $operation, (string) $document], [
        0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w'],
    ], $pipes);
    expect(is_resource($process), 'Worker could not start');
    fclose($pipes[0]);
    try {
        $waits = 0;
        for ($i = 0; $i < 50 && proc_get_status($process)['running']; $i++) {
            $waits = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS')->fetchColumn();
            if ($waits > 0) {
                break;
            }
            usleep(100000);
        }
        expect($waits > 0, 'Worker did not wait on a transaction lock');
        $pdo->commit();
        $error = stream_get_contents($pipes[2]);
        $output = stream_get_contents($pipes[1]);
        expect(str_contains($output, 'worker completed'), trim($error . ' ' . $output));
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
}

if (($argv[1] ?? '') === 'pay') {
    closePayment($pdo, (int) $argv[2]);
    echo "worker completed\n";
    exit;
}
if (($argv[1] ?? '') === 'refund') {
    refundService($pdo, $db)->createNotaDebitoDocument(refundPayload($pdo, 1), 'fixture-concurrent-refund');
    echo "worker completed\n";
    exit;
}

if (($argv[1] ?? '') === 'seller') {
    try {
        $receipt = refundService($pdo, $db, true)->createNotaDebitoDocument(refundPayload($pdo, 1, 502), $argv[2]);
        echo json_encode(['status' => 200, 'receipt' => $receipt], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    } catch (RuntimeException $error) {
        if ($error->getCode() !== 422) {
            throw $error;
        }
        echo json_encode(['status' => 422, 'reason' => $error->getMessage()], JSON_THROW_ON_ERROR);
    }
    exit;
}

if (($argv[1] ?? '') === 'delta') {
    require __DIR__ . '/PurchaseCreditJournalDelta.php';
    exit;
}

if (in_array($mode, ['purchase-cycle', 'purchase-worker', 'purchase-contention', 'purchase-permissions'], true)) {
    require __DIR__ . '/PurchaseCreditApplicationCycle.php';
    exit;
}

expect($credit > 0, 'The real account document trigger did not create the credit');
$payment = paymentDraft($pdo,$credit,20);
closePayment($pdo,$payment);
closePayment($pdo,$payment);
assertWallet($pdo,$credit,20,0,80);
expect((int) $pdo->query("SELECT COUNT(*) FROM mst_mov_credito_abonos WHERE comprobante=$payment AND fecha_creacion IS NOT NULL")->fetchColumn() === 1, 'Payment retry produced another ledger row');
expect((int) $pdo->query("SELECT COUNT(*) FROM cnt_operaciones WHERE idDocumento=$payment AND totalDebito=20 AND totalCredito=20")->fetchColumn() === 1, 'Payment did not finish its actual accounting');
expect((int) $pdo->query("SELECT COUNT(*) FROM vw_obj_documentos_pagos WHERE idDocumento=501 AND idMedioDePago=-1 AND valorPagado=20")->fetchColumn() === 1, 'Payment not shown once by the document view');
expect((int) $pdo->query("SELECT COUNT(*) FROM documentos_pagos WHERE idDocumento=501 AND idMedioDePago=-1")->fetchColumn() === 0, 'Credit payment rewrote a purchase payment');
echo "Paid and replayed through documentos_AFTER_UPDATE and sp_generar_abonos_credito\n";

$excess = paymentDraft($pdo,$credit,200);
try {
    closePayment($pdo,$excess);
    throw new RuntimeException('Excess payment accepted');
} catch (PDOException $error) {
    expect((int) ($error->errorInfo[1]??0) === 30021, 'Unexpected payment failure ' . $error->getMessage());
}
assertWallet($pdo,$credit,20,0,80);
expect((int) $pdo->query("SELECT tipoDocumentoFinal FROM documentos WHERE orden=$excess")->fetchColumn() === 4
    && (int) $pdo->query("SELECT COUNT(*) FROM cnt_operaciones WHERE idDocumento=$excess")->fetchColumn() === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM mst_mov_credito_abonos WHERE comprobante=$excess")->fetchColumn() === 0, 'Payment rollback left residue');

$service = refundService($pdo,$db);
$payload = refundPayload($pdo,1);
$result = $service->createNotaDebitoDocument($payload,'fixture-refund');
expect($service->createNotaDebitoDocument($payload,'fixture-refund') === $result, 'Refund replay changed the receipt');
assertWallet($pdo,$credit,20,10,70);
$refund = (int) $result['documentId'];
expect((int) $pdo->query("SELECT COUNT(*) FROM mst_mov_credito_abonos WHERE comprobante=$refund AND origen='devolucion' AND fecha_creacion IS NOT NULL")->fetchColumn() === 1, 'Refund was not registered exactly once');
$counts = fn (): array => $pdo->query("SELECT (SELECT COUNT(*) FROM documentos) documentos,(SELECT COUNT(*) FROM cnt_operaciones) operaciones,(SELECT COUNT(*) FROM documentos_compra_ediciones WHERE response_json IS NOT NULL) recibos,(SELECT cant_real_descontada FROM documentos_listado_productos WHERE id=501) cantidad")->fetch();
$before = $counts();
try {
    $service->createNotaDebitoDocument(refundPayload($pdo,8),'fixture-excess-refund');
    throw new RuntimeException('Excess refund accepted');
} catch (RuntimeException $error) {
    expect($error->getCode() === 422, 'Unexpected refund failure ' . $error->getMessage());
}
expect($before === $counts() && !$pdo->inTransaction(), 'Refund rollback left residue');
assertWallet($pdo,$credit,20,10,70);
echo "Refund through DocumentosService, retry, and actual payment/refund rollback passed\n";

$next = paymentDraft($pdo,$credit,5);
concurrentWithReconstruction($pdo,$credit,'pay',$next);
assertWallet($pdo,$credit,25,10,65);
concurrentWithReconstruction($pdo,$credit,'refund');
assertWallet($pdo,$credit,25,20,55);
echo "Real payment and refund waited for concurrent reconstruction and reconciled\n";

$pdo->exec("INSERT INTO documentos_compra_aplicaciones (id_documento,request_id,content_hash,estado,id_usuario)
    VALUES (501,'fixture-applied',REPEAT('a',64),'APLICADA',2)");
$next = paymentDraft($pdo,$credit,5,2);
closePayment($pdo,$next);
assertWallet($pdo,$credit,30,20,50);
expect((int) $pdo->query("SELECT COUNT(*) FROM documentos_pagos WHERE idDocumento=501")->fetchColumn() === 0, 'Payment mutated an applied purchase');
try {
    $pdo->exec("INSERT INTO documentos_pagos (idDocumento,idMedioDePago,valorPagado,valorTotalAPagar) VALUES (501,1,1,1)");
    throw new RuntimeException('Applied purchase guard weakened');
} catch (PDOException $error) {
    expect(str_contains($error->getMessage(),'PURCHASE_REVISION_REQUIRED'), 'Unexpected applied-purchase guard failure');
}
echo "Same operator opened and closed a payment without mutating the applied purchase\n";

$sourceBefore = $pdo->query('SELECT * FROM documentos WHERE orden=501')->fetch();
$linesBefore = $pdo->query('SELECT * FROM documentos_listado_productos WHERE orden=501 ORDER BY id')->fetchAll();
$stockBefore = $pdo->query('SELECT cant_actual,compras,reversiones FROM inv_mst_producto_existencias WHERE id=1')->fetch();
$pdo->beginTransaction();
$pdo->query('CALL sp_devolver_producto_nota_debito(502,1)')->closeCursor();
$pdo->commit();
expect($stockBefore === $pdo->query('SELECT cant_actual,compras,reversiones FROM inv_mst_producto_existencias WHERE id=1')->fetch(),
    'A standalone applied-return validation moved inventory');
$appliedPayload = refundPayload($pdo, 1, 502);
$applied = $service->createNotaDebitoDocument($appliedPayload, 'applied-physical');
expect($service->createNotaDebitoDocument($appliedPayload, 'applied-physical') === $applied,
    'Applied physical return replay changed the receipt');
$note = (int) $applied['documentId'];
$entries = $pdo->query("SELECT t.id_cuenta,t.valor_debito,t.valor_credito FROM cnt_transacciones t
    JOIN cnt_operaciones o ON o.id=t.cod_comprobante WHERE o.idDocumento=$note ORDER BY t.id_cuenta")->fetchAll();
expect(array_map(static fn(array $row): array => [(int)$row['id_cuenta'], (float)$row['valor_debito'], (float)$row['valor_credito']], $entries)
    === [[1,10.0,0.0],[2,0.0,2.0],[3,0.0,8.0]], 'The physical note did not reverse the precise VAT and inventory accounts');
expect((int)$pdo->query("SELECT COUNT(*) FROM cnt_operaciones WHERE idDocumento=$note")->fetchColumn()===1, 'More than one accounting operation per note');
assertWallet($pdo,$credit,30,30,40);
try {
    $service->createNotaDebitoDocument(refundPayload($pdo, 1, 502), 'applied-excess-quantity');
    throw new RuntimeException('Applied source quantity was reused');
} catch (RuntimeException $error) {
    expect($error->getCode() === 422, 'Unexpected quantity failure ' . $error->getMessage());
}
$cashPayload = array_replace(refundPayload($pdo, 1, 503), ['exedente'=>2, 'payReturn'=>[['id'=>1,'cnt'=>2]]]);
$service->createNotaDebitoDocument($cashPayload, 'applied-service-cash');
assertWallet($pdo,$credit,30,33,37);
$next = paymentDraft($pdo,$credit,5,2);
closePayment($pdo,$next);
assertWallet($pdo,$credit,35,33,32);
expect($sourceBefore === $pdo->query('SELECT * FROM documentos WHERE orden=501')->fetch()
    && $linesBefore === $pdo->query('SELECT * FROM documentos_listado_productos WHERE orden=501 ORDER BY id')->fetchAll(),
    'Debit note modified the source purchase or its lines');
$stock = $pdo->query('SELECT cant_actual,compras,reversiones FROM inv_mst_producto_existencias WHERE id=1')->fetch();
expect(array_map('floatval',array_values($stock)) === [47.0,17.0,3.0], 'Physical inventory did not preserve successive return totals');
expect((int)$pdo->query('SELECT COUNT(*) FROM cnt_operaciones WHERE totalDebito<>totalCredito')->fetchColumn()===0
    && (int)$pdo->query('SELECT COUNT(*) FROM (SELECT cod_comprobante FROM cnt_transacciones GROUP BY cod_comprobante
        HAVING SUM(valor_debito)<>SUM(valor_credito)) AS unbalanced')->fetchColumn()===0
    && (int)$pdo->query('SELECT SUM(valor_debito)=SUM(valor_credito) FROM cnt_transacciones')->fetchColumn()===1,
    'Accounting did not balance per operation and globally');
echo "Physical and service debit notes passed for an immutable applied purchase, including VAT and split settlement\n";
