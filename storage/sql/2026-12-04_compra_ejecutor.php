<?php
declare(strict_types=1);

$required = [
    'PHASE33_TEST_DB_HOST',
    'PHASE33_TEST_DB_PORT',
    'PHASE33_TEST_DB_NAME',
    'PHASE33_TEST_DB_USER',
    'PHASE33_TEST_DB_PASSWORD',
];

foreach ($required as $name) {
    if (getenv($name) === false || getenv($name) === '') {
        fwrite(STDERR, "BLOCKED: missing {$name}\n");
        exit(2);
    }
}

if (getenv('PHASE33_TEST_DB_HOST') !== '127.0.0.1'
    || getenv('PHASE33_TEST_DB_PORT') !== '3307'
    || getenv('PHASE33_TEST_DB_NAME') !== 'jds_carwash_test'
    || getenv('PHASE33_TEST_DB_USER') !== 'jds_phase3_test') {
    fwrite(STDERR, "BLOCKED: refused outside jds_carwash_test:3307\n");
    exit(2);
}

function phase33Fail(string $message): never
{
    fwrite(STDERR, "BLOCKED: {$message}\n");
    exit(2);
}

function phase33RunSql(string $mariadb, string $database, string $sqlFile): array
{
    $command = [
        $mariadb,
        '--host=127.0.0.1',
        '--port=3307',
        '--protocol=TCP',
        '--user=jds_phase3_test',
        $database,
    ];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, null, null);
    if (!is_resource($process)) {
        return ['exit' => 255, 'stdout' => '', 'stderr' => 'Could not start mariadb'];
    }
    $sql = file_get_contents($sqlFile);
    if (!is_string($sql)) {
        fclose($pipes[0]);
        proc_close($process);
        return ['exit' => 255, 'stdout' => '', 'stderr' => 'Could not read SQL file'];
    }
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return ['exit' => $exit, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

$host = getenv('PHASE33_TEST_DB_HOST');
$port = getenv('PHASE33_TEST_DB_PORT');
$database = getenv('PHASE33_TEST_DB_NAME');
$user = getenv('PHASE33_TEST_DB_USER');
$password = getenv('PHASE33_TEST_DB_PASSWORD');

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (Throwable $e) {
    phase33Fail('test database connection failed');
}

$identity = $pdo->query(
    'SELECT DATABASE() db_name, @@port port, VERSION() version, CURRENT_USER() effective_user'
)->fetch();
if (($identity['db_name'] ?? null) !== 'jds_carwash_test'
    || (int) ($identity['port'] ?? 0) !== 3307
    || !str_starts_with((string) ($identity['effective_user'] ?? ''), 'jds_phase3_test@127.0.0.1')) {
    phase33Fail('test database identity mismatch');
}

$requiredTables = [
    'documentos',
    'documentos_listado_productos',
    'tipos_de_documentos',
    'cnt_operaciones',
    'cnt_transacciones',
    'inv_mst_producto_existencias',
    'inv_mst_producto',
];
foreach ($requiredTables as $table) {
    $row = $pdo->prepare(
        'SELECT COUNT(*) c
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
    );
    $row->execute(['table' => $table]);
    if ((int) ($row->fetch()['c'] ?? 0) !== 1) {
        phase33Fail("missing required table {$table}");
    }
}

$nonInnoDb = $pdo->query(
    'SELECT COUNT(*) c
     FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_TYPE = "BASE TABLE"
       AND ENGINE <> "InnoDB"'
)->fetch();
if ((int) ($nonInnoDb['c'] ?? 0) !== 0) {
    phase33Fail('persistent tables include a non-InnoDB engine');
}

$grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
$operationalGrant = false;
foreach ($grants as $grant) {
    $grantText = (string) $grant;
    if (stripos($grantText, '`jds_carwash`') !== false) {
        $operationalGrant = true;
    }
    if (stripos($grantText, '*.*') !== false
        && stripos($grantText, 'GRANT USAGE ON *.*') !== 0) {
        $operationalGrant = true;
    }
}
if ($operationalGrant) {
    phase33Fail('test account has an operational or global grant');
}

$mariadb = 'C:\\wamp64\\bin\\mariadb\\mariadb11.5.2\\bin\\mariadb.exe';
$base = __DIR__;

putenv('MYSQL_PWD=' . $password);

$originalTrigger = $pdo->query('SHOW CREATE TRIGGER `documentos_AFTER_UPDATE`')->fetch();
$originalTriggerSql = is_array($originalTrigger)
    ? (string) ($originalTrigger['SQL Original Statement'] ?? '')
    : '';

$migrationFile = $base . DIRECTORY_SEPARATOR . '2026-12-04_compra_idempotencia_migracion.sql';
$triggerFile = $base . DIRECTORY_SEPARATOR . '2026-12-04_compra_trigger_idempotente.sql';
$purchaseGuardFile = $base . DIRECTORY_SEPARATOR . '2026-12-06_compra_edicion_segura.sql';

$migration = phase33RunSql($mariadb, $database, $migrationFile);
if ($migration['exit'] !== 0) {
    phase33Fail('idempotency migration failed: ' . trim($migration['stderr']));
}

$trigger = phase33RunSql($mariadb, $database, $triggerFile);
if ($trigger['exit'] !== 0) {
    if ($originalTriggerSql !== '') {
        try {
            $pdo->exec('DROP TRIGGER IF EXISTS `documentos_AFTER_UPDATE`');
            $pdo->exec($originalTriggerSql);
            echo "RECOVERED_ORIGINAL_TRIGGER=true\n";
        } catch (Throwable $e) {
            echo "RECOVERY_FAILED=true\n";
        }
    }
    phase33Fail('trigger migration failed: ' . trim($trigger['stderr']));
}

$purchaseGuard = phase33RunSql($mariadb, $database, $purchaseGuardFile);
if ($purchaseGuard['exit'] !== 0) {
    foreach ([
        'documentos_compra_guard_before_update',
        'documentos_compra_guard_before_delete',
        'compra_linea_guard_before_insert',
        'compra_linea_guard_before_update',
        'compra_linea_guard_before_delete',
        'compra_pago_guard_before_insert',
        'compra_pago_guard_before_update',
        'compra_pago_guard_before_delete',
    ] as $triggerName) {
        $pdo->exec('DROP TRIGGER IF EXISTS `' . $triggerName . '`');
    }
    phase33Fail('purchase edit guard migration failed: ' . trim($purchaseGuard['stderr']));
}

$applicationTable = $pdo->prepare(
    'SELECT COUNT(*) c
     FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = "documentos_compra_aplicaciones"'
);
$applicationTable->execute();
if ((int) ($applicationTable->fetch()['c'] ?? 0) !== 1) {
    phase33Fail('documents_compra_aplicaciones was not created');
}

$procedure = $pdo->prepare(
    'SELECT COUNT(*) c
     FROM information_schema.ROUTINES
     WHERE ROUTINE_SCHEMA = DATABASE()
       AND ROUTINE_NAME = "sp_aplicar_compra_idempotente"'
);
$procedure->execute();
if ((int) ($procedure->fetch()['c'] ?? 0) !== 1) {
    phase33Fail('idempotency procedure was not created');
}

$triggerRow = $pdo->prepare(
    'SELECT COUNT(*) c
     FROM information_schema.TRIGGERS
     WHERE TRIGGER_SCHEMA = DATABASE()
       AND TRIGGER_NAME = "documentos_AFTER_UPDATE"'
);
$triggerRow->execute();
if ((int) ($triggerRow->fetch()['c'] ?? 0) !== 1) {
    phase33Fail('documents trigger was not installed');
}

$purchaseGuardCount = $pdo->query(
    "SELECT COUNT(*) c
     FROM information_schema.TRIGGERS
     WHERE TRIGGER_SCHEMA = DATABASE()
       AND TRIGGER_NAME IN (
           'documentos_compra_guard_before_update',
           'documentos_compra_guard_before_delete',
           'compra_linea_guard_before_insert',
           'compra_linea_guard_before_update',
           'compra_linea_guard_before_delete',
           'compra_pago_guard_before_insert',
           'compra_pago_guard_before_update',
           'compra_pago_guard_before_delete'
       )"
)->fetch();
if ((int) ($purchaseGuardCount['c'] ?? 0) !== 8) {
    phase33Fail('purchase edit guard triggers were not all installed');
}

$tableEngine = $pdo->query(
    'SELECT ENGINE
     FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = "documentos_compra_aplicaciones"'
)->fetch();
if (($tableEngine['ENGINE'] ?? '') !== 'InnoDB') {
    phase33Fail('documentos_compra_aplicaciones engine is not InnoDB');
}

echo "INSTALLATION_VERIFIED=true\n";
