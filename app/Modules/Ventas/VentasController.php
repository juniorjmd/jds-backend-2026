<?php
declare(strict_types=1);

namespace App\Modules\Ventas;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Ventas\Services\VentasService;

class VentasController
{
    private Request $request;
    private VentasService $service;

    public function __construct(Request $request, VentasService $service)
    {
        $this->request = $request;
        $this->service = $service;
    }

    public function assignPurchaseCreditPayments(): void
    {
        try {
            $result = $this->service->assignPurchaseCreditPayments(
                documentOrder: (int) $this->request->input('ordenDocumento', 0),
                payments: $this->normalizePayments($this->request->input('pagos', [])),
                installments: (int) $this->request->input('numCuotas', 1),
                installmentDays: (int) $this->request->input('numDiasCuotas', 30),
                requestId: (string) $this->request->input('_request_id', '')
            );

            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendPurchaseLegacyError($e);
        }
    }

    public function updatePurchaseCreditPayments(): void
    {
        try {
            $result = $this->service->updatePurchaseCreditPayments(
                documentOrder: (int) $this->request->input('ordenDocumento', 0),
                payments: $this->normalizePayments($this->request->input('pagos', [])),
                installments: (int) $this->request->input('numCuotas', 1),
                installmentDays: (int) $this->request->input('numDiasCuotas', 30),
                externalInvoice: (string) $this->request->input('facturaExterna', ''),
                supplierId: (int) $this->request->input('proveedor', 0),
                establishmentId: (int) $this->request->input('establecimiento', 0),
                date: (string) $this->request->input('fecha', ''),
                requestId: (string) $this->request->input('_request_id', '')
            );

            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendPurchaseLegacyError($e);
        }
    }

    public function assignSalesCreditPayments(): void
    {
        try {
            $result = $this->service->assignSalesCreditPayments(
                documentOrder: (int) $this->request->input('ordenDocumento', 0),
                payments: $this->normalizePayments($this->request->input('pagos', [])),
                installments: (int) $this->request->input('numCuotas', 1),
                installmentDays: (int) $this->request->input('numDiasCuotas', 30),
                remision: (bool) $this->request->input('remision', false)
            );

            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    public function assignCreditInstallmentPayment(): void
    {
        try {
            $result = $this->service->assignCreditInstallmentPayment(
                documentOrder: (int) $this->request->input('ordenDocumento', 0),
                payments: $this->normalizePayments($this->request->input('pagos', []))
            );

            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    public function assignDocumentPayments(): void
    {
        try {
            $result = $this->service->assignDocumentPayments(
                documentOrder: (int) $this->request->input('ordenDocumento', 0),
                payments: $this->normalizePayments($this->request->input('pagos', []))
            );

            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    public function insertSaleProduct(): void
    {
        try {
            $result = $this->service->insertProductSale(
                productId: (string) $this->request->input('producto_enviado', ''),
                quantity: (int) $this->request->input('cantidadVenta', 0),
                documentOrder: (int) $this->request->input('documento', 0),
                price: (array) $this->request->input('precioVenta', []),
                validateExistence: (bool) $this->request->input('validarExistencia', true)
            );

            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    private function normalizePayments(mixed $payments): array
    {
        if (is_string($payments)) {
            $decoded = json_decode($payments, true);
            return is_array($decoded) ? $decoded : [];
        }

        return is_array($payments) ? $payments : [];
    }

    private function sendLegacyPayload(array $payload): void
    {
        (new Response())
            ->status(200)
            ->json($payload)
            ->send();
    }

    private function sendLegacyError(\Throwable $e): void
    {
        (new Response())
            ->status(200)
            ->json([
                'error' => $e->getMessage(),
                'msg' => $e->getMessage(),
                'numdata' => 0,
                'data' => [],
            ])
            ->send();
    }

    private function sendPurchaseLegacyError(\Throwable $e): void
    {
        $errorCode = (string) $e->getCode();
        $httpStatus = $errorCode === '45000' ? 409 : (int) $errorCode;
        if ($httpStatus < 400 || $httpStatus >= 500) {
            $httpStatus = 200;
        }

        (new Response())
            ->status($httpStatus)
            ->json([
                'error' => $e->getMessage(),
                'msg' => $e->getMessage(),
                'numdata' => 0,
                'data' => [],
            ])
            ->send();
    }
}
