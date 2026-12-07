<?php
declare(strict_types=1);

namespace App\Core\Tenancy;

use App\Core\Http\Request;

final class TenantResolver
{
    public function __construct(private TenantRegistry $registry) {}

    public function resolve(Request $request): TenantConfig
    {
        $tenantId = trim((string) $request->serverValue('SOFDLA_TENANT_ID', ''));
        if ($tenantId === '') {
            throw new TenantResolutionException(
                'TENANT_CONTEXT_REQUIRED',
                400,
                'No se recibió el contexto empresarial autorizado'
            );
        }

        $tenant = $this->registry->find($tenantId);
        if ($tenant === null) {
            throw new TenantResolutionException(
                'TENANT_NOT_FOUND',
                404,
                'La empresa solicitada no está registrada'
            );
        }

        if (!$tenant->isActive()) {
            throw new TenantResolutionException(
                'TENANT_INACTIVE',
                403,
                'La empresa no está activa'
            );
        }

        $rawHost = $request->header('host') ?? '';
        $hostParts = parse_url('http://' . $rawHost);
        $host = is_array($hostParts) ? (string) ($hostParts['host'] ?? '') : '';
        if (!$tenant->allowsHost($host)) {
            throw new TenantResolutionException(
                'TENANT_HOST_MISMATCH',
                403,
                'El host no está autorizado para la empresa'
            );
        }

        $origin = $request->header('origin');
        if ($origin !== null && !$tenant->allowsOrigin($origin)) {
            throw new TenantResolutionException(
                'ORIGIN_NOT_ALLOWED',
                403,
                'El origen no está autorizado para la empresa'
            );
        }

        return $tenant;
    }
}
