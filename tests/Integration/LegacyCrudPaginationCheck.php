<?php
declare(strict_types=1);

use App\Core\Database\Connection;
use App\Modules\LegacyCrud\LegacyCrudRepository;

require_once __DIR__ . '/../../vendor/autoload.php';

$envMap = [
    'PHASE32_TEST_DB_HOST' => 'DB_HOST',
    'PHASE32_TEST_DB_PORT' => 'DB_PORT',
    'PHASE32_TEST_DB_NAME' => 'DB_DATABASE',
    'PHASE32_TEST_DB_USER' => 'DB_USERNAME',
    'PHASE32_TEST_DB_PASSWORD' => 'DB_PASSWORD',
];

foreach ($envMap as $source => $target) {
    $value = getenv($source);
    if ($value === false || $value === '') {
        fwrite(STDERR, "Missing required environment variable: {$source}\n");
        exit(1);
    }

    $_ENV[$target] = $value;
}

if (getenv('PHASE32_TEST_DB_HOST') !== '127.0.0.1'
    || getenv('PHASE32_TEST_DB_PORT') !== '3307'
    || getenv('PHASE32_TEST_DB_NAME') !== 'jds_carwash_test'
    || getenv('PHASE32_TEST_DB_USER') !== 'jds_phase3_test') {
    fwrite(STDERR, "Refusing to run outside the isolated jds_carwash_test database.\n");
    exit(1);
}

$connection = Connection::get();
$identity = $connection->query(
    'SELECT DATABASE() AS db_name, @@port AS port, CURRENT_USER() AS current_user_name'
)->fetch(PDO::FETCH_ASSOC);

if (($identity['db_name'] ?? null) !== 'jds_carwash_test'
    || (int) ($identity['port'] ?? 0) !== 3307
    || !str_starts_with((string) ($identity['current_user_name'] ?? ''), 'jds_phase3_test@')) {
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

    $repository = new LegacyCrudRepository();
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
