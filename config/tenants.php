<?php
declare(strict_types=1);

use App\Core\Tenancy\TenantConfig;

$get = static fn (string $key): string => trim((string) ($_ENV[$key] ?? ''));
$list = static fn (string $key): array => array_values(array_filter(
    array_map('trim', explode(',', $get($key))),
    static fn (string $value): bool => $value !== ''
));
$active = static fn (string $key): bool => filter_var($get($key), FILTER_VALIDATE_BOOLEAN);
$port = static fn (string $key): int => (int) $get($key);
$timeout = static fn (string $key): int => (int) ($get($key) ?: '10');

return [
    'empresa-ux' => new TenantConfig(
        'empresa-ux',
        $active('TENANT_UX_ACTIVE'),
        $list('TENANT_UX_HOSTS'),
        $list('TENANT_UX_ORIGINS'),
        $get('TENANT_UX_DB_HOST'),
        $port('TENANT_UX_DB_PORT'),
        $get('TENANT_UX_DB_DATABASE'),
        $get('TENANT_UX_DB_USERNAME'),
        $get('TENANT_UX_DB_PASSWORD'),
        $get('TENANT_UX_DB_CHARSET') ?: 'utf8mb4',
        $timeout('TENANT_UX_DB_TIMEOUT'),
        $get('TENANT_UX_DB_SSL_MODE') ?: 'disabled',
        $get('TENANT_UX_DB_SSL_CA') ?: null,
        $get('TENANT_UX_PURCHASE_DB_USERNAME') ?: null,
        $get('TENANT_UX_PURCHASE_DB_PASSWORD') ?: null
    ),
    'empresa-funcional' => new TenantConfig(
        'empresa-funcional',
        $active('TENANT_FUNCIONAL_ACTIVE'),
        $list('TENANT_FUNCIONAL_HOSTS'),
        $list('TENANT_FUNCIONAL_ORIGINS'),
        $get('TENANT_FUNCIONAL_DB_HOST'),
        $port('TENANT_FUNCIONAL_DB_PORT'),
        $get('TENANT_FUNCIONAL_DB_DATABASE'),
        $get('TENANT_FUNCIONAL_DB_USERNAME'),
        $get('TENANT_FUNCIONAL_DB_PASSWORD'),
        $get('TENANT_FUNCIONAL_DB_CHARSET') ?: 'utf8mb4',
        $timeout('TENANT_FUNCIONAL_DB_TIMEOUT'),
        $get('TENANT_FUNCIONAL_DB_SSL_MODE') ?: 'disabled',
        $get('TENANT_FUNCIONAL_DB_SSL_CA') ?: null
    ),
];
