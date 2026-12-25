<?php
declare(strict_types=1);

namespace App\Core\Tenancy;

use PDO;

final class TenantContext
{
    public function __construct(
        private TenantConfig $tenant,
        private PDO $connection,
        private bool $purchaseRuntime = false
    ) {}

    public function tenant(): TenantConfig
    {
        return $this->tenant;
    }

    public function tenantId(): string
    {
        return $this->tenant->id();
    }

    public function connection(): PDO
    {
        return $this->connection;
    }

    public function usesPurchaseRuntime(): bool
    {
        return $this->purchaseRuntime;
    }
}
