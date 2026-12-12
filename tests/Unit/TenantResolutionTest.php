<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Core\Database\ConnectionFactory;
use App\Core\Database\TenantConnectionException;
use App\Core\Http\Request;
use App\Core\Tenancy\TenantConfig;
use App\Core\Tenancy\TenantRegistry;
use App\Core\Tenancy\TenantResolutionException;
use App\Core\Tenancy\TenantResolver;

function tenantTestConfig(
    string $id = 'empresa-ux',
    bool $active = true,
    array $hosts = ['jds-carwash-ux.test'],
    array $origins = ['http://jds-carwash-ux.test:8081'],
    string $databaseName = 'jds_carwash_ux'
): TenantConfig {
    return new TenantConfig(
        $id,
        $active,
        $hosts,
        $origins,
        '127.0.0.1',
        3307,
        $databaseName,
        'tenant_test_user',
        'tenant_test_password'
    );
}

function tenantTestRequest(array $server = [], array $headers = []): Request
{
    return new Request('GET', $headers, [], [], $server);
}

function tenantTestExpectStatus(callable $action, int $status): void
{
    try {
        $action();
    } catch (TenantResolutionException $exception) {
        if ($exception->httpStatus === $status) {
            return;
        }

        throw new RuntimeException("Expected tenant resolution status $status, received {$exception->httpStatus}");
    }

    throw new RuntimeException("Expected tenant resolution status $status, but no exception was thrown");
}

$tenant = tenantTestConfig();
$resolver = new TenantResolver(new TenantRegistry(['empresa-ux' => $tenant]));
$resolved = $resolver->resolve(tenantTestRequest(
    ['SOFDLA_TENANT_ID' => 'empresa-ux'],
    [
        'host' => 'JDS-CARWASH-UX.TEST:8081',
        'origin' => 'http://jds-carwash-ux.test:8081',
        'x-tenant-id' => 'empresa-funcional',
    ]
));
if ($resolved->id() !== 'empresa-ux') {
    throw new RuntimeException('Client-supplied tenant headers must not select the tenant');
}

tenantTestExpectStatus(
    static fn () => $resolver->resolve(tenantTestRequest([], ['host' => 'jds-carwash-ux.test'])),
    400
);
tenantTestExpectStatus(
    static fn () => $resolver->resolve(tenantTestRequest(
        ['SOFDLA_TENANT_ID' => 'empresa-unknown'],
        ['host' => 'jds-carwash-ux.test']
    )),
    404
);
tenantTestExpectStatus(
    static fn () => (new TenantResolver(new TenantRegistry([
        'empresa-ux' => tenantTestConfig(active: false),
    ])))->resolve(tenantTestRequest(
        ['SOFDLA_TENANT_ID' => 'empresa-ux'],
        ['host' => 'jds-carwash-ux.test']
    )),
    403
);
tenantTestExpectStatus(
    static fn () => $resolver->resolve(tenantTestRequest(
        ['SOFDLA_TENANT_ID' => 'empresa-ux'],
        ['host' => 'jds-carwash.test']
    )),
    403
);
tenantTestExpectStatus(
    static fn () => $resolver->resolve(tenantTestRequest(
        ['SOFDLA_TENANT_ID' => 'empresa-ux'],
        ['host' => 'jds-carwash-ux.test', 'origin' => 'http://evil.test']
    )),
    403
);

$protectedDatabaseRejected = false;
try {
    new TenantRegistry([
        'empresa-ux' => tenantTestConfig(databaseName: 'jds_carwash'),
    ]);
} catch (InvalidArgumentException) {
    $protectedDatabaseRejected = true;
}
if (!$protectedDatabaseRejected) {
    throw new RuntimeException('Tenant configuration must not target the operational database');
}

try {
    (new ConnectionFactory())->connect(tenantTestConfig(active: false));
} catch (TenantConnectionException) {
    echo "Tenant resolution unit checks passed.\n";
    return;
}

throw new RuntimeException('Inactive tenants must not open database connections');
