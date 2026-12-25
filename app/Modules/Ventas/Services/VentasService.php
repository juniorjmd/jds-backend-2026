<?php
declare(strict_types=1);

namespace App\Modules\Ventas\Services;

use App\Core\Http\Request;
use App\Modules\Compras\Support\PurchaseContentCanonicalizer;
use App\Modules\Compras\Support\PurchaseTransactionRetry;
use App\Modules\Ventas\Repositories\VentasRepository;

class VentasService
{
    public function __construct(
        private Request $request,
        private $authContext,
        private VentasRepository $repository
    ) {
    }

    public function assignDocumentPayments(int $documentOrder, array $payments): array
    {
        $this->ensureAuthenticated();
        $this->validateDocumentOrder($documentOrder);
        $summary = $this->replacePayments($documentOrder, $payments);

        return [
            'error' => 'ok',
            'numdata' => 1,
            'data' => [
                'documentoFinal' => [
                    'orden' => $documentOrder,
                    'pagosRegistrados' => $summary['count'],
                    'valorTotalPagado' => $summary['total'],
                ],
            ],
        ];
    }

    public function assignPurchaseCreditPayments(
        int $documentOrder,
        array $payments,
        int $installments = 1,
        int $installmentDays = 30,
        string $requestId = ''
    ): array {
        $userId = $this->requireAuthenticatedUserId();
        $this->validateDocumentOrder($documentOrder);
        $this->validatePurchaseCreditPlan($installments, $installmentDays);
        $summary = $this->summarizePayments($payments);
        $requestId = $this->normalizeRequestId($requestId);
        $paymentHash = $this->purchaseCreditPaymentHash($payments);
        $plan = ['num_cuotas' => $installments, 'num_dias_cuotas' => $installmentDays];
        $fingerprint = hash('sha256', json_encode(
            [$documentOrder, $installments, $installmentDays, $paymentHash],
            JSON_THROW_ON_ERROR
        ));

        $repository = $this->repository();
        return PurchaseTransactionRetry::run(function () use (
            $repository, $documentOrder, $userId, $requestId, $fingerprint, $plan,
            $payments, $paymentHash, $installments, $installmentDays, $summary
        ): array {
            $repository->beginPurchaseTransaction();
            try {
                $document = $repository->lockDocumentForUpdate($documentOrder);
                if ($document === null) {
                    throw new \RuntimeException('El documento enviado no existe', 404);
                }
                $origin = (int) ($document['establecimiento'] ?? 0);
                $repository->lockPurchaseEstablishments($origin);
                $this->assertPurchaseCreditScope($userId, $documentOrder, $origin);

                $byRequest = $repository->getPurchaseApplicationByRequestId($requestId);
                if ($byRequest !== null && ((int) $byRequest['id_documento'] !== $documentOrder
                        || $byRequest['estado'] !== 'APLICADA')) {
                    throw new \RuntimeException('El request_id ya fue usado o la solicitud fue reversada', 409);
                }
                $application = $byRequest ?? $repository->getPurchaseApplication($documentOrder);
                $alreadyApplied = ($application['estado'] ?? '') === 'APLICADA';
                $appliedRequest = $alreadyApplied ? (string) $application['request_id'] : $requestId;
                $receiptKey = hash('sha256', 'compra_credito_alta:' . $appliedRequest);
                $receipt = $repository->claimPurchaseCreditRequest($receiptKey, $fingerprint);

                if ($alreadyApplied) {
                    [$account, $movement] = $this->requirePurchaseCreditLinks($document);
                    if (!$this->matchesPurchaseCreditPlan($account, $movement, $installments, $installmentDays)) {
                        throw new \RuntimeException('La compra ya fue aplicada con un calendario distinto', 409);
                    }
                    if ($receipt !== null) {
                        $receipt['data']['documentoFinal']['resumen']['idempotente'] = true;
                        $repository->commitTransaction();
                        return $receipt;
                    }
                    // An application created before receipts is replayable only
                    // when its persisted plan and initial payments match.
                    if ($paymentHash !== $this->purchaseCreditPaymentHash($repository->getDocumentPayments($documentOrder))) {
                        throw new \RuntimeException('La compra ya fue aplicada con pagos distintos', 409);
                    }
                    $contentHash = (string) $application['content_hash'];
                } else {
                    if ($receipt !== null) {
                        throw new \RuntimeException('La respuesta guardada no tiene una aplicación vigente', 409);
                    }
                    $payload = $repository->getPurchaseIdempotencyPayload($documentOrder);
                    $contentHash = PurchaseContentCanonicalizer::hash(
                        $plan + ($payload['document'] ?? []),
                        $payload['lines'] ?? [],
                        $payments
                    );
                    $repository->replaceDocumentPayments($documentOrder, $payments);
                    $revision = (int) ($application['revision'] ?? 0) + 1;
                    $repository->setPurchaseApplicationContext($documentOrder, $requestId, $contentHash, $revision, $userId);
                    try {
                        $repository->updatePurchaseCreditDocument($documentOrder);
                    } finally {
                        $repository->clearPurchaseApplicationContext();
                    }
                    $document = $this->requireDocumentRow($documentOrder);
                    $accountOrder = $repository->insertAccountDocumentFromBase(
                        $document,
                        'comprobante_cuentas_por_pagar',
                        'cuenta por pagar desde factura de compra',
                        $installments,
                        $installmentDays
                    );
                    [$account, $movement] = $this->requirePurchaseCreditLinks($document);
                    if ((int) $account['orden'] !== $accountOrder
                        || !$this->matchesPurchaseCreditPlan($account, $movement, $installments, $installmentDays)) {
                        throw new \RuntimeException('La compra no generó la cartera y el calendario solicitados', 409);
                    }
                    $movementId = (int) $movement['id'];
                    if (!$repository->hasInitialPurchaseCreditSchedule($movementId)) {
                        $repository->rebuildPurchaseCreditInstallments($movementId);
                    }
                    $applied = $repository->getPurchaseApplicationByRequestId($requestId);
                    if (($applied['estado'] ?? '') !== 'APLICADA' || (int) $applied['id_documento'] !== $documentOrder
                        || (string) $applied['content_hash'] !== $contentHash) {
                        throw new \RuntimeException('La compra no registró la aplicación solicitada', 409);
                    }
                }
                $response = $this->buildLegacyDocumentResponse($this->fetchDocumentObject($documentOrder, true), [
                    'orden_documento' => $documentOrder,
                    'tipo_operacion' => 'compra_credito',
                    'pagos_registrados' => $summary['count'],
                    'valor_total_pagado' => $summary['total'],
                    'num_cuotas' => (int) $movement['cuotas'],
                    'num_dias_cuotas' => (int) $movement['plazos'],
                    'request_id' => $appliedRequest,
                    'content_hash' => $contentHash,
                ]);
                $repository->savePurchaseCreditResponse($receiptKey, $response);
                $repository->commitTransaction();
                if ($alreadyApplied) {
                    $response['data']['documentoFinal']['resumen']['idempotente'] = true;
                }
                return $response;
            } catch (\Throwable $e) {
                $repository->rollBackTransaction();
                throw $e;
            }
        });
    }

    public function updatePurchaseCreditPayments(
        int $documentOrder,
        array $payments,
        int $installments = 1,
        int $installmentDays = 30,
        string $externalInvoice = '',
        int $supplierId = 0,
        int $establishmentId = 0,
        string $date = '',
        string $requestId = ''
    ): array {
        $userId = $this->requireAuthenticatedUserId();
        $this->validateDocumentOrder($documentOrder);
        $this->validatePurchaseCreditPlan($installments, $installmentDays);
        $summary = $this->summarizePayments($payments);
        $requestId = trim($requestId);
        // Older consumers may omit the key. Each valid edit then has its
        // own transaction; only an explicit key identifies a retry.
        $requestKey = $requestId === '' ? null : hash('sha256', $this->normalizeRequestId($requestId));
        $applicationRequest = hash('sha256', 'compra_credito_edicion:' . ($requestKey ?? $this->normalizeRequestId('')));
        $fingerprint = $requestKey === null ? null : hash('sha256', json_encode([
            $userId, $documentOrder, $installments,
            $installmentDays, $externalInvoice, $supplierId, $establishmentId, $date,
            PurchaseContentCanonicalizer::hash([], [], $payments),
        ], JSON_THROW_ON_ERROR));

        $repository = $this->repository();
        return PurchaseTransactionRetry::run(function () use (
            $repository, $documentOrder, $userId, $requestKey, $fingerprint, $applicationRequest,
            $payments, $installments, $installmentDays, $externalInvoice, $supplierId, $establishmentId, $date, $summary
        ): array {
            $repository->beginPurchaseTransaction();
            try {
                $documentLocked = $repository->lockDocumentForUpdate($documentOrder);
                if ($documentLocked === null) {
                    throw new \RuntimeException('El documento enviado no existe', 404);
                }
                $origin = (int) ($documentLocked['establecimiento'] ?? 0);
                $repository->lockPurchaseEstablishments($origin, $establishmentId);
                $this->assertPurchaseCreditScope($userId, $documentOrder, $origin, $establishmentId);
                if ($requestKey !== null) {
                    $previous = $repository->claimPurchaseCreditRequest($requestKey, $fingerprint);
                    if ($previous !== null) {
                        $repository->commitTransaction();
                        return $previous;
                    }
                }
                $application = $repository->getPurchaseApplication($documentOrder);
                if ($application !== null && ($application['estado'] ?? '') === 'APLICADA') {
                    throw new \RuntimeException(
                        'La compra ya fue aplicada. La edición requiere una reversión y reaplicación autorizada.',
                        409
                    );
                }
                [$linkedDocument, $creditMovement] = $this->requirePurchaseCreditLinks($documentLocked);
                $payload = $repository->getPurchaseIdempotencyPayload($documentOrder);
                $contentHash = PurchaseContentCanonicalizer::hash([
                    'campo_info_3' => $externalInvoice,
                    'cliente' => $supplierId,
                    'id_cliente' => $supplierId,
                    'establecimiento' => $establishmentId,
                    'fecha' => $date,
                    'num_cuotas' => $installments,
                    'num_dias_cuotas' => $installmentDays,
                ] + ($payload['document'] ?? []), $payload['lines'] ?? [], $payments);
                $revision = (int) ($application['revision'] ?? 0) + 1;
                $repository->replaceDocumentPayments($documentOrder, $payments);
                $repository->setPurchaseApplicationContext($documentOrder, $applicationRequest, $contentHash, $revision, $userId);
                try {
                    $repository->updateEditedPurchaseCreditDocument($documentOrder, $externalInvoice, $supplierId, $establishmentId, $date);
                } finally {
                    $repository->clearPurchaseApplicationContext();
                }
                $applied = $repository->getPurchaseApplicationByRequestId($applicationRequest);
                if (($applied['estado'] ?? '') !== 'APLICADA' || (int) $applied['id_documento'] !== $documentOrder
                    || (string) $applied['content_hash'] !== $contentHash) {
                    throw new \RuntimeException('La edición no registró la aplicación solicitada', 409);
                }
                $document = $this->requireDocumentRow($documentOrder);
                $repository->updateLinkedPurchaseAccountDocument(
                    (int) $linkedDocument['orden'],
                    $document,
                    $documentOrder,
                    $installments,
                    $installmentDays
                );
                $movementId = (int) $creditMovement['id'];
                $repository->updatePurchaseCreditMovement($movementId, $document, $documentOrder, $installments, $installmentDays);
                $repository->rebuildPurchaseCreditInstallments($movementId);
                $documentoFinal = $this->fetchDocumentObject($documentOrder, true);
                $response = $this->buildLegacyDocumentResponse($documentoFinal, [
                    'orden_documento' => $documentOrder,
                    'tipo_operacion' => 'compra_credito_edicion',
                    'pagos_registrados' => $summary['count'],
                    'valor_total_pagado' => $summary['total'],
                    'num_cuotas' => $installments,
                    'num_dias_cuotas' => $installmentDays,
                    'factura_externa' => $externalInvoice,
                    'proveedor' => $supplierId,
                    'establecimiento' => $establishmentId,
                    'fecha_documento' => $date,
                ]);
                if ($requestKey !== null) {
                    $repository->savePurchaseCreditResponse($requestKey, $response);
                }
                $repository->commitTransaction();
                return $response;
            } catch (\Throwable $e) {
                $repository->rollBackTransaction();
                throw $e;
            }
        });
    }

    public function assignSalesCreditPayments(
        int $documentOrder,
        array $payments,
        int $installments = 1,
        int $installmentDays = 30,
        bool $remision = false
    ): array {
        $this->ensureAuthenticated();
        $this->validateDocumentOrder($documentOrder);
        $summary = $this->replacePayments($documentOrder, $payments);

        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            $repository->updateSalesCreditDocument(
                $documentOrder,
                $remision ? 'remision_cuentas_por_cobrar' : 'cuentas_por_cobrar'
            );
            $this->assertProcedureSuccess($repository->closeDocumentPayments($documentOrder), 'actualizaCierresPagos');

            $document = $this->requireDocumentRow($documentOrder);
            $repository->insertAccountDocumentFromBase(
                $document,
                'comprobante_cuentas_por_cobrar',
                $remision ? 'cuenta por cobrar desde remision' : 'cuenta por cobrar desde factura',
                $installments,
                $installmentDays
            );
            $documentoFinal = $this->fetchDocumentObject($documentOrder);
            $repository->commitTransaction();

            return $this->buildLegacyDocumentResponse($documentoFinal, [
                'orden_documento' => $documentOrder,
                'tipo_operacion' => $remision ? 'remision_credito' : 'venta_credito',
                'pagos_registrados' => $summary['count'],
                'valor_total_pagado' => $summary['total'],
                'num_cuotas' => $installments,
                'num_dias_cuotas' => $installmentDays,
                'remision' => $remision,
            ]);
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    public function insertProductSale(
        string $productId,
        int $quantity,
        int $documentOrder,
        array $price,
        bool $validateExistence = true
    ): array
    {
        $userId = $this->requireAuthenticatedUserId();

        if ($quantity <= 0) {
            throw new \RuntimeException('Error en la cantidad del producto a facturar !!!', 422);
        }

        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            $document = $repository->getSaleDocumentView($documentOrder);
            if ($document === null) {
                throw new \RuntimeException('El documento enviado no existe!!!', 404);
            }

            $warehouseId = (int) ($document['idBodegaStock'] ?? 0);
            $this->assertAuthorizedWarehouse($userId, $warehouseId);
            if (!$repository->lockActiveWarehouse($warehouseId)) {
                throw new \RuntimeException('La bodega del documento no existe o no esta activa', 404);
            }

            $product = $repository->getActiveProductForUpdate($productId);
            if ($product === null) {
                throw new \RuntimeException('El producto enviado no existe o esta inactivo', 404);
            }

            $isPhysicalProduct = (string) ($product['tipo_producto'] ?? '') !== '2';
            $existence = $isPhysicalProduct
                ? $repository->getProductExistence($productId, $warehouseId)
                : null;
            if ($isPhysicalProduct && $existence === null) {
                throw new \RuntimeException('El Producto enviado no posee existencia en la bodega seleccionada!!!', 404);
            }

            $currentStock = (int) ($existence['cant_actual'] ?? 0);
            if ($isPhysicalProduct && $validateExistence && $quantity > $currentStock) {
                throw new \RuntimeException('la cantidad a ingresar es superios a la existencia del producto en la bodega seleccionada', 422);
            }

            if ($isPhysicalProduct && !$repository->updateProductExistence((int) $existence['id'], $quantity)) {
                throw new \RuntimeException('Existencias insuficientes para la venta', 422);
            }

            $linePayload = [
                'orden' => (int) $document['orden'],
                'tipoDocumento' => (int) ($document['tipoDocumentoFinal'] ?? 0),
                'idDocumento' => (int) $document['orden'],
                'idProducto' => (string) $product['id'],
                'nombreProducto' => (string) ($product['nombre'] ?? ''),
                'presioVenta' => (float) ($price['precio_con_iva'] ?? 0),
                'porcent_iva' => (float) ($product['porcent_iva'] ?? 0),
                'presioSinIVa' => (float) ($price['precio_antes_de_iva'] ?? 0),
                'IVA' => (float) ($price['valor_iva'] ?? 0),
                'cantidadVendida' => $quantity,
                'valorTotal' => (float) ($price['precio_con_iva'] ?? 0) * $quantity,
                'usuario' => $userId,
                'cant_real_descontada' => $isPhysicalProduct ? $quantity : 0,
                'id_existencia' => $existence['id'] ?? null,
            ];

            $line = $repository->getDocumentLine($documentOrder, $productId);
            if ($line === null) {
                $repository->insertDocumentLine($linePayload);
            } else {
                $repository->updateDocumentLine((int) $line['id'], $linePayload);
            }

            $repository->commitTransaction();

            return [
                'error' => 'ok',
                'numdata' => 1,
                'data' => [
                    'ordenDocumento' => $documentOrder,
                    'idProducto' => $productId,
                    'cantidadIngresada' => $quantity,
                ],
            ];
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    private function ensureAuthenticated(): void
    {
        $authResult = $this->authContext->resolve($this->request);

        if (!($authResult['success'] ?? false)) {
            throw new \RuntimeException('Usuario no autenticado', 401);
        }
    }

    private function assertPurchaseCreditScope(int $userId, int $documentOrder, int $establishmentId, int $destinationId = 0): void
    {
        $allowed = array_map('intval', array_column($this->authContext->getUserWarehouseScopes($userId, true), 'idBodega'));
        $required = $this->repository()->getPurchaseWarehouseIds($documentOrder, $establishmentId);
        if ($destinationId > 0 && $destinationId !== $establishmentId) {
            $required = array_merge($required, $this->repository()->getPurchaseWarehouseIds($documentOrder, $destinationId));
        }
        if ($required === [] || in_array(0, $required, true) || array_diff($required, $allowed) !== []) {
            throw new \RuntimeException('No tiene acceso a las bodegas de la compra', 403);
        }
    }

    private function assertAuthorizedWarehouse(
        int $userId,
        int $warehouseId
    ): void
    {
        if ($userId <= 0 || $warehouseId <= 0) {
            throw new \RuntimeException('No tiene acceso a la bodega del documento', 403);
        }

        foreach ($this->authContext->getUserSalesWarehouseScopes($userId) as $scope) {
            if ((int) ($scope['idBodega'] ?? 0) === $warehouseId) {
                return;
            }
        }

        throw new \RuntimeException('No tiene acceso a la bodega del documento', 403);
    }

    public function assignCreditInstallmentPayment(int $documentOrder, array $payments): array
    {
        $this->ensureAuthenticated();
        $this->validateDocumentOrder($documentOrder);
        $summary = $this->replacePayments($documentOrder, $payments);

        return [
            'error' => 'ok',
            'numdata' => 1,
            'data' => [
                'documentoFinal' => [
                    'orden' => $documentOrder,
                    'pagosRegistrados' => $summary['count'],
                    'valorTotalPagado' => $summary['total'],
                    'tipoOperacion' => 'abono_credito',
                ],
            ],
        ];
    }

    private function validateDocumentOrder(int $documentOrder): void
    {
        if ($documentOrder <= 0) {
            throw new \RuntimeException('Orden de documento inválida', 422);
        }
    }

    private function validatePurchaseCreditPlan(int $installments, int $installmentDays): void
    {
        if ($installments < 1 || $installmentDays < 0) {
            throw new \RuntimeException('El número de cuotas o el plazo no es válido', 422);
        }
    }

    private function requirePurchaseCreditLinks(array $document): array
    {
        $repository = $this->repository();
        $movement = $repository->findCreditMovementByInvoice((int) $document['orden']);
        $accountOrder = (int) ($movement['comprobante'] ?? 0);
        $documentCode = (string) ($document['idDocumentoFinal'] ?? '');
        $account = $accountOrder > 0 && $documentCode !== ''
            ? $repository->findLinkedPurchaseAccountDocument($accountOrder, $documentCode)
            : null;
        if ($movement === null || $account === null) {
            throw new \RuntimeException('La compra requiere una cartera y un comprobante vinculados.', 409);
        }
        return [$account, $movement];
    }

    private function matchesPurchaseCreditPlan(array $account, array $movement, int $installments, int $days): bool
    {
        return (int) $movement['cuotas'] === $installments && (int) $movement['plazos'] === $days
            && (int) $account['campo_auxiliar_2'] === $installments && (int) $account['campo_auxiliar_3'] === $days;
    }

    private function purchaseCreditPaymentHash(array $payments): string
    {
        $normalized = [];
        foreach ($payments as $payment) {
            if (!is_array($payment) || (float) ($payment['valorPagado'] ?? 0) <= 0) {
                continue;
            }
            $normalized[] = [
                'idMedioDePago' => (int) ($payment['idMedioDePago'] ?? 0),
                'valorPagado' => $payment['valorPagado'],
                'valorTotalAPagar' => $payment['valorTotalAPagar'] ?? 0,
                'valorRecibido' => $payment['valorRecibido'] ?? 0,
                'vueltos' => $payment['vueltos'] ?? 0,
                'referencia' => (string) ($payment['referencia'] ?? ''),
            ];
        }
        return PurchaseContentCanonicalizer::hash([], [], $normalized);
    }

    private function summarizePayments(array $payments): array
    {
        if ($payments === []) {
            throw new \RuntimeException('Debe enviar al menos un pago', 422);
        }

        $count = 0;
        $total = 0.0;

        foreach ($payments as $payment) {
            if (!is_array($payment)) {
                continue;
            }

            $amount = (float) ($payment['valorPagado'] ?? 0);
            if ($amount <= 0) {
                continue;
            }

            $count++;
            $total += $amount;
        }

        if ($count === 0) {
            throw new \RuntimeException('Debe enviar pagos con valor mayor a cero', 422);
        }

        return [
            'count' => $count,
            'total' => round($total, 2),
        ];
    }

    private function replacePayments(int $documentOrder, array $payments): array
    {
        $summary = $this->summarizePayments($payments);
        $this->repository()->replaceDocumentPayments($documentOrder, $payments);

        return $summary;
    }

    private function normalizeRequestId(string $requestId): string
    {
        $requestId = trim($requestId);
        if ($requestId === '') {
            $requestId = bin2hex(random_bytes(16));
        }
        if (strlen($requestId) > 128) {
            throw new \RuntimeException('El identificador de solicitud excede 128 caracteres', 422);
        }
        return $requestId;
    }

    private function buildLegacyDocumentResponse(array $documentoFinal, array $summary): array
    {
        $documentoFinal['resumen'] = $summary;

        return [
            'error' => 'ok',
            'numdata' => 1,
            'data' => [
                'documentoFinal' => $documentoFinal,
            ],
        ];
    }

    private function requireAuthenticatedUserId(): int
    {
        $this->ensureAuthenticated();
        $authResult = $this->authContext->resolve($this->request);
        $userId = (int) ($authResult['compact_user']['id'] ?? $authResult['user_id'] ?? 0);

        if ($userId <= 0) {
            throw new \RuntimeException('Usuario no autenticado', 401);
        }

        return $userId;
    }

    private function fetchDocumentObject(int $documentOrder, bool $purchase = false): array
    {
        $row = $this->repository()->getDocumentObjectRow($documentOrder, $purchase);
        if ($row === null) {
            throw new \RuntimeException('Error al obtener los datos del documento enviado !!!', 404);
        }

        $decoded = json_decode((string) ($row['objeto'] ?? ''), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Error al decodificar el documento final', 500);
        }

        return $decoded;
    }

    private function requireDocumentRow(int $documentOrder): array
    {
        $document = $this->repository()->getDocumentRow($documentOrder);
        if ($document === null) {
            throw new \RuntimeException('El documento enviado no existe!!!', 404);
        }

        return $document;
    }

    private function assertProcedureSuccess(array $rows, string $procedureName): void
    {
        $firstRow = $rows[0] ?? null;
        $result = (int) ($firstRow['_result'] ?? 0);
        if ($result !== 100) {
            $message = (string) ($firstRow['msg'] ?? "Error al ejecutar {$procedureName}");
            throw new \RuntimeException($message, 400);
        }
    }

    private function repository(): VentasRepository
    {
        return $this->repository;
    }
}
