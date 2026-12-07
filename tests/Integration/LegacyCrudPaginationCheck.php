<?php
declare(strict_types=1);

use App\Core\Database\ConnectionFactory;
use App\Core\Http\Request;
use App\Modules\LegacyCrud\LegacyCrudRepository;
use App\Core\Tenancy\TenantRegistry;
use App\Core\Tenancy\TenantResolver;

require_once __DIR__ . '/../../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(dirname(__DIR__, 2));
$dotenv->safeLoad();
$registry = TenantRegistry::fromEnvironment();
$tenant = $registry->find('empresa-funcional');
if ($tenant === null
    || $tenant->databaseHost() !== '127.0.0.1'
    || $tenant->databasePort() !== 3307
    || $tenant->databaseName() !== 'jds_carwash_test') {
    fwrite(STDERR, "Refusing to run outside the isolated functional QA tenant.\n");
    exit(1);
}

$request = new Request(
    'GET',
    ['host' => 'jds-carwash.test'],
    [],
    [],
    ['SOFDLA_TENANT_ID' => 'empresa-funcional']
);
$tenant = (new TenantResolver($registry))->resolve($request);
$context = (new ConnectionFactory())->connect($tenant);
$connection = $context->connection();
$identity = $connection->query(
    'SELECT DATABASE() AS db_name, @@port AS port, CURRENT_USER() AS current_user_name'
)->fetch(PDO::FETCH_ASSOC);

if (($identity['db_name'] ?? null) !== 'jds_carwash_test'
    || (int) ($identity['port'] ?? 0) !== 3307
    || !str_starts_with((string) ($identity['current_user_name'] ?? ''), $tenant->databaseUsername() . '@')) {
    fwrite(STDERR, "Connected database identity does not match the isolated test target.\n");
    exit(1);
}

$table = 'phase32_pagination_' . bin2hex(random_bytes(6));
$quotedTable = '`' . $table . '`';

try {
    $connection->exec(
        "CREATE TEMPORARY TABLE {$quotedTable} (
            id INT NOT NULL PRIMARY KEY,
            label VARCHAR(20) NOT NULL
        ) ENGINE=InnoDB"
    );

    $insert = $connection->prepare("INSERT INTO {$quotedTable} (id, label) VALUES (?, ?)");
    foreach (range(1, 5) as $id) {
        $insert->execute([$id, "row-{$id}"]);
    }

    $repository = new LegacyCrudRepository($context);
    $firstPage = $repository->select($table, ['id', 'label'], [], [['id', 'ASC']], 2);
    $secondPage = $repository->select($table, ['id', 'label'], [], [['id', 'ASC']], 2, 2);
    $allRows = $repository->select($table, ['id', 'label'], [], [['id', 'ASC']]);

    if (array_column($firstPage, 'id') !== [1, 2]
        || array_column($secondPage, 'id') !== [3, 4]
        || count($allRows) !== 5) {
        throw new RuntimeException('Legacy CRUD pagination returned unexpected rows.');
    }

    try {
        $repository->select($table, ['id'], [], [['id', 'ASC']], null, 1);
        throw new RuntimeException('Pagination accepted an offset without a positive limit.');
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== 'El desplazamiento requiere un limite positivo') {
            throw $exception;
        }
    }

    fwrite(STDOUT, "PASS: ordered LIMIT/OFFSET and legacy unpaginated select verified.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "FAIL: {$exception->getMessage()}\n");
    exit(1);
} finally {
    $connection->exec("DROP TEMPORARY TABLE IF EXISTS {$quotedTable}");
}
