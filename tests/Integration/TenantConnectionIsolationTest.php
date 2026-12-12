<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Core\Database\ConnectionFactory;
use App\Core\Http\Request;
use App\Core\Tenancy\TenantRegistry;
use App\Core\Tenancy\TenantResolver;

$dotenv = Dotenv\Dotenv::createImmutable(dirname(__DIR__, 2));
$dotenv->safeLoad();

$expectedTenants = [
    'empresa-ux' => [
        'database' => 'jds_carwash_ux',
        'host' => 'localhost',
        'origin' => 'http://localhost:8081',
    ],
    'empresa-funcional' => [
        'database' => 'jds_carwash_test',
        'host' => 'jds-carwash.test',
        'origin' => 'http://jds-carwash.test:8081',
    ],
];
$registry = TenantRegistry::fromEnvironment();
$resolver = new TenantResolver($registry);
$factory = new ConnectionFactory();
$verifiedConnections = [];
$createdTables = [];
$tableName = 'tenant_isolation_' . bin2hex(random_bytes(6));
$quotedTable = '`' . $tableName . '`';

foreach ($expectedTenants as $tenantId => $target) {
    $tenant = $registry->find($tenantId);
    if ($tenant === null
        || !$tenant->isActive()
        || $tenant->databaseName() !== $target['database']
        || $tenant->databaseHost() !== '127.0.0.1'
        || $tenant->databasePort() !== 3307) {
        throw new RuntimeException("Refusing to test an unexpected tenant target: {$tenantId}");
    }

    $request = new Request(
        'GET',
        [
            'host' => $target['host'],
            'origin' => $target['origin'],
        ],
        [],
        [],
        ['SOFDLA_TENANT_ID' => $tenantId]
    );
    $connection = $factory->connect($resolver->resolve($request))->connection();
    $identity = $connection->query(
        'SELECT DATABASE() AS database_name, @@port AS port, CURRENT_USER() AS account_name'
    )->fetch(PDO::FETCH_ASSOC);

    if (($identity['database_name'] ?? null) !== $target['database']
        || (int) ($identity['port'] ?? 0) !== 3307
        || !str_starts_with((string) ($identity['account_name'] ?? ''), $tenant->databaseUsername() . '@')) {
        throw new RuntimeException("Refusing a database operation after tenant identity mismatch: {$tenantId}");
    }

    $verifiedConnections[$tenantId] = $connection;
}

if ($verifiedConnections['empresa-ux'] === $verifiedConnections['empresa-funcional']) {
    throw new RuntimeException('Each tenant must have an independent PDO connection');
}

try {
    foreach ($verifiedConnections as $tenantId => $connection) {
        $connection->exec(
            "CREATE TEMPORARY TABLE {$quotedTable} (
                id INT NOT NULL PRIMARY KEY,
                marker VARCHAR(32) NOT NULL
            ) ENGINE=InnoDB"
        );
        $createdTables[$tenantId] = $connection;
    }

    foreach ($verifiedConnections as $connection) {
        $connection->beginTransaction();
    }

    $markers = [
        'empresa-ux' => 'ux-only',
        'empresa-funcional' => 'functional-only',
    ];
    foreach ($verifiedConnections as $tenantId => $connection) {
        $insert = $connection->prepare("INSERT INTO {$quotedTable} (id, marker) VALUES (1, ?)");
        $insert->execute([$markers[$tenantId]]);
    }

    foreach ($verifiedConnections as $tenantId => $connection) {
        $marker = $connection->query("SELECT marker FROM {$quotedTable} WHERE id = 1")->fetchColumn();
        if ($marker !== $markers[$tenantId]) {
            throw new RuntimeException("Tenant write isolation failed: {$tenantId}");
        }
    }

    foreach ($verifiedConnections as $connection) {
        $connection->rollBack();
    }

    foreach ($verifiedConnections as $tenantId => $connection) {
        $count = (int) $connection->query("SELECT COUNT(*) FROM {$quotedTable}")->fetchColumn();
        if ($count !== 0) {
            throw new RuntimeException("Tenant rollback verification failed: {$tenantId}");
        }
    }

    echo "PASS: tenant connections, isolated temporary writes, and rollback verified.\n";
} finally {
    foreach ($verifiedConnections as $connection) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
    foreach ($createdTables as $connection) {
        $connection->exec("DROP TEMPORARY TABLE IF EXISTS {$quotedTable}");
    }
}
