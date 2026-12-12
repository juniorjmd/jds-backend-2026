<?php
/**
 * Test de conexión a BD MySQL
 * Verifica que las credenciales son correctas
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dotenv\Dotenv;
use App\Core\Database\ConnectionFactory;
use App\Core\Http\Request;
use App\Core\Tenancy\TenantRegistry;
use App\Core\Tenancy\TenantResolver;

// Only tenant-specific QA configuration is accepted; legacy DB_* values are ignored.
$dotenv = Dotenv::createImmutable(__DIR__ . '/../..');
$dotenv->safeLoad();

try {
    $registry = TenantRegistry::fromEnvironment();
    $resolver = new TenantResolver($registry);
    $expected = [
        'empresa-ux' => ['database' => 'jds_carwash_ux', 'host' => 'jds-carwash-ux.test'],
        'empresa-funcional' => ['database' => 'jds_carwash_test', 'host' => 'jds-carwash.test'],
    ];

    foreach ($expected as $tenantId => $target) {
        $tenant = $registry->find($tenantId);
        if ($tenant === null
            || $tenant->databaseName() !== $target['database']
            || $tenant->databaseHost() !== '127.0.0.1'
            || $tenant->databasePort() !== 3307) {
            throw new RuntimeException("QA tenant configuration mismatch: {$tenantId}");
        }

        $request = new Request(
            'GET',
            ['host' => $target['host']],
            [],
            [],
            ['SOFDLA_TENANT_ID' => $tenantId]
        );
        $resolvedTenant = $resolver->resolve($request);
        $context = (new ConnectionFactory())->connect($resolvedTenant);
        $identity = $context->connection()->query(
            'SELECT DATABASE() AS database_name, @@port AS port, CURRENT_USER() AS account_name'
        )->fetch(PDO::FETCH_ASSOC);

        if (($identity['database_name'] ?? null) !== $target['database']
            || (int) ($identity['port'] ?? 0) !== 3307
            || !str_starts_with((string) ($identity['account_name'] ?? ''), $tenant->databaseUsername() . '@')) {
            throw new RuntimeException("QA database identity mismatch: {$tenantId}");
        }

        echo "PASS: {$tenantId} connected only to {$target['database']} on 127.0.0.1:3307\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: tenant database validation failed (' . get_class($e) . ")\n");
    exit(1);
}
