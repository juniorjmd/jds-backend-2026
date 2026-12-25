<?php
require_once __DIR__ . '/../../vendor/autoload.php';

use App\Core\Http\Request;
use App\Modules\Ventas\Repositories\VentasRepository;
use App\Modules\Ventas\Services\VentasService;

class VentasServiceAuthContextStub
{
    public function __construct(private bool $success = true)
    {
    }

    public function resolve(Request $request): array
    {
        return $this->success
            ? ['success' => true, 'compact_user' => ['id' => 1, 'nombre' => 'Admin']]
            : ['success' => false];
    }

    public function getUserWarehouseScopes(int $userId): array
    {
        return [
            ['idEstablecimiento' => 1, 'idBodega' => 1],
            ['idEstablecimiento' => 1, 'idBodega' => 2],
            ['idEstablecimiento' => 1, 'idBodega' => 3],
        ];
    }

    public function getUserSalesWarehouseScopes(int $userId): array
    {
        return [
            ['idBodega' => 1],
            ['idBodega' => 2],
            ['idBodega' => 3],
        ];
    }
}

class VentasRepositoryStub extends VentasRepository
{
    public bool $stockUpdateSucceeds = true;
    public int $stockUpdateCalls = 0;
    public array $insertedLines = [];
    public int $paymentReplacements = 0;
    public array $rebuiltMovements = [];
    public int $rollbacks = 0;
    public int $commits = 0;
    public bool $rebuildFails = false;
    public bool $skipApplication = false;
    public bool $initialScheduleValid = false;
    public array $persistedPayments = [];
    private array $edits = [];

    public function __construct(
        private array $documentRows = [],
        private array $objectRows = [],
        private array $purchaseObjectRows = [],
        private ?array $linkedDocument = null,
        private ?array $creditMovement = null,
        private ?array $saleDocument = null,
        private ?array $product = null,
        private ?array $existence = null,
        private ?array $purchaseApplication = null
    ) {
    }

    public function beginTransaction(): bool { return true; }
    public function beginPurchaseTransaction(): bool { return $this->beginTransaction(); }
    public function commitTransaction(): bool { $this->commits++; return true; }
    public function rollBackTransaction(): bool
    {
        $this->rollbacks++;
        return true;
    }
    public function replaceDocumentPayments(int $documentOrder, array $payments): void
    {
        $this->paymentReplacements++;
    }
    public function claimPurchaseCreditRequest(string $requestKey, string $fingerprint): ?array
    {
        $this->edits[$requestKey] ??= ['fingerprint' => $fingerprint, 'response' => null];
        if ($this->edits[$requestKey]['fingerprint'] !== $fingerprint) {
            throw new \RuntimeException('Conflicto de request_id', 409);
        }
        return $this->edits[$requestKey]['response'];
    }
    public function savePurchaseCreditResponse(string $requestKey, array $response): void
    {
        $this->edits[$requestKey]['response'] = $response;
    }
    public function lockDocumentForUpdate(int $documentOrder): ?array
    {
        return $this->documentRows[$documentOrder] ?? null;
    }
    public function getPurchaseWarehouseIds(int $documentOrder, int $establishmentId): array { return [1, 2]; }
    public function lockPurchaseEstablishments(int $origin, int $destination = 0): void {}
    public function getPurchaseIdempotencyPayload(int $documentOrder): array
    {
        return [
            'document' => $this->documentRows[$documentOrder] ?? [],
            'lines' => [],
        ];
    }
    public function getPurchaseApplication(int $documentOrder): ?array
    {
        return $this->purchaseApplication;
    }
    public function getPurchaseApplicationByRequestId(string $requestId): ?array
    {
        return ($this->purchaseApplication['request_id'] ?? '') === $requestId ? $this->purchaseApplication : null;
    }
    public function setPurchaseApplicationContext(
        int $documentOrder,
        string $requestId,
        string $contentHash,
        int $revision,
        int $userId
    ): void {
        if (!$this->skipApplication) {
            $this->purchaseApplication = [
                'estado' => 'APLICADA', 'id_documento' => $documentOrder,
                'request_id' => $requestId, 'content_hash' => $contentHash,
            ];
        }
    }
    public function clearPurchaseApplicationContext(): void {}
    public function getDocumentPayments(int $documentOrder): array { return $this->persistedPayments; }
    public function getDocumentRow(int $documentOrder): ?array { return $this->documentRows[$documentOrder] ?? null; }
    public function getDocumentObjectRow(int $documentOrder, bool $purchase = false): ?array { return $purchase ? ($this->purchaseObjectRows[$documentOrder] ?? null) : ($this->objectRows[$documentOrder] ?? null); }
    public function updateSalesCreditDocument(int $documentOrder, string $counterName): bool { return true; }
    public function updatePurchaseCreditDocument(int $documentOrder): bool { return true; }
    public function updateEditedPurchaseCreditDocument(int $documentOrder, string $externalInvoice, int $supplierId, int $establishmentId, string $date): bool { return true; }
    public function closeDocumentPayments(int $documentOrder): array { return [['_result' => 100]]; }
    public function insertAccountDocumentFromBase(array $document, string $counterName, string $label, int $installments = 0, int $installmentDays = 0): int { return 1; }
    public function findLinkedPurchaseAccountDocument(int $accountOrder, string $documentCode): ?array
    {
        return ($this->linkedDocument['orden'] ?? 0) === $accountOrder ? $this->linkedDocument : null;
    }
    public function updateLinkedPurchaseAccountDocument(int $linkedDocumentId, array $document, int $documentOrder, int $installments, int $installmentDays): bool { return true; }
    public function findCreditMovementByInvoice(int $documentOrder): ?array { return $this->creditMovement; }
    public function updatePurchaseCreditMovement(int $movementId, array $document, int $documentOrder, int $installments, int $installmentDays): bool { return true; }
    public function hasInitialPurchaseCreditSchedule(int $movementId): bool { return $this->initialScheduleValid; }
    public function rebuildPurchaseCreditInstallments(int $movementId): void
    {
        if ($this->rebuildFails) {
            throw new \RuntimeException('Exceso de abono', 422);
        }
        $this->rebuiltMovements[] = $movementId;
    }
    public function getProductById(string $productId): ?array { return $this->product; }
    public function getActiveProductForUpdate(string $productId): ?array { return $this->product; }
    public function getSaleDocumentView(int $documentOrder): ?array { return $this->saleDocument; }
    public function getProductExistence(string $productId, int $warehouseId): ?array { return $this->existence; }
    public function lockActiveWarehouse(int $warehouseId): bool { return true; }
    public function updateProductExistence(int $existenceId, int $quantity): bool
    {
        $this->stockUpdateCalls++;
        return $this->stockUpdateSucceeds;
    }
    public function getDocumentLine(int $documentOrder, string $productId): ?array { return null; }
    public function insertDocumentLine(array $line): bool { $this->insertedLines[] = $line; return true; }
    public function updateDocumentLine(int $lineId, array $line): bool { return true; }
}

class VentasServiceTest
{
    private int $passCount = 0;
    private int $failCount = 0;

    public function run(): void
    {
        echo "\n========== VENTAS SERVICE TEST ==========\n\n";

        $this->testAssignDocumentPayments();
        $this->testAssignSalesCreditPayments();
        $this->testAssignPurchaseCreditPayments();
        $this->testUpdatePurchaseCreditPayments();
        $this->testEditWithoutCreditLinksRollsBack();
        $this->testLegacyPurchaseReplayMatchesStoredPlanAndPayments();
        $this->testAppliedPurchaseEditIsRejected();
        $this->testInsertSaleProduct();
        $this->testServiceSaleDoesNotTouchStock();
        $this->testConcurrentStockUpdateRejected();
        $this->testInvalidDocumentOrderFails();
        $this->testEmptyPaymentsFail();
        $this->testAuthFailureFails();

        $this->printSummary();
        exit($this->failCount === 0 ? 0 : 1);
    }

    private function testAssignDocumentPayments(): void
    {
        echo "TEST 1: assignDocumentPayments persists plain payments... ";

        try {
            $service = new VentasService(new Request('POST', [], [], [], []), new VentasServiceAuthContextStub(true), new VentasRepositoryStub());
            $result = $service->assignDocumentPayments(55, [
                ['idMedioDePago' => 1, 'valorPagado' => 10000],
                ['idMedioDePago' => 2, 'valorPagado' => 5000],
            ]);

            if (($result['error'] ?? '') !== 'ok' || (($result['data']['documentoFinal']['pagosRegistrados'] ?? 0) !== 2)) {
                throw new \Exception('Unexpected plain payment response');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testAssignSalesCreditPayments(): void
    {
        echo "TEST 2: assignSalesCreditPayments returns legacy document payload... ";

        try {
            $service = new VentasService(
                new Request('POST', [], [], [], []),
                new VentasServiceAuthContextStub(true),
                new VentasRepositoryStub(
                    documentRows: [
                        123 => ['orden' => 123, 'valorTotal' => 70000, 'establecimiento' => 1, 'caja' => 2, 'fecha' => '2026-04-05', 'hora' => '08:00:00', 'usuario' => 1, 'cod_vendedor' => 2, 'cliente' => 3, 'vendedor' => 2, 'idDocumentoFinal' => 'FAC-123'],
                    ],
                    objectRows: [
                        123 => ['objeto' => json_encode(['orden' => 123, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                    ]
                )
            );

            $result = $service->assignSalesCreditPayments(
                123,
                [
                    ['idMedioDePago' => 1, 'valorPagado' => 10000],
                    ['idMedioDePago' => 2, 'valorPagado' => 25000],
                ],
                2,
                30,
                false
            );

            if (($result['error'] ?? '') !== 'ok' || ($result['data']['documentoFinal']['resumen']['valor_total_pagado'] ?? 0.0) !== 35000.0) {
                throw new \Exception('Unexpected service response');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testAssignPurchaseCreditPayments(): void
    {
        echo "TEST 3: assignPurchaseCreditPayments returns purchase document payload... ";

        try {
            $repository = new VentasRepositoryStub(
                documentRows: [
                    321 => ['orden' => 321, 'valorTotal' => 90000, 'idDocumentoFinal' => 'CMP-321'],
                ],
                purchaseObjectRows: [321 => ['objeto' => '{"orden":321,"estado":1}']],
                linkedDocument: ['orden' => 1, 'campo_auxiliar_2' => 3, 'campo_auxiliar_3' => 30],
                creditMovement: ['id' => 901, 'comprobante' => 1, 'cuotas' => 3, 'plazos' => 30]
            );
            $service = new VentasService(
                new Request('POST', [], [], [], []),
                new VentasServiceAuthContextStub(true),
                $repository
            );
            $payments = [['idMedioDePago' => 1, 'valorPagado' => 20000]];
            $result = $service->assignPurchaseCreditPayments(321, $payments, 3, 30, 'alta-321');
            $retry = $service->assignPurchaseCreditPayments(321, $payments, 3, 30, 'alta-321');
            if (($retry['data']['documentoFinal']['resumen']['idempotente'] ?? false) !== true) {
                throw new \RuntimeException('Retry did not return the saved response');
            }
            unset($retry['data']['documentoFinal']['resumen']['idempotente']);
            if (($result['data']['documentoFinal']['orden'] ?? 0) !== 321 || $result !== $retry
                || $repository->paymentReplacements !== 1 || $repository->rebuiltMovements !== [901]) {
                throw new \Exception('Unexpected purchase credit response');
            }
            try {
                $service->assignPurchaseCreditPayments(321, $payments, 4, 15, 'alta-321');
                throw new \RuntimeException('A different plan reused the application receipt');
            } catch (\RuntimeException $exception) {
                if ($exception->getCode() !== 409 || $repository->commits !== 2) {
                    throw $exception;
                }
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testEditWithoutCreditLinksRollsBack(): void
    {
        echo "TEST: credit edit requires both matching links before replacing payments... ";
        try {
            foreach ([[null, null], [['id' => 900, 'comprobante' => 777], ['orden' => 778]]] as [$movement, $account]) {
                $repository = new VentasRepositoryStub(
                    documentRows: [654 => ['orden' => 654, 'idDocumentoFinal' => 'CMP-654']],
                    linkedDocument: $account,
                    creditMovement: $movement
                );
                $service = new VentasService(new Request('POST', [], [], [], []), new VentasServiceAuthContextStub(), $repository);
                try {
                    $service->updatePurchaseCreditPayments(654, [['idMedioDePago' => 2, 'valorPagado' => 10]]);
                    throw new \RuntimeException('Credit edit accepted missing links');
                } catch (\RuntimeException $exception) {
                    if ($exception->getCode() !== 409 || $repository->paymentReplacements !== 0
                        || $repository->commits !== 0 || $repository->rollbacks !== 1) {
                        throw $exception;
                    }
                }
            }
            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testLegacyPurchaseReplayMatchesStoredPlanAndPayments(): void
    {
        echo "TEST: old purchase without receipt can only return its persisted plan and payment... ";
        try {
            $repository = new VentasRepositoryStub(
                documentRows: [654 => ['orden' => 654, 'idDocumentoFinal' => 'CMP-654']],
                purchaseObjectRows: [654 => ['objeto' => '{"orden":654}']],
                linkedDocument: ['orden' => 777, 'campo_auxiliar_2' => 2, 'campo_auxiliar_3' => 30],
                creditMovement: ['id' => 900, 'comprobante' => 777, 'cuotas' => 2, 'plazos' => 30],
                purchaseApplication: [
                    'id_documento' => 654, 'estado' => 'APLICADA', 'request_id' => 'legacy',
                    'content_hash' => str_repeat('a', 64),
                ]
            );
            $repository->persistedPayments = [['idMedioDePago' => '2', 'valorPagado' => '10.00', 'referencia' => '']];
            $service = new VentasService(new Request('POST', [], [], [], []), new VentasServiceAuthContextStub(), $repository);
            $result = $service->assignPurchaseCreditPayments(654, [['idMedioDePago' => 2, 'valorPagado' => 10]], 2, 30);
            $summary = $result['data']['documentoFinal']['resumen'];
            if ($summary['request_id'] !== 'legacy' || $summary['num_cuotas'] !== 2
                || $summary['idempotente'] !== true || $repository->paymentReplacements !== 0) {
                throw new \RuntimeException('Legacy retry did not use persisted values');
            }
            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testUpdatePurchaseCreditPayments(): void
    {
        echo "TEST 4: updatePurchaseCreditPayments keeps edited purchase credit aligned... ";

        try {
            $repository = new VentasRepositoryStub(
                    documentRows: [
                        654 => ['orden' => 654, 'valorTotal' => 110000, 'establecimiento' => 8, 'caja' => 3, 'fecha' => '2026-04-06', 'hora' => '10:00:00', 'usuario' => 1, 'cod_vendedor' => 0, 'cliente' => 5, 'vendedor' => 0, 'idDocumentoFinal' => 'CMP-654'],
                    ],
                    purchaseObjectRows: [
                        654 => ['objeto' => json_encode(['orden' => 654, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                    ],
                    linkedDocument: ['orden' => 777],
                    creditMovement: ['id' => 900, 'comprobante' => 777]
            );
            $service = new VentasService(new Request('POST', [], [], [], []), new VentasServiceAuthContextStub(true), $repository);
            $failingRepository = clone $repository;
            $failingRepository->rebuildFails = true;
            $failingService = new VentasService(
                new Request('POST', [], [], [], []), new VentasServiceAuthContextStub(true), $failingRepository
            );

            $result = $service->updatePurchaseCreditPayments(654, [['idMedioDePago' => 2, 'valorPagado' => 40000]], 6, 15, 'FEXT-1', 5, 8, '2026-04-06', 'edit-654');

            if (($result['data']['documentoFinal']['orden'] ?? 0) !== 654) {
                throw new \Exception('Unexpected edited purchase credit response');
            }

            $replay = $service->updatePurchaseCreditPayments(654, [['idMedioDePago' => 2, 'valorPagado' => 40000]], 6, 15, 'FEXT-1', 5, 8, '2026-04-06', 'edit-654');
            if ($replay !== $result || $repository->paymentReplacements !== 1 || $repository->rebuiltMovements !== [900]) {
                throw new \RuntimeException('Retry changed the response or rebuilt the credit twice');
            }

            try {
                $service->updatePurchaseCreditPayments(654, [['idMedioDePago' => 2, 'valorPagado' => 40000]], 7, 15, 'FEXT-1', 5, 8, '2026-04-06', 'edit-654');
                throw new \RuntimeException('Changed installments accepted for the same key');
            } catch (\RuntimeException $error) {
                if ($error->getCode() !== 409 || $repository->paymentReplacements !== 1) {
                    throw $error;
                }
            }

            try {
                $failingService->updatePurchaseCreditPayments(654, [['idMedioDePago' => 2, 'valorPagado' => 40000]], 6, 15, 'FEXT-1', 5, 8, '2026-04-06', 'edit-excess');
                throw new \RuntimeException('The financial failure did not abort the transaction');
            } catch (\RuntimeException $error) {
                if ($error->getCode() !== 422 || $failingRepository->rollbacks !== 1) {
                    throw $error;
                }
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testAppliedPurchaseEditIsRejected(): void
    {
        echo "TEST 5: applied purchase edit is rejected before mutation... ";

        try {
            $service = new VentasService(
                new Request('POST', [], [], [], []),
                new VentasServiceAuthContextStub(true),
                new VentasRepositoryStub(
                    documentRows: [
                        655 => ['orden' => 655, 'valorTotal' => 100000],
                    ],
                    purchaseApplication: [
                        'estado' => 'APLICADA',
                        'revision' => 1,
                    ]
                )
            );

            try {
                $service->updatePurchaseCreditPayments(
                    655,
                    [['idMedioDePago' => 1, 'valorPagado' => 100000]],
                    1,
                    30,
                    'FAC-655',
                    5,
                    8,
                    '2026-04-07'
                );
                throw new \Exception('Applied purchase edit was not rejected');
            } catch (\RuntimeException $e) {
                if ($e->getCode() !== 409) {
                    throw $e;
                }
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testInsertSaleProduct(): void
    {
        echo "TEST 5: insertProductSale returns legacy ok payload... ";

        try {
            $service = new VentasService(
                new Request('POST', [], [], [], []),
                new VentasServiceAuthContextStub(true),
                new VentasRepositoryStub(
                    saleDocument: ['orden' => 99, 'tipoDocumentoFinal' => 1, 'idBodegaStock' => 3],
                    product: ['id' => 'PRD-1', 'nombre' => 'Producto prueba', 'porcent_iva' => 19],
                    existence: ['id' => 44, 'cant_actual' => 50]
                )
            );

            $result = $service->insertProductSale(
                'PRD-1',
                2,
                99,
                ['precio_con_iva' => 12000, 'precio_antes_de_iva' => 10084, 'valor_iva' => 1916],
                true
            );

            if (($result['error'] ?? '') !== 'ok' || ($result['data']['cantidadIngresada'] ?? 0) !== 2) {
                throw new \Exception('Unexpected product sale response');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testServiceSaleDoesNotTouchStock(): void
    {
        echo "TEST 6: service sale preserves its line without stock updates... ";

        try {
            $repository = new VentasRepositoryStub(
                saleDocument: ['orden' => 101, 'tipoDocumentoFinal' => 1, 'idBodegaStock' => 3],
                product: [
                    'id' => 'SRV-1',
                    'nombre' => 'Servicio',
                    'porcent_iva' => 19,
                    'tipo_producto' => '2',
                ]
            );
            $service = new VentasService(
                new Request('POST', [], [], [], []),
                new VentasServiceAuthContextStub(true),
                $repository
            );
            $service->insertProductSale(
                'SRV-1',
                1,
                101,
                ['precio_con_iva' => 12000, 'precio_antes_de_iva' => 10084, 'valor_iva' => 1916],
                true
            );

            if ($repository->stockUpdateCalls !== 0
                || count($repository->insertedLines) !== 1
                || $repository->insertedLines[0]['id_existencia'] !== null
                || $repository->insertedLines[0]['cant_real_descontada'] !== 0) {
                throw new \Exception('Service sale unexpectedly changed or reserved physical stock');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testConcurrentStockUpdateRejected(): void
    {
        echo "TEST 7: conditional stock update rejects a concurrent shortfall... ";

        try {
            $repository = new VentasRepositoryStub(
                saleDocument: ['orden' => 100, 'tipoDocumentoFinal' => 1, 'idBodegaStock' => 3],
                product: ['id' => 'PRD-1', 'nombre' => 'Producto prueba', 'porcent_iva' => 19],
                existence: ['id' => 44, 'cant_actual' => 50]
            );
            $repository->stockUpdateSucceeds = false;
            $service = new VentasService(
                new Request('POST', [], [], [], []),
                new VentasServiceAuthContextStub(true),
                $repository
            );
            $service->insertProductSale(
                'PRD-1',
                2,
                100,
                ['precio_con_iva' => 12000, 'precio_antes_de_iva' => 10084, 'valor_iva' => 1916],
                true
            );
            throw new \Exception('Expected concurrent stock shortfall to be rejected');
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'Existencias insuficientes para la venta') {
                echo "✗ FAILED: {$exception->getMessage()}\n";
                $this->failCount++;
                return;
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $exception) {
            echo "✗ FAILED: {$exception->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testInvalidDocumentOrderFails(): void
    {
        echo "TEST 8: invalid document order is rejected... ";

        try {
            $service = new VentasService(new Request('POST', [], [], [], []), new VentasServiceAuthContextStub(true), new VentasRepositoryStub());
            $service->assignPurchaseCreditPayments(0, [['valorPagado' => 1000]]);
            throw new \Exception('Expected exception was not thrown');
        } catch (\Exception $e) {
            if ($e->getMessage() !== 'Orden de documento inválida') {
                echo "✗ FAILED: {$e->getMessage()}\n";
                $this->failCount++;
                return;
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        }
    }

    private function testEmptyPaymentsFail(): void
    {
        echo "TEST 9: empty payments are rejected... ";

        try {
            $service = new VentasService(new Request('POST', [], [], [], []), new VentasServiceAuthContextStub(true), new VentasRepositoryStub());
            $service->assignCreditInstallmentPayment(123, []);
            throw new \Exception('Expected exception was not thrown');
        } catch (\Exception $e) {
            if ($e->getMessage() !== 'Debe enviar al menos un pago') {
                echo "✗ FAILED: {$e->getMessage()}\n";
                $this->failCount++;
                return;
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        }
    }

    private function testAuthFailureFails(): void
    {
        echo "TEST 10: authentication is required... ";

        try {
            $service = new VentasService(new Request('POST', [], [], [], []), new VentasServiceAuthContextStub(false), new VentasRepositoryStub());
            $service->assignSalesCreditPayments(123, [['valorPagado' => 1000]]);
            throw new \Exception('Expected exception was not thrown');
        } catch (\Exception $e) {
            if ($e->getMessage() !== 'Usuario no autenticado') {
                echo "✗ FAILED: {$e->getMessage()}\n";
                $this->failCount++;
                return;
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        }
    }

    private function printSummary(): void
    {
        $total = $this->passCount + $this->failCount;
        echo "\n========== RESULT ==========\n";
        echo "PASSED: {$this->passCount}/{$total}\n";
        echo "FAILED: {$this->failCount}/{$total}\n";
        echo "===========================\n\n";
    }
}

(new VentasServiceTest())->run();
