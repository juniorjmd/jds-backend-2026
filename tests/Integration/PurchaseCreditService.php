<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Core\Http\Request;
use App\Core\Tenancy\TenantConfig;
use App\Core\Tenancy\TenantContext;
use App\Modules\Ventas\Repositories\VentasRepository;
use App\Modules\Ventas\Services\VentasService;

// The named pipe and database belong to the disposable fixture, never WAMP.
$database = 'jds_credit_offline_fixture';
$pipe = '\\\\.\\pipe\\JdsOrq4CreditOffline';
$pdo = new PDO("mysql:host=.;unix_socket=$pipe;dbname=$database;charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$identity = $pdo->query('SELECT DATABASE() AS db, @@skip_networking AS offline, @@datadir AS datadir')->fetch();
if ($identity['db'] !== $database || (int) $identity['offline'] !== 1
    || basename(rtrim(str_replace('\\', '/', $identity['datadir']), '/')) !== 'orq4-mariadb-offline') {
    throw new RuntimeException('The service test requires the disposable MariaDB fixture');
}

$tenant = new TenantConfig('orq4-fixture', true, ['localhost'], ['http://localhost'], '.', 3306, $database, 'root', 'unused');
$repository = new VentasRepository(new TenantContext($tenant, $pdo));
$auth = new class {
    public function resolve(Request $request): array
    {
        return ['success' => true, 'compact_user' => ['id' => 1]];
    }
};
$service = new VentasService(new Request('POST', [], [], [], []), $auth, $repository);

function checkCredit(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

checkCredit($repository->hasInitialPurchaseCreditSchedule(8), 'Valid initial schedule rejected');
$pdo->beginTransaction();
$pdo->exec('UPDATE mst_mov_credito_cuotas SET numero_cuota = 1 WHERE id_cartera = 8 AND numero_cuota = 2');
checkCredit(!$repository->hasInitialPurchaseCreditSchedule(8), 'Duplicate installment accepted');
$pdo->rollBack();
$pdo->beginTransaction();
$pdo->exec('UPDATE mst_mov_credito_cuotas SET abono = 2 WHERE id_cartera = 8 AND numero_cuota = 1');
checkCredit(!$repository->hasInitialPurchaseCreditSchedule(8), 'Pending payment accepted');
$pdo->rollBack();
$pdo->beginTransaction();
$pdo->exec('UPDATE mst_mov_credito_cuotas SET totalPagado = 55 WHERE id_cartera = 8 AND numero_cuota = 1');
$pdo->exec('UPDATE mst_mov_credito SET totalActual = 45 WHERE id = 8');
checkCredit(!$repository->hasInitialPurchaseCreditSchedule(8), 'Negative individual balance accepted');
$pdo->rollBack();

$payment = static fn (int $amount): array => [['idMedioDePago' => 1, 'valorPagado' => $amount]];
$stateQuery = static fn (): array => $pdo->query(
    "SELECT d.campo_info_3, p.valorPagado, c.abonoInicial, c.totalAbonos, c.totalActual,
            q.id, q.totalPagado, (SELECT COUNT(*) FROM documentos_compra_ediciones WHERE response_json IS NOT NULL) AS receipts
     FROM documentos d JOIN documentos_pagos p ON p.idDocumento = d.orden
     JOIN mst_mov_credito c ON c.idFacturaVenta = d.orden
     JOIN mst_mov_credito_cuotas q ON q.id_cartera = c.id
     WHERE d.orden = 600"
)->fetch();
$before = $stateQuery();
try {
    $service->updatePurchaseCreditPayments(600, $payment(50), 1, 30, 'FAIL', 3, 1, '2027-01-01', 'edit-with-excess');
    throw new RuntimeException('Edit accepted prior payments exceeding the new principal');
} catch (RuntimeException $error) {
    checkCredit($error->getCode() === 422, 'Expected the incompatible balance error');
    checkCredit(!$pdo->inTransaction() && $stateQuery() === $before, 'Edit did not roll back all persisted effects');
}

$response = $service->updatePurchaseCreditPayments(600, $payment(30), 1, 30, 'SAVED', 3, 1, '2027-01-01', 'valid-edit');
$after = $stateQuery();
checkCredit($after['campo_info_3'] === 'SAVED' && (float) $after['valorPagado'] === 30.0
    && (float) $after['totalAbonos'] === 60.0 && (float) $after['totalPagado'] === 60.0
    && (float) $after['totalActual'] === 10.0 && (int) $after['receipts'] === 1, 'Edit did not reconcile its persisted balance');
$retry = $service->updatePurchaseCreditPayments(600, $payment(30), 1, 30, 'SAVED', 3, 1, '2027-01-01', 'valid-edit');
checkCredit($retry === $response && $stateQuery() === $after, 'Retry reconstructed the schedule again');
echo "native PDO initial schedule, credit edit, rollback and retry passed\n";
