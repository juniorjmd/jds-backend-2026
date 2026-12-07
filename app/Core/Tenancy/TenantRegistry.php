<?php
declare(strict_types=1);

namespace App\Core\Tenancy;

final class TenantRegistry
{
    private const INITIAL_DATABASES = [
        'empresa-ux' => 'jds_carwash_ux',
        'empresa-funcional' => 'jds_carwash_test',
    ];

    /** @param array<string, TenantConfig> $tenants */
    public function __construct(private array $tenants)
    {
        foreach ($this->tenants as $id => $tenant) {
            if (!$tenant instanceof TenantConfig
                || $tenant->id() !== $id
                || ($tenant->databaseName() !== (self::INITIAL_DATABASES[$id] ?? null))) {
                throw new \InvalidArgumentException('Invalid tenant registry entry');
            }
        }
    }

    public static function fromEnvironment(): self
    {
        $tenants = require dirname(__DIR__, 3) . '/config/tenants.php';
        if (!is_array($tenants)) {
            throw new \RuntimeException('Tenant registry configuration is invalid');
        }

        return new self($tenants);
    }

    public function find(string $id): ?TenantConfig
    {
        return $this->tenants[$id] ?? null;
    }
}
