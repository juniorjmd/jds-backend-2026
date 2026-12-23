<?php
require_once __DIR__ . '/../../vendor/autoload.php';

use App\Core\Http\Request;
use App\Modules\Documentos\Repositories\DocumentosRepository;
use App\Modules\Documentos\Services\DocumentosService;

class DocumentosServiceAuthContextStub
{
    public function __construct(private bool $success = true)
    {
    }

    public function resolve(Request $request): array
    {
        return $this->success
            ? ['success' => true, 'compact_user' => ['id' => 123]]
            : ['success' => false, 'message' => 'Usuario no autenticado', 'status' => 401];
    }

    public function getUserWarehouseScopes(int $userId): array
    {
        return [['idBodega' => 5, 'idEstablecimiento' => 10]];
    }

    public function getUserSalesWarehouseScopes(int $userId): array
    {
        return [['idBodega' => 5]];
    }
}

class DocumentosRepositoryStub extends DocumentosRepository
{
    public array $lockOrder = [];
    public array $productTypes = [];
    public array $creditRefunds = [];
    private array $creditReceipts = [];

    public function __construct(
        private array $userDocuments = [],
        private array $createdDocuments = [],
        private array $createdPurchaseDocuments = [],
        private array $changedDocuments = [],
        private array $changedPurchaseDocuments = [],
        private array $expenseDocuments = [],
        private array $abonoDocuments = [],
        private array $abonoPayableDocuments = [],
        private array $devolucionDocuments = [],
        private array $notaDebitoDocuments = [],
        private array $procedureResults = [],
        private array $documentRows = [],
        private array $documentLines = [],
        private array $documentViews = [],
        private array $creditMovements = [],
        private array $summaryResults = [],
        private array $customerOrders = [],
        private array $existenceWarehouses = []
    ) {
    }

    public function beginTransaction(): bool { return true; }
    public function commitTransaction(): bool { return true; }
    public function rollBackTransaction(): bool { return true; }

    public function claimPurchaseCreditRequest(string $requestKey, string $fingerprint): ?array
    {
        $this->creditReceipts[$requestKey] ??= ['fingerprint' => $fingerprint, 'response' => null];
        if ($this->creditReceipts[$requestKey]['fingerprint'] !== $fingerprint) {
            throw new \RuntimeException('Conflicto de request_id', 409);
        }
        return $this->creditReceipts[$requestKey]['response'];
    }

    public function savePurchaseCreditResponse(string $requestKey, array $response): void
    {
        $this->creditReceipts[$requestKey]['response'] = $response;
    }

    public function getUserDocuments(int $userId, bool $validateBox): array
    {
        return $this->userDocuments;
    }

    public function createDocumentByUser(int $userId): array
    {
        return $this->createdDocuments;
    }

    public function createPurchaseDocumentByUser(int $userId, int $establishmentId): array
    {
        return $this->createdPurchaseDocuments;
    }

    public function changeActiveDocument(int $userId, int $documentId): array
    {
        return $this->changedDocuments;
    }

    public function changeActivePurchaseDocument(int $documentId): array
    {
        return $this->changedPurchaseDocuments;
    }

    public function createExpenseDocumentByUser(int $userId): array { return $this->expenseDocuments; }
    public function createCreditAbonoByUser(int $userId, int $clientId): array { return $this->abonoDocuments; }
    public function createPayableCreditAbonoByUser(int $userId, int $clientId, int $establishmentId): array { return $this->abonoPayableDocuments; }
    public function createDevolucionByUser(int $userId, int $documentId): array { return $this->devolucionDocuments; }
    public function createNotaDebitoByUser(int $userId, string $documentCode): array { return $this->notaDebitoDocuments; }
    public function returnProductFromDevolucionLine(int $lineId, float $quantity): array { return $this->procedureResults['sp_devolver_producto_devolucion'] ?? [['_result' => 100]]; }
    public function returnProductFromNotaDebitoLine(int $lineId, float $quantity): array { return $this->procedureResults['sp_devolver_producto_nota_debito'] ?? [['_result' => 100]]; }
    public function closeDocumentPayments(int $documentId): array { return $this->procedureResults['actualizaCierresPagos'] ?? [['_result' => 100]]; }
    public function updateBonosBalance(int $documentId): array { return $this->procedureResults['sp_actualizar_saldo_bonos'] ?? [['_result' => 100]]; }
    public function generateDeliveryDocument(int $documentId): array { return $this->procedureResults['generarDomicilio'] ?? [['_result' => 100]]; }
    public function cancelDocumentByUser(int $userId, int $documentId): array { return $this->procedureResults['cancelarDocumento'] ?? [['_result' => 100, 'msg' => 'Documento cancelado']]; }
    public function returnProductFromSaleLine(int $lineId): array { return $this->procedureResults['sp_devolver_producto'] ?? [['_result' => 100]]; }
    public function returnProductFromQuotationLine(int $lineId): array { return $this->procedureResults['sp_devolver_producto_cotizacion'] ?? [['_result' => 100]]; }
    public function createQuotationByUser(int $userId, int $documentId): array { return $this->procedureResults['SP_CREAR_DOCUMENTO_COTIZACION'] ?? [['_result' => 100, 'msg' => 'Cotización creada']]; }
    public function getDocumentObjectRow(int $documentId): ?array { return $this->documentRows[$documentId] ?? null; }
    public function getDocumentLine(int $lineId): ?array { return $this->documentLines[$lineId] ?? null; }
    public function getDocumentLineForUpdate(int $lineId): ?array
    {
        $this->lockOrder[] = 'line';
        return $this->documentLines[$lineId] ?? null;
    }
    public function lockProductForUpdate(string $productId): bool
    {
        $this->lockOrder[] = 'product';
        return true;
    }
    public function getProductType(string $productId): ?int { return $this->productTypes[$productId] ?? 1; }
    public function getProductTypeForUpdate(string $productId): ?int
    {
        $this->lockOrder[] = 'product';
        return $this->productTypes[$productId] ?? 1;
    }
    public function lockExistenceForUpdate(int $existenceId, string $productId, int $warehouseId): bool
    {
        $this->lockOrder[] = 'existence';
        return true;
    }
    public function getWarehouseIdForExistence(int $existenceId): ?int { return $this->existenceWarehouses[$existenceId] ?? ($existenceId > 0 ? 5 : null); }
    public function lockActiveWarehouse(int $warehouseId): bool
    {
        $this->lockOrder[] = 'warehouse';
        return $warehouseId === 5;
    }
    public function getDocumentViewByCode(string $documentCode): ?array { return $this->documentViews[$documentCode] ?? null; }
    public function userOwnsDocument(int $userId, int $documentId): bool { return true; }
    public function getCreditMovementByInvoice(int $invoiceId): ?array { return $this->creditMovements[$invoiceId] ?? null; }
    public function insertDocumentLine(array $line): int { return 1; }
    public function updateDocumentTypeByName(int $documentId, string $typeName, bool $touchDateTime = false): bool { return true; }
    public function updateDocumentCounterByName(int $documentId, string $counterName, bool $touchDateTime = false): bool { return true; }
    public function updateExpenseDocumentMetadata(int $documentId, int $clientId, float $value): bool { return true; }
    public function updateDocumentToDelivery(int $documentId): bool { return true; }
    public function changeDocumentBox(int $boxId, int $userId, int $documentId): bool { return true; }
    public function insertAccountingOperation(int $userId, string $documentCode, string $documentName, string $documentDescription, int $documentOrder, int $clientId): int { return 900; }
    public function insertCreditMovementAbono(int $creditMovementId, int $userId, float $totalAbonos, int $comprobante): bool
    {
        $this->creditRefunds[] = [$creditMovementId, $userId, $totalAbonos, $comprobante];
        return true;
    }
    public function insertDebitCreditTransaction(int $accountId, float $debit, float $credit, int $userId, int $operationId, string $origin, int $thirdPartyId): bool { return true; }
    public function insertPaymentReturnTransactionFromMedium(int $mediumId, float $amount, int $fallbackAccountId, int $userId, int $operationId, int $thirdPartyId): bool { return true; }
    public function executeResumenProcedure(string $procedure, array $params): array { return $this->summaryResults[$procedure] ?? []; }
    public function findSalesDocumentOrdersByCustomerSearch(string $search): array { return $this->customerOrders; }
    public function lockDocumentForUpdate(int $documentId): ?array { return $this->documentRows[$documentId] ?? null; }
    public function isPurchaseDraftDocument(int $documentId): bool { return false; }
    public function getPurchaseIdempotencyPayload(int $documentId): array { return ['document' => [], 'lines' => []]; }
    public function getDocumentPayments(int $documentId): array { return []; }
    public function setPurchaseApplicationContext(
        int $documentId,
        string $requestId,
        string $contentHash,
        int $revision,
        int $userId
    ): void {}
    public function getPurchaseApplication(int $documentId): ?array { return null; }
    public function getPurchaseApplicationByRequestId(string $requestId): ?array { return null; }
}

class DocumentosServiceTest
{
    private int $passCount = 0;
    private int $failCount = 0;

    public function run(): void
    {
        echo "\n========== DOCUMENTOS SERVICE TEST ==========\n\n";

        $this->testListDocumentsWithValidAuth();
        $this->testListDocumentsWithInvalidAuth();
        $this->testUploadDocumentWithValidData();
        $this->testUploadDocumentWithMissingData();
        $this->testDownloadDocumentWithValidId();
        $this->testDeleteDocumentWithInvalidId();
        $this->testGetCurrentUserDocumentsReturnsStandardCollection();
        $this->testCreateCurrentUserDocumentParsesProcedurePayload();
        $this->testChangeCurrentUserDocumentReturnsMessage();
        $this->testCreateExpenseDocumentReturnsDocumentoFinal();
        $this->testCloseInvoiceDocumentReturnsDocumentoFinal();
        $this->testCreateCreditAbonoDocumentReturnsDocumentoFinal();
        $this->testCreatePayableCreditAbonoDocumentReturnsDocumentoFinal();
        $this->testCreateDevolucionDocumentReturnsDocumentoFinal();
        $this->testCreateDevolucionRejectsUnassignedWarehouse();
        $this->testCreateNotaDebitoDocumentReturnsDocumentoFinal();
        $this->testCloseRemisionDocumentReturnsDocumentoFinal();
        $this->testSendDocumentToDeliveryReturnsAffected();
        $this->testCancelDocumentReturnsAffected();
        $this->testConvertDocumentToQuotationReturnsDocumentoFinal();
        $this->testChangeDocumentBoxValidatesPayload();
        $this->testLegacyResumenVentasReturnsLegacyPayload();
        $this->testLegacyResumenClienteResolvesOrders();
        $this->testLegacyResumenVentasHorasUsesHourProcedure();
        $this->testLegacyResumenVentasIgnoresEmptyHours();
        $this->testCancelDocumentAllowsServiceLineWithoutExistence();

        $this->printSummary();
        exit($this->failCount === 0 ? 0 : 1);
    }

    private function service(
        bool $success = true,
        ?DocumentosRepository $repository = null
    ): DocumentosService {
        return new DocumentosService(
            new Request('POST', [], [], [], []),
            new DocumentosServiceAuthContextStub($success),
            $repository ?? new DocumentosRepositoryStub()
        );
    }

    private function testListDocumentsWithValidAuth(): void
    {
        echo "TEST 1: listDocuments returns data with auth... ";

        try {
            $result = $this->service()->listDocuments(123, 'factura');
            if (!is_array($result) || ($result[0]['tipo'] ?? '') !== 'factura') {
                throw new \Exception('invalid list result');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testListDocumentsWithInvalidAuth(): void
    {
        echo "TEST 2: listDocuments requires auth... ";

        try {
            $this->service(false)->listDocuments(123, 'factura');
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

    private function testUploadDocumentWithValidData(): void
    {
        echo "TEST 3: uploadDocument returns metadata... ";

        try {
            $result = $this->service()->uploadDocument(123, 'test.pdf', 'factura', 'base64data');
            if (($result['nombre'] ?? '') !== 'test.pdf') {
                throw new \Exception('invalid upload result');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testUploadDocumentWithMissingData(): void
    {
        echo "TEST 4: uploadDocument validates required data... ";

        try {
            $this->service()->uploadDocument(123, '', 'factura', '');
            throw new \Exception('Expected exception was not thrown');
        } catch (\Exception $e) {
            if ($e->getMessage() !== 'Faltan datos requeridos para subir el documento') {
                echo "✗ FAILED: {$e->getMessage()}\n";
                $this->failCount++;
                return;
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        }
    }

    private function testDownloadDocumentWithValidId(): void
    {
        echo "TEST 5: downloadDocument returns metadata... ";

        try {
            $result = $this->service()->downloadDocument(456);
            if (($result['documento_id'] ?? 0) !== 456) {
                throw new \Exception('invalid download result');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testDeleteDocumentWithInvalidId(): void
    {
        echo "TEST 6: deleteDocument rejects invalid id... ";

        try {
            $this->service()->deleteDocument(0);
            throw new \Exception('Expected exception was not thrown');
        } catch (\Exception $e) {
            if ($e->getMessage() !== 'ID de documento inválido') {
                echo "✗ FAILED: {$e->getMessage()}\n";
                $this->failCount++;
                return;
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        }
    }

    private function testGetCurrentUserDocumentsReturnsStandardCollection(): void
    {
        echo "TEST 7: getCurrentUserDocuments returns standard records/count... ";

        try {
            $repository = new DocumentosRepositoryStub(
                userDocuments: [[
                    'objeto' => json_encode([
                        ['orden' => 10, 'estado' => 1],
                        ['orden' => 11, 'estado' => 0],
                    ], JSON_UNESCAPED_UNICODE),
                ]]
            );

            $result = $this->service(true, $repository)->getCurrentUserDocuments(true);

            if (($result['count'] ?? 0) !== 2 || ($result['records'][0]['orden'] ?? 0) !== 10) {
                throw new \Exception('invalid document collection');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCreateCurrentUserDocumentParsesProcedurePayload(): void
    {
        echo "TEST 8: createCurrentUserDocument parses procedure payload... ";

        try {
            $repository = new DocumentosRepositoryStub(
                createdDocuments: [[
                    '_result' => 100,
                    'msg' => 'Documento creado',
                    'idIngresado' => 44,
                    'OBJ' => json_encode([
                        ['orden' => 44, 'estado' => 1],
                    ], JSON_UNESCAPED_UNICODE),
                ]]
            );

            $result = $this->service(true, $repository)->createCurrentUserDocument();

            if (($result['documentId'] ?? 0) !== 44 || ($result['count'] ?? 0) !== 1) {
                throw new \Exception('invalid creation payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testChangeCurrentUserDocumentReturnsMessage(): void
    {
        echo "TEST 9: changeCurrentUserDocument returns message... ";

        try {
            $repository = new DocumentosRepositoryStub(
                changedDocuments: [[
                    '_result' => 100,
                    'msg' => 'Documento cambiado',
                ]]
            );

            $result = $this->service(true, $repository)->changeCurrentUserDocument(55);

            if (($result['documentId'] ?? 0) !== 55 || ($result['message'] ?? '') !== 'Documento cambiado') {
                throw new \Exception('invalid change payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCreateExpenseDocumentReturnsDocumentoFinal(): void
    {
        echo "TEST 10: createExpenseDocument returns documentoFinal... ";

        try {
            $repository = new DocumentosRepositoryStub(
                expenseDocuments: [[
                    '_result' => 100,
                    'msg' => 'Documento gasto creado',
                    'idIngresado' => 88,
                ]],
                documentRows: [
                    88 => ['objeto' => json_encode(['orden' => 88, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                ]
            );

            $result = $this->service(true, $repository)->createExpenseDocument([
                'nombre' => 'Caja menor',
                'descripcion' => 'Compra insumos',
                'valor' => 50000,
                'idTercero' => 10,
            ]);

            if (($result['documentId'] ?? 0) !== 88 || ($result['documentoFinal']['orden'] ?? 0) !== 88) {
                throw new \Exception('invalid expense payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCloseInvoiceDocumentReturnsDocumentoFinal(): void
    {
        echo "TEST 11: closeInvoiceDocument returns documentoFinal... ";

        try {
            $repository = new DocumentosRepositoryStub(
                documentRows: [
                    91 => ['objeto' => json_encode(['orden' => 91, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                ]
            );

            $result = $this->service(true, $repository)->closeInvoiceDocument(91);

            if (($result['documentoFinal']['orden'] ?? 0) !== 91) {
                throw new \Exception('invalid close payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCreateCreditAbonoDocumentReturnsDocumentoFinal(): void
    {
        echo "TEST 12: createCreditAbonoDocument returns documentoFinal... ";

        try {
            $repository = new DocumentosRepositoryStub(
                abonoDocuments: [[
                    '_result' => 100,
                    'msg' => 'Abono creado',
                    'idIngresado' => 77,
                ]],
                documentRows: [
                    77 => ['objeto' => json_encode(['orden' => 77, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                ]
            );

            $result = $this->service(true, $repository)->createCreditAbonoDocument([
                'cliente' => 9,
                'listado' => [[
                    'idDocBase' => 1,
                    'idProducto' => 'ABONO',
                    'nombreProducto' => 'Abono prueba',
                    'presioVenta' => 10000,
                    'id_externo_auxiliar' => 4,
                ]],
            ]);

            if (($result['documentId'] ?? 0) !== 77 || ($result['documentoFinal']['orden'] ?? 0) !== 77) {
                throw new \Exception('invalid abono payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testChangeDocumentBoxValidatesPayload(): void
    {
        echo "TEST 21: changeDocumentBox validates payload... ";

        try {
            $result = $this->service(true, new DocumentosRepositoryStub())->changeDocumentBox([
                'id' => 2,
                'usuarioEstadoCaja' => 5,
                'documentoActivoCaja' => 44,
            ]);

            if (($result['documentId'] ?? 0) !== 44 || ($result['affected'] ?? 0) !== 1) {
                throw new \Exception('invalid box change payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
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

    private function testLegacyResumenVentasReturnsLegacyPayload(): void
    {
        echo "TEST 22: getLegacySummary returns legacy payload for ventas... ";

        try {
            $repository = new DocumentosRepositoryStub(
                summaryResults: [
                    'sp_resumenVentas' => [[
                        'resumenVentas' => json_encode([['total' => 120000, 'cantidad' => 4]], JSON_UNESCAPED_UNICODE),
                    ]],
                ]
            );

            $request = new Request('POST', [], [
                '_fechaInicio' => '2026-04-01',
                '_fechaFin' => '2026-04-07',
            ], [], []);

            $service = new DocumentosService($request, new DocumentosServiceAuthContextStub(true), $repository);
            $result = $service->getLegacySummary('GET_RESUMEN_VENTAS', $request->all());

            if (($result['numdata'] ?? 0) !== 1 || ($result['data'][0]['total'] ?? 0) !== 120000) {
                throw new \Exception('invalid ventas summary payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testLegacyResumenClienteResolvesOrders(): void
    {
        echo "TEST 23: getLegacySummary resolves customer orders... ";

        try {
            $repository = new DocumentosRepositoryStub(
                summaryResults: [
                    'sp_resumenVentasCliente' => [[
                        'resumenVentas' => json_encode([['cliente' => '84455110', 'total' => 50000]], JSON_UNESCAPED_UNICODE),
                    ]],
                ],
                customerOrders: [10, 11]
            );

            $request = new Request('POST', [], [
                '_fechaInicio' => '2026-04-01',
                '_fechaFin' => '2026-04-07',
                '_idPrd' => '84455110',
            ], [], []);

            $service = new DocumentosService($request, new DocumentosServiceAuthContextStub(true), $repository);
            $result = $service->getLegacySummary('GET_RESUMEN_VENTA_CLIENTE', $request->all());

            if (($result['numdata'] ?? 0) !== 1 || ($result['data'][0]['cliente'] ?? '') !== '84455110') {
                throw new \Exception('invalid cliente summary payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testLegacyResumenVentasHorasUsesHourProcedure(): void
    {
        echo "TEST 24: getLegacySummary uses hour procedure when hours are present... ";

        try {
            $repository = new DocumentosRepositoryStub(
                summaryResults: [
                    'sp_resumenVentasHoras' => [[
                        'resumenVentas' => json_encode([['franja' => '08:00:00', 'total' => 33000]], JSON_UNESCAPED_UNICODE),
                    ]],
                ]
            );

            $request = new Request('POST', [], [
                '_fechaInicio' => '2026-04-01',
                '_fechaFin' => '2026-04-07',
                '_horaInicio' => '08:00',
                '_horaFin' => '10:00',
            ], [], []);

            $service = new DocumentosService($request, new DocumentosServiceAuthContextStub(true), $repository);
            $result = $service->getLegacySummary('GET_RESUMEN_VENTAS', $request->all());

            if (($result['data'][0]['franja'] ?? '') !== '08:00:00') {
                throw new \Exception('hour summary did not use expected procedure');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testLegacyResumenVentasIgnoresEmptyHours(): void
    {
        echo "TEST 25: getLegacySummary ignores empty hour filters... ";

        try {
            $repository = new DocumentosRepositoryStub(
                summaryResults: [
                    'sp_resumenVentas' => [[
                        'resumenVentas' => json_encode([['total' => 55000]], JSON_UNESCAPED_UNICODE),
                    ]],
                ]
            );

            $request = new Request('POST', [], [
                '_fechaInicio' => '2026-04-01',
                '_fechaFin' => '2026-04-07',
                '_horaInicio' => '',
                '_horaFin' => '',
            ], [], []);

            $service = new DocumentosService($request, new DocumentosServiceAuthContextStub(true), $repository);
            $result = $service->getLegacySummary('GET_RESUMEN_VENTAS', $request->all());

            if (($result['data'][0]['total'] ?? 0) !== 55000) {
                throw new \Exception('empty hour filters did not use base summary procedure');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCreatePayableCreditAbonoDocumentReturnsDocumentoFinal(): void
    {
        echo "TEST 13: createPayableCreditAbonoDocument returns documentoFinal... ";

        try {
            $repository = new DocumentosRepositoryStub(
                abonoPayableDocuments: [[
                    '_result' => 100,
                    'msg' => 'Abono por pagar creado',
                    'idIngresado' => 79,
                ]],
                documentRows: [
                    79 => ['objeto' => json_encode(['orden' => 79, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                ]
            );

            $result = $this->service(true, $repository)->createPayableCreditAbonoDocument([
                'cliente' => 12,
                'establecimiento' => 3,
                'listado' => [[
                    'idDocBase' => 2,
                    'idProducto' => 'ABONO-CXP',
                    'nombreProducto' => 'Abono proveedor',
                    'presioVenta' => 25000,
                    'id_externo_auxiliar' => 7,
                ]],
            ]);

            if (($result['documentId'] ?? 0) !== 79 || ($result['documentoFinal']['orden'] ?? 0) !== 79) {
                throw new \Exception('invalid payable abono payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCreateDevolucionDocumentReturnsDocumentoFinal(): void
    {
        echo "TEST 14: createDevolucionDocument returns documentoFinal... ";

        try {
            $repository = new DocumentosRepositoryStub(
                devolucionDocuments: [[
                    '_result' => 100,
                    'msg' => 'Devolución creada',
                    'idIngresado' => 81,
                ]],
                documentRows: [
                    81 => ['objeto' => json_encode(['orden' => 81, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                ],
                documentLines: [
                    1 => [
                        'orden' => 50,
                        'id_existencia' => 10,
                        'idProducto' => 'PRD-1',
                        'nombreProducto' => 'Producto devuelto',
                        'presioVenta' => 12000,
                        'porcent_iva' => 19,
                        'presioSinIVa' => 10084,
                        'IVA' => 1916,
                        'cant_real_descontada' => 1,
                    ],
                ]
            );

            $result = $this->service(true, $repository)->createDevolucionDocument([
                'idDocumentoFinal' => 50,
                'listado' => [[
                    'id' => 1,
                    'idProducto' => 'PRD-1',
                    'nombreProducto' => 'Producto devuelto',
                    'presioVenta' => 12000,
                    'porcent_iva' => 19,
                    'presioSinIVa' => 10084,
                    'IVA' => 1916,
                    'cant_devuelta' => 1,
                    'id_existencia' => 10,
                ]],
            ]);

            if (($result['documentId'] ?? 0) !== 81 || ($result['documentoFinal']['orden'] ?? 0) !== 81) {
                throw new \Exception('invalid devolucion payload');
            }
            if ($repository->lockOrder !== ['warehouse', 'product', 'existence', 'line']) {
                throw new \Exception('Inventory locks must precede document-line locks in a stable order');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCreateDevolucionRejectsUnassignedWarehouse(): void
    {
        echo "TEST 15: createDevolucion rejects an unassigned warehouse... ";

        try {
            $repository = new DocumentosRepositoryStub(
                documentLines: [
                    1 => [
                        'orden' => 50,
                        'id_existencia' => 10,
                        'idProducto' => 'PRD-1',
                        'cant_real_descontada' => 1,
                    ],
                ],
                existenceWarehouses: [10 => 99]
            );

            try {
                $this->service(true, $repository)->createDevolucionDocument([
                    'idDocumentoFinal' => 50,
                    'listado' => [['id' => 1, 'cant_devuelta' => 1]],
                ]);
                throw new \Exception('Expected an authorization failure');
            } catch (\RuntimeException $e) {
                if ($e->getMessage() !== 'No tiene acceso al documento de devolución') {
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

    private function testCreateNotaDebitoDocumentReturnsDocumentoFinal(): void
    {
        echo "TEST 16: createNotaDebitoDocument returns the saved response on retry... ";

        try {
            $repository = new DocumentosRepositoryStub(
                notaDebitoDocuments: [[
                    '_result' => 100,
                    'msg' => 'Nota débito creada',
                    'idIngresado' => 82,
                ]],
                documentRows: [
                    82 => ['objeto' => json_encode(['orden' => 82, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                ],
                documentLines: [
                    15 => [
                        'orden' => 33,
                        'cant_real_descontada' => 1,
                        'idProducto' => 'PRD-2',
                        'nombreProducto' => 'Producto ND',
                        'presioVenta' => 15000,
                        'porcent_iva' => 19,
                        'presioSinIVa' => 12605,
                        'IVA' => 2395,
                        'id_existencia' => 22,
                    ],
                ],
                documentViews: [
                    'FAC-1' => [
                        'nombre' => 'Factura 1',
                        'descripcion' => 'Factura de prueba',
                        'orden' => 33,
                        'cliente' => 8,
                        'idCCntCPagar' => 99,
                        'idCCntCajaGeneral' => 100,
                    ],
                ],
                creditMovements: [
                    33 => ['id' => 444],
                ]
            );

            $payload = [
                'idDocF' => 'FAC-1',
                'pdrReturn' => [[
                    'id' => 15,
                    'cnt' => 1,
                ]],
                'payReturn' => [[
                    'id' => 5,
                    'cnt' => 3000,
                ]],
                'exedente' => 2000,
            ];
            $service = $this->service(true, $repository);
            $result = $service->createNotaDebitoDocument($payload, 'nota-82');
            $retry = $service->createNotaDebitoDocument($payload, 'nota-82');

            if (($result['documentId'] ?? 0) !== 82 || ($result['documentoFinal']['orden'] ?? 0) !== 82
                || $result !== $retry || $repository->creditRefunds !== [[444, 123, 13000.0, 82]]) {
                throw new \Exception('invalid nota debito payload');
            }
            try {
                $service->createNotaDebitoDocument(array_replace($payload, ['exedente' => 1000]), 'nota-82');
                throw new \RuntimeException('Retry with another value accepted');
            } catch (\RuntimeException $exception) {
                if ($exception->getCode() !== 409 || count($repository->creditRefunds) !== 1) {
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

    private function testCloseRemisionDocumentReturnsDocumentoFinal(): void
    {
        echo "TEST 17: closeRemisionDocument returns documentoFinal... ";

        try {
            $repository = new DocumentosRepositoryStub(
                documentRows: [
                    92 => ['objeto' => json_encode(['orden' => 92, 'estado' => 1], JSON_UNESCAPED_UNICODE)],
                ]
            );

            $result = $this->service(true, $repository)->closeRemisionDocument(92);

            if (($result['documentoFinal']['orden'] ?? 0) !== 92) {
                throw new \Exception('invalid remision close payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testSendDocumentToDeliveryReturnsAffected(): void
    {
        echo "TEST 18: sendDocumentToDelivery returns affected... ";

        try {
            $result = $this->service(true, new DocumentosRepositoryStub())->sendDocumentToDelivery(61);

            if (($result['documentId'] ?? 0) !== 61 || ($result['affected'] ?? 0) !== 1) {
                throw new \Exception('invalid delivery payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCancelDocumentReturnsAffected(): void
    {
        echo "TEST 19: cancelDocument returns affected... ";

        try {
            $repository = new DocumentosRepositoryStub(
                documentRows: [
                    63 => ['objeto' => json_encode([
                        'orden' => 63,
                        'listado' => [
                            ['id' => 7, 'estado_linea_venta' => 'A'],
                            ['id' => 8, 'estado_linea_venta' => 'X'],
                        ],
                    ], JSON_UNESCAPED_UNICODE)],
                ],
                documentLines: [
                    7 => ['orden' => 63, 'id_existencia' => 10, 'idProducto' => 'PRD-7'],
                ]
            );

            $result = $this->service(true, $repository)->cancelDocument(63);

            if (($result['documentId'] ?? 0) !== 63 || ($result['affected'] ?? 0) !== 1) {
                throw new \Exception('invalid cancel payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testConvertDocumentToQuotationReturnsDocumentoFinal(): void
    {
        echo "TEST 20: convertDocumentToQuotation returns documentoFinal... ";

        try {
            $repository = new DocumentosRepositoryStub(
                documentRows: [
                    64 => ['objeto' => json_encode([
                        'orden' => 64,
                        'listado' => [
                            ['id' => 9, 'estado_linea_venta' => 'A'],
                        ],
                    ], JSON_UNESCAPED_UNICODE)],
                ],
                documentLines: [
                    9 => ['orden' => 64, 'id_existencia' => 10, 'idProducto' => 'PRD-9'],
                ]
            );

            $result = $this->service(true, $repository)->convertDocumentToQuotation(64);

            if (($result['documentId'] ?? 0) !== 64 || ($result['documentoFinal']['orden'] ?? 0) !== 64) {
                throw new \Exception('invalid quotation payload');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testCancelDocumentAllowsServiceLineWithoutExistence(): void
    {
        echo "TEST 26: cancelDocument handles service lines without stock existence... ";

        try {
            $repository = new DocumentosRepositoryStub(
                documentRows: [
                    65 => ['objeto' => json_encode([
                        'orden' => 65,
                        'listado' => [
                            ['id' => 10, 'estado_linea_venta' => 'A'],
                        ],
                    ], JSON_UNESCAPED_UNICODE)],
                ],
                documentLines: [
                    10 => ['orden' => 65, 'id_existencia' => null, 'idProducto' => 'SRV-10'],
                ]
            );
            $repository->productTypes['SRV-10'] = 2;

            $result = $this->service(true, $repository)->cancelDocument(65);

            if (($result['documentId'] ?? 0) !== 65
                || in_array('warehouse', $repository->lockOrder, true)
                || in_array('existence', $repository->lockOrder, true)) {
                throw new \Exception('Service line incorrectly required an inventory warehouse');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }
}

(new DocumentosServiceTest())->run();
