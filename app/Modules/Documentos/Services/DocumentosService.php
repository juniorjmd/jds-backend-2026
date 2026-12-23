<?php
declare(strict_types=1);

namespace App\Modules\Documentos\Services;

use App\Core\Http\Request;
use App\Modules\Compras\Support\PurchaseContentCanonicalizer;
use App\Modules\Documentos\Repositories\DocumentosRepository;

class DocumentosService
{
    public function __construct(
        private Request $request,
        private $authContext,
        private DocumentosRepository $repository
    ) {
    }

    public function listDocuments(int $userId, string $type = ''): array
    {
        $this->requireAuthenticatedUserId();

        return [[
            'documento_id' => 1,
            'nombre' => 'factura-001.pdf',
            'tipo' => $type ?: 'factura',
            'usuario_id' => $userId,
            'fecha_creacion' => date('Y-m-d H:i:s'),
        ]];
    }

    public function uploadDocument(int $userId, string $name, string $type, string $contentBase64): array
    {
        $this->requireAuthenticatedUserId();

        if (empty($name) || empty($type) || empty($contentBase64)) {
            throw new \RuntimeException('Faltan datos requeridos para subir el documento', 422);
        }

        return [
            'documento_id' => rand(100, 999),
            'nombre' => $name,
            'tipo' => $type,
            'usuario_id' => $userId,
            'url_descarga' => "https://example.com/download/{$name}",
            'fecha_creacion' => date('Y-m-d H:i:s'),
        ];
    }

    public function downloadDocument(int $documentId): array
    {
        $this->requireAuthenticatedUserId();

        if ($documentId <= 0) {
            throw new \RuntimeException('ID de documento inválido', 422);
        }

        return [
            'documento_id' => $documentId,
            'nombre' => 'factura-001.pdf',
            'tipo' => 'factura',
            'download_url' => "https://example.com/download/{$documentId}",
            'usuario_id' => 1,
        ];
    }

    public function deleteDocument(int $documentId): array
    {
        $this->requireAuthenticatedUserId();

        if ($documentId <= 0) {
            throw new \RuntimeException('ID de documento inválido', 422);
        }

        return [
            'documento_id' => $documentId,
            'deleted' => true,
            'fecha_eliminacion' => date('Y-m-d H:i:s'),
        ];
    }

    public function getCurrentUserDocuments(bool $validateBox): array
    {
        $userId = $this->requireAuthenticatedUserId();
        $rows = $this->repository()->getUserDocuments($userId, $validateBox);
        $documents = $this->decodeDocumentCollection($rows, 'objeto');

        return [
            'records' => $documents,
            'count' => count($documents),
        ];
    }

    public function getLegacySummary(string $action, array $payload): array
    {
        $userId = $this->requireAuthenticatedUserId();
        $config = $this->summaryConfig($action);

        $params = [
            '_usuario' => $userId,
            'fechaInicio' => (string) ($payload['_fechaInicio'] ?? ''),
            'fechaFin' => (string) ($payload['_fechaFin'] ?? ''),
            'id' => $this->buildLegacySummaryTraceId($userId),
        ];

        foreach ($config['required'] as $requiredKey) {
            if (!array_key_exists($requiredKey, $payload) || $payload[$requiredKey] === '' || $payload[$requiredKey] === null) {
                throw new \RuntimeException('faltan datos necesarios para generar la operacion', 422);
            }
        }

        if (!empty($config['usesIdPrd'])) {
            $params['idPrd'] = $this->normalizeSummaryIdPrd($action, $payload['_idPrd']);
        }

        if ($action === 'GET_RESUMEN_CUENTAS_POR_PAGAR_POR_PROVEEDOR') {
            $params['prov'] = (int) $payload['_proveedor'];
        }

        if ($action === 'GET_RESUMEN_CUENTAS_POR_COBRAR_POR_CLIENTE') {
            $params['_cliente'] = (int) $payload['_cliente'];
        }

        if ($action === 'GET_RESUMEN_VENTAS' && isset($payload['_horaInicio'], $payload['_horaFin']) && $payload['_horaInicio'] !== '' && $payload['_horaFin'] !== '') {
            $params['horaInicio'] = $this->normalizeHour((string) $payload['_horaInicio']);
            $params['horaFin'] = $this->normalizeHour((string) $payload['_horaFin']);
        }

        $rows = $this->repository()->executeResumenProcedure($config['procedure'], $params);

        return $this->normalizeLegacySummaryRows($rows, $config['jsonColumn']);
    }

    public function createCurrentUserDocument(): array
    {
        $userId = $this->requireAuthenticatedUserId();
        $rows = $this->repository()->createDocumentByUser($userId);

        return $this->normalizeDocumentCreationResult($rows, 'Documento de venta creado correctamente');
    }

    public function createCurrentUserPurchaseDocument(int $establishmentId): array
    {
        if ($establishmentId <= 0) {
            throw new \RuntimeException('Error de datos, faltan uno o más valores para la consulta', 422);
        }

        $userId = $this->requireAuthenticatedUserId();
        $rows = $this->repository()->createPurchaseDocumentByUser($userId, $establishmentId);

        return $this->normalizeDocumentCreationResult($rows, 'Documento de compra creado correctamente');
    }

    public function changeCurrentUserDocument(int $documentId): array
    {
        if ($documentId <= 0) {
            throw new \RuntimeException('Error de datos, faltan uno o más valores para la consulta', 422);
        }

        $userId = $this->requireAuthenticatedUserId();
        $rows = $this->repository()->changeActiveDocument($userId, $documentId);
        $firstRow = $this->assertProcedureSuccess($rows, 'cambiarDocumentoActual');

        return [
            'message' => $this->procedureMessage($firstRow, 'Documento activo actualizado correctamente'),
            'documentId' => $documentId,
        ];
    }

    public function changeCurrentUserPurchaseDocument(int $documentId): array
    {
        if ($documentId <= 0) {
            throw new \RuntimeException('Error de datos, faltan uno o más valores para la consulta', 422);
        }

        $this->requireAuthenticatedUserId();
        $rows = $this->repository()->changeActivePurchaseDocument($documentId);
        $firstRow = $this->assertProcedureSuccess($rows, 'cambiarDocumentoCompraActual');

        return [
            'message' => $this->procedureMessage($firstRow, 'Documento de compra activo actualizado correctamente'),
            'documentId' => $documentId,
        ];
    }

    public function createExpenseDocument(array $payload): array
    {
        $this->assertRequiredKeys($payload, ['nombre', 'descripcion', 'valor', 'idTercero']);

        $userId = $this->requireAuthenticatedUserId();
        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            $documentId = $this->extractProcedureDocumentId(
                $repository->createExpenseDocumentByUser($userId),
                'crearNuevoDocumentoGasto'
            );

            $repository->insertDocumentLine([
                'orden' => $documentId,
                'idDocumento' => $documentId,
                'idProducto' => 'Gasto-000001',
                'nombreProducto' => sprintf('Gasto : %s => Descripcion : %s', (string) $payload['nombre'], (string) $payload['descripcion']),
                'presioVenta' => (float) $payload['valor'],
                'porcent_iva' => 0,
                'presioSinIVa' => (float) $payload['valor'],
                'IVA' => 0,
                'cantidadVendida' => 1,
                'valorTotal' => (float) $payload['valor'],
                'usuario' => $userId,
                'cant_real_descontada' => 1,
                'id_existencia' => 999999999,
                'estado_linea_venta' => 'G',
            ]);

            $repository->updateExpenseDocumentMetadata($documentId, (int) $payload['idTercero'], (float) $payload['valor']);
            $documentoFinal = $this->fetchDocumentObject($documentId);
            $repository->commitTransaction();

            return $this->buildDocumentActionResponse('Documento de gasto creado correctamente', $documentId, $documentoFinal);
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    public function createCreditAbonoDocument(array $payload): array
    {
        return $this->createAbonoDocument($payload, false);
    }

    public function createPayableCreditAbonoDocument(array $payload): array
    {
        return $this->createAbonoDocument($payload, true);
    }

    public function createDevolucionDocument(array $payload): array
    {
        $this->assertRequiredKeys($payload, ['idDocumentoFinal', 'listado']);
        $this->assertListPayload($payload['listado']);

        $userId = $this->requireAuthenticatedUserId();
        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            $returnItems = array_values(array_filter(
                (array) $payload['listado'],
                static fn (mixed $item): bool => is_array($item) && (float) ($item['cant_devuelta'] ?? 0) > 0
            ));
            if ($returnItems === []) {
                throw new \RuntimeException('Debe enviar al menos una cantidad de devolución mayor que cero', 422);
            }
            $returnLines = $this->authorizeAndLockReturnLines(
                $userId,
                $repository,
                array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), $returnItems)
            );
            $requestedByLine = [];
            foreach ($returnItems as $item) {
                $lineId = (int) ($item['id'] ?? 0);
                $line = $returnLines[$lineId];
                if ((int) ($line['orden'] ?? 0) !== (int) $payload['idDocumentoFinal']) {
                    throw new \RuntimeException('No tiene acceso al documento de devolución', 403);
                }
                $requestedByLine[$lineId] = ($requestedByLine[$lineId] ?? 0.0) + (float) $item['cant_devuelta'];
            }
            foreach ($requestedByLine as $lineId => $quantity) {
                $this->assertReturnQuantity($returnLines[$lineId], $quantity, (int) $lineId);
            }

            $documentId = $this->extractProcedureDocumentId(
                $repository->createDevolucionByUser($userId, (int) $payload['idDocumentoFinal']),
                'crearNuevoDocumentoDevolucion'
            );

            foreach ($returnItems as $item) {
                $quantity = (float) ($item['cant_devuelta'] ?? 0);
                $line = $returnLines[(int) $item['id']];

                $this->assertProcedureSuccess(
                    $repository->returnProductFromDevolucionLine((int) $item['id'], $quantity),
                    'sp_devolver_producto_devolucion'
                );

                $repository->insertDocumentLine([
                    'orden' => $documentId,
                    'idDocumento' => $documentId,
                    'idProducto' => $line['idProducto'],
                    'nombreProducto' => $line['nombreProducto'],
                    'presioVenta' => (float) $line['presioVenta'],
                    'porcent_iva' => (float) ($line['porcent_iva'] ?? 0),
                    'presioSinIVa' => (float) ($line['presioSinIVa'] ?? 0),
                    'IVA' => (float) ($line['IVA'] ?? 0),
                    'cantidadVendida' => $quantity,
                    'valorTotal' => (float) $line['presioVenta'] * $quantity,
                    'usuario' => $userId,
                    'cant_real_descontada' => $quantity,
                    'id_existencia' => (int) $line['id_existencia'],
                    'estado_linea_venta' => 'D',
                ]);
            }

            $repository->updateDocumentCounterByName($documentId, 'comprobante_devolucion', true);
            $documentoFinal = $this->fetchDocumentObject($documentId);
            $repository->commitTransaction();

            return $this->buildDocumentActionResponse('Documento de devolución generado correctamente', $documentId, $documentoFinal);
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    public function createNotaDebitoDocument(array $payload, string $requestId = ''): array
    {
        $this->assertRequiredKeys($payload, ['idDocF', 'pdrReturn', 'payReturn', 'exedente']);
        $this->assertListPayload($payload['pdrReturn']);

        $userId = $this->requireAuthenticatedUserId();
        $requestId = trim($requestId);
        $requestKey = $requestId === '' ? null : hash('sha256', 'compra_nota_debito:' . $this->normalizePurchaseRequestId($requestId));
        $fingerprint = $requestKey === null ? null : hash('sha256', json_encode([
            $userId, $payload['idDocF'], $payload['pdrReturn'], $payload['payReturn'], $payload['exedente'],
        ], JSON_THROW_ON_ERROR));
        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            if ($requestKey !== null) {
                $receipt = $repository->claimPurchaseCreditRequest($requestKey, $fingerprint);
                if ($receipt !== null) {
                    $repository->commitTransaction();
                    return $receipt;
                }
            }

            $sourceDocument = $repository->getDocumentViewByCode((string) $payload['idDocF']);
            if ($sourceDocument === null) {
                throw new \RuntimeException('No tiene acceso al documento de devolución', 403);
            }
            $returnItems = array_values(array_filter(
                (array) $payload['pdrReturn'],
                static fn (mixed $item): bool => is_array($item) && (float) ($item['cnt'] ?? 0) > 0
            ));
            if ($returnItems === []) {
                throw new \RuntimeException('Debe enviar al menos una cantidad de devolución mayor que cero', 422);
            }
            $returnLines = $this->authorizeAndLockReturnLines(
                $userId,
                $repository,
                array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), $returnItems)
            );
            $requestedByLine = [];
            foreach ($returnItems as $item) {
                $lineId = (int) ($item['id'] ?? 0);
                $line = $returnLines[$lineId];
                if ((int) ($line['orden'] ?? 0) !== (int) ($sourceDocument['orden'] ?? 0)) {
                    throw new \RuntimeException('No tiene acceso al documento de devolución', 403);
                }
                $requestedByLine[$lineId] = ($requestedByLine[$lineId] ?? 0.0) + (float) $item['cnt'];
            }
            foreach ($requestedByLine as $lineId => $quantity) {
                $this->assertReturnQuantity($returnLines[$lineId], $quantity, (int) $lineId);
            }

            $documentId = $this->extractProcedureDocumentId(
                $repository->createNotaDebitoByUser($userId, (string) $payload['idDocF']),
                'crearNuevoDocumentoNotaDebito'
            );

            $totalReturned = 0.0;
            foreach ($returnItems as $item) {
                $quantity = (float) ($item['cnt'] ?? 0);

                $line = $returnLines[(int) $item['id']];

                $this->assertProcedureSuccess(
                    $repository->returnProductFromNotaDebitoLine((int) $item['id'], $quantity),
                    'sp_devolver_producto_nota_debito'
                );

                $unitPrice = (float) ($line['presioVenta'] ?? 0);
                $totalReturned += $unitPrice * $quantity;

                $repository->insertDocumentLine([
                    'orden' => $documentId,
                    'idDocumento' => $documentId,
                    'idProducto' => $line['idProducto'],
                    'nombreProducto' => $line['nombreProducto'],
                    'presioVenta' => $unitPrice,
                    'porcent_iva' => (float) ($line['porcent_iva'] ?? 0),
                    'presioSinIVa' => (float) ($line['presioSinIVa'] ?? 0),
                    'IVA' => (float) ($line['IVA'] ?? 0),
                    'cantidadVendida' => $quantity,
                    'valorTotal' => $unitPrice * $quantity,
                    'usuario' => $userId,
                    'cant_real_descontada' => $quantity,
                    'id_existencia' => (int) ($line['id_existencia'] ?? 0),
                    'idDocBase' => (int) $line['orden'],
                    'estado_linea_venta' => 'D',
                ]);
            }

            $repository->updateDocumentCounterByName($documentId, 'comprobante_nota_debito');
            $sourceDocument = $repository->getDocumentViewByCode((string) $payload['idDocF']);

            if ($sourceDocument !== null) {
                $operationId = $repository->insertAccountingOperation(
                    $userId,
                    (string) $payload['idDocF'],
                    (string) ($sourceDocument['nombre'] ?? ''),
                    (string) ($sourceDocument['descripcion'] ?? ''),
                    (int) ($sourceDocument['orden'] ?? 0),
                    (int) ($sourceDocument['cliente'] ?? 0)
                );

                $excedente = (float) ($payload['exedente'] ?? 0);
                if ($excedente > 0) {
                    $repository->insertDebitCreditTransaction(
                        (int) ($sourceDocument['idCCntCPagar'] ?? 0),
                        0,
                        $excedente,
                        $userId,
                        $operationId,
                        'Nota Debito',
                        (int) ($sourceDocument['cliente'] ?? 0)
                    );
                }

                $creditMovement = $repository->getCreditMovementByInvoice((int) ($sourceDocument['orden'] ?? 0));
                if ($creditMovement !== null) {
                    $creditAmount = round($totalReturned - $excedente, 2);
                    if ($creditAmount < 0) {
                        throw new \RuntimeException('El excedente supera el valor de la devolución.', 422);
                    }
                    if ($creditAmount > 0) {
                        $repository->insertCreditMovementAbono((int) $creditMovement['id'], $userId, $creditAmount, $documentId);
                    }
                }

                foreach ((array) ($payload['payReturn'] ?? []) as $item) {
                    $amount = (float) ($item['cnt'] ?? 0);
                    if ($amount <= 0) {
                        continue;
                    }

                    $repository->insertPaymentReturnTransactionFromMedium(
                        (int) $item['id'],
                        $amount,
                        (int) ($sourceDocument['idCCntCajaGeneral'] ?? 0),
                        $userId,
                        $operationId,
                        (int) ($sourceDocument['cliente'] ?? 0)
                    );
                }
            }

            $documentoFinal = $this->fetchDocumentObject($documentId);
            $response = $this->buildDocumentActionResponse('Documento de nota débito generado correctamente', $documentId, $documentoFinal);
            if ($requestKey !== null) {
                $repository->savePurchaseCreditResponse($requestKey, $response);
            }
            $repository->commitTransaction();
            return $response;
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    public function closeInvoiceDocument(int $documentId, string $requestId = ''): array
    {
        return $this->closeDocumentByType(
            $documentId,
            'venta',
            true,
            'Documento de factura cerrado correctamente',
            $requestId
        );
    }

    public function closeRemisionDocument(int $documentId): array
    {
        return $this->closeDocumentByType($documentId, 'remision', false, 'Documento de remisión cerrado correctamente');
    }

    public function sendDocumentToDelivery(int $documentId): array
    {
        $this->requireValidDocumentId($documentId);
        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            $repository->updateDocumentToDelivery($documentId);
            $this->assertProcedureSuccess($repository->generateDeliveryDocument($documentId), 'generarDomicilio');
            $repository->commitTransaction();

            return [
                'message' => 'Documento enviado a domicilio correctamente',
                'documentId' => $documentId,
                'affected' => 1,
            ];
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    public function cancelDocument(int $documentId): array
    {
        $this->requireValidDocumentId($documentId);
        $userId = $this->requireAuthenticatedUserId();
        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            if (!$repository->userOwnsDocument($userId, $documentId)) {
                throw new \RuntimeException('Documento no disponible', 404);
            }
            $documentoFinal = $this->fetchDocumentObject($documentId);
            $activeLines = array_values(array_filter(
                (array) ($documentoFinal['listado'] ?? []),
                static fn (mixed $line): bool => is_array($line) && ($line['estado_linea_venta'] ?? '') === 'A'
            ));
            $this->authorizeAndLockReturnLines(
                $userId,
                $repository,
                array_map(static fn (array $line): int => (int) ($line['id'] ?? 0), $activeLines)
            );
            foreach ((array) ($documentoFinal['listado'] ?? []) as $line) {
                if (($line['estado_linea_venta'] ?? '') !== 'A') {
                    continue;
                }

                $this->assertProcedureSuccess(
                    $repository->returnProductFromSaleLine((int) $line['id']),
                    'sp_devolver_producto'
                );
            }

            $firstRow = $this->assertProcedureSuccess(
                $repository->cancelDocumentByUser($userId, $documentId),
                'cancelarDocumento'
            );
            $repository->commitTransaction();

            return [
                'message' => $this->procedureMessage($firstRow, 'Documento cancelado correctamente'),
                'documentId' => $documentId,
                'affected' => 1,
            ];
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    public function convertDocumentToQuotation(int $documentId): array
    {
        $this->requireValidDocumentId($documentId);
        $userId = $this->requireAuthenticatedUserId();
        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            if (!$repository->userOwnsDocument($userId, $documentId)) {
                throw new \RuntimeException('Documento no disponible', 404);
            }
            $documentoFinal = $this->fetchDocumentObject($documentId);
            $activeLines = array_values(array_filter(
                (array) ($documentoFinal['listado'] ?? []),
                static fn (mixed $line): bool => is_array($line) && ($line['estado_linea_venta'] ?? '') === 'A'
            ));
            $this->authorizeAndLockReturnLines(
                $userId,
                $repository,
                array_map(static fn (array $line): int => (int) ($line['id'] ?? 0), $activeLines)
            );
            foreach ((array) ($documentoFinal['listado'] ?? []) as $line) {
                if (($line['estado_linea_venta'] ?? '') !== 'A') {
                    continue;
                }

                $this->assertProcedureSuccess(
                    $repository->returnProductFromQuotationLine((int) $line['id']),
                    'sp_devolver_producto_cotizacion'
                );
            }

            $firstRow = $this->assertProcedureSuccess(
                $repository->createQuotationByUser($userId, $documentId),
                'SP_CREAR_DOCUMENTO_COTIZACION'
            );
            $documentoFinal = $this->fetchDocumentObject($documentId);
            $repository->commitTransaction();

            return $this->buildDocumentActionResponse(
                $this->procedureMessage($firstRow, 'Documento convertido en cotización correctamente'),
                $documentId,
                $documentoFinal
            );
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    public function changeDocumentBox(array $payload): array
    {
        $this->assertRequiredKeys($payload, ['id', 'usuarioEstadoCaja', 'documentoActivoCaja']);

        $boxId = (int) $payload['id'];
        $userId = (int) $payload['usuarioEstadoCaja'];
        $documentId = (int) $payload['documentoActivoCaja'];

        if ($boxId <= 0 || $userId <= 0 || $documentId <= 0) {
            throw new \RuntimeException('Error de datos, faltan uno o más valores para la consulta', 422);
        }

        $this->repository()->changeDocumentBox($boxId, $userId, $documentId);

        return [
            'message' => 'Documento cambiado de caja correctamente',
            'documentId' => $documentId,
            'affected' => 1,
        ];
    }

    private function requireAuthenticatedUserId(): int
    {
        $authResult = $this->authContext->resolve($this->request);

        if (!($authResult['success'] ?? false)) {
            throw new \RuntimeException(
                (string) ($authResult['message'] ?? 'Usuario no autenticado'),
                (int) ($authResult['status'] ?? 401)
            );
        }

        $userId = (int) ($authResult['compact_user']['id'] ?? $authResult['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('Usuario no autenticado', 401);
        }

        return $userId;
    }

    private function normalizeDocumentCreationResult(array $rows, string $defaultMessage): array
    {
        $firstRow = $this->assertProcedureSuccess($rows, 'crearDocumento');
        $documents = $this->decodeDocumentCollection($rows, 'OBJ');
        $documentId = isset($firstRow['idIngresado']) ? (int) $firstRow['idIngresado'] : $this->detectDocumentId($documents);

        return [
            'message' => $this->procedureMessage($firstRow, $defaultMessage),
            'documentId' => $documentId,
            'records' => $documents,
            'count' => count($documents),
        ];
    }

    private function createAbonoDocument(array $payload, bool $payable): array
    {
        $this->assertRequiredKeys($payload, ['cliente', 'listado']);
        if ($payable) {
            $this->assertRequiredKeys($payload, ['establecimiento']);
        }
        $this->assertListPayload($payload['listado']);

        $userId = $this->requireAuthenticatedUserId();
        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            $documentId = $this->extractProcedureDocumentId(
                $payable
                    ? $repository->createPayableCreditAbonoByUser($userId, (int) $payload['cliente'], (int) $payload['establecimiento'])
                    : $repository->createCreditAbonoByUser($userId, (int) $payload['cliente']),
                $payable ? 'crearNuevoDocumentoAbonoCxP' : 'crearNuevoDocumentoAbonoCxC'
            );

            foreach ((array) $payload['listado'] as $item) {
                $price = (float) ($item['presioVenta'] ?? 0);
                if ($price <= 0) {
                    continue;
                }

                $repository->insertDocumentLine([
                    'idDocBase' => (int) ($item['idDocBase'] ?? 0),
                    'orden' => $documentId,
                    'idDocumento' => $documentId,
                    'idProducto' => $item['idProducto'],
                    'nombreProducto' => $item['nombreProducto'],
                    'presioVenta' => $price,
                    'porcent_iva' => 0,
                    'presioSinIVa' => $price,
                    'IVA' => 0,
                    'id_externo_auxiliar' => $item['id_externo_auxiliar'] ?? null,
                    'cantidadVendida' => 1,
                    'valorTotal' => $price,
                    'usuario' => $userId,
                    'cant_real_descontada' => 1,
                    'id_existencia' => 999999999,
                    'estado_linea_venta' => 'C',
                ]);
            }

            $documentoFinal = $this->fetchDocumentObject($documentId);
            $repository->commitTransaction();

            return $this->buildDocumentActionResponse(
                $payable ? 'Documento de abono por pagar creado correctamente' : 'Documento de abono creado correctamente',
                $documentId,
                $documentoFinal
            );
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    private function closeDocumentByType(
        int $documentId,
        string $typeName,
        bool $touchDateTime,
        string $message,
        string $requestId = ''
    ): array
    {
        $this->requireValidDocumentId($documentId);
        $repository = $this->repository();
        $repository->beginTransaction();

        try {
            if ($repository->getDocumentObjectRow($documentId) === null) {
                throw new \RuntimeException('Error al obtener los datos del documento enviado !!!', 404);
            }

            $isPurchase = $repository->isPurchaseDraftDocument($documentId);
            $resolvedTypeName = $isPurchase ? 'comprobante_compras' : $typeName;

            if ($isPurchase) {
                $payload = $repository->getPurchaseIdempotencyPayload($documentId);
                $payments = $repository->getDocumentPayments($documentId);
                $contentHash = PurchaseContentCanonicalizer::hash(
                    $payload['document'] ?? [],
                    $payload['lines'] ?? [],
                    $payments
                );
                $requestId = $this->normalizePurchaseRequestId($requestId);
                $userId = $this->requireAuthenticatedUserId();
                $repository->lockDocumentForUpdate($documentId);

                $existingByRequest = $repository->getPurchaseApplicationByRequestId($requestId);
                if ($existingByRequest !== null) {
                    if ((int) ($existingByRequest['id_documento'] ?? 0) !== $documentId
                        || (string) ($existingByRequest['content_hash'] ?? '') !== $contentHash) {
                        throw new \RuntimeException('El request_id ya fue usado con otro documento o contenido', 409);
                    }
                    if (($existingByRequest['estado'] ?? '') === 'APLICADA') {
                        $documentoFinal = $this->fetchDocumentObject($documentId);
                        $repository->commitTransaction();
                        return $this->buildDocumentActionResponse(
                            'Documento de compra ya aplicado',
                            $documentId,
                            $documentoFinal
                        );
                    }
                    if (($existingByRequest['estado'] ?? '') === 'REVERSADA') {
                        throw new \RuntimeException('La solicitud fue reversada; inicie una revisión nueva', 409);
                    }
                }

                $existingByDocument = $repository->getPurchaseApplication($documentId);
                if ($existingByDocument !== null
                    && ($existingByDocument['estado'] ?? '') === 'APLICADA') {
                    if ((string) ($existingByDocument['content_hash'] ?? '') !== $contentHash) {
                        throw new \RuntimeException('La compra ya fue aplicada con contenido distinto', 409);
                    }
                    $documentoFinal = $this->fetchDocumentObject($documentId);
                    $repository->commitTransaction();
                    return $this->buildDocumentActionResponse(
                        'Documento de compra ya aplicado',
                        $documentId,
                        $documentoFinal
                    );
                }

                $repository->setPurchaseApplicationContext(
                    $documentId,
                    $requestId,
                    $contentHash,
                    1,
                    $userId
                );
            }

            $repository->updateDocumentTypeByName($documentId, $resolvedTypeName, $touchDateTime);
            $this->assertProcedureSuccess($repository->closeDocumentPayments($documentId), 'actualizaCierresPagos');
            $this->assertProcedureSuccess($repository->updateBonosBalance($documentId), 'sp_actualizar_saldo_bonos');
            $documentoFinal = $this->fetchDocumentObject($documentId);
            $repository->commitTransaction();

            return $this->buildDocumentActionResponse($message, $documentId, $documentoFinal);
        } catch (\Throwable $e) {
            $repository->rollBackTransaction();
            throw $e;
        }
    }

    private function assertProcedureSuccess(array $rows, string $procedureName): array
    {
        if ($rows === []) {
            throw new \RuntimeException("Error de datos, Procedimiento: {$procedureName} sin respuesta", 500);
        }

        $firstRow = $rows[0];
        $procedureResult = isset($firstRow['_result']) ? (int) $firstRow['_result'] : 100;

        if ($procedureResult !== 100) {
            $message = trim((string) ($firstRow['msg'] ?? ''));
            if ($message === '') {
                $message = "Error de datos, Procedimiento: {$procedureName}";
            }

            throw new \RuntimeException($message, 400);
        }

        return $firstRow;
    }

    private function extractProcedureDocumentId(array $rows, string $procedureName): int
    {
        $firstRow = $this->assertProcedureSuccess($rows, $procedureName);
        $documentId = (int) ($firstRow['idIngresado'] ?? 0);

        if ($documentId <= 0) {
            throw new \RuntimeException("Error de datos, Procedimiento: {$procedureName} sin idIngresado", 500);
        }

        return $documentId;
    }

    private function fetchDocumentObject(int $documentId): array
    {
        $row = $this->repository()->getDocumentObjectRow($documentId);
        if ($row === null) {
            throw new \RuntimeException('Error al obtener los datos del documento enviado !!!', 404);
        }

        $decoded = json_decode((string) ($row['objeto'] ?? ''), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Error al decodificar JSON: documento inválido', 500);
        }

        return $decoded;
    }

    private function buildDocumentActionResponse(string $message, ?int $documentId = null, ?array $documentoFinal = null): array
    {
        $response = ['message' => $message, 'affected' => 1];
        if ($documentId !== null) {
            $response['documentId'] = $documentId;
        }
        if ($documentoFinal !== null) {
            $response['documentoFinal'] = $documentoFinal;
        }

        return $response;
    }

    private function requireValidDocumentId(int $documentId): void
    {
        if ($documentId <= 0) {
            throw new \RuntimeException('Error en el código del documento enviado !!!', 422);
        }
    }

    private function authorizeAndLockReturnLines(
        int $userId,
        DocumentosRepository $repository,
        array $lineIds
    ): array {
        $candidateLines = [];
        $warehouseIds = [];
        $serviceProductsWithoutExistence = [];
        foreach (array_unique($lineIds) as $lineId) {
            $lineId = (int) $lineId;
            if ($lineId <= 0) {
                throw new \RuntimeException('Línea de documento inválida', 422);
            }

            $line = $repository->getDocumentLine($lineId);
            if ($line === null) {
                throw new \RuntimeException('Línea de documento no disponible', 404);
            }
            $productId = trim((string) ($line['idProducto'] ?? ''));
            $existenceId = (int) ($line['id_existencia'] ?? 0);
            if ($productId === '') {
                throw new \RuntimeException('La línea no identifica un producto', 409);
            }

            if ($existenceId <= 0) {
                if ($repository->getProductType($productId) !== 2) {
                    throw new \RuntimeException('No se puede determinar la bodega de la devolución', 403);
                }

                $serviceProductsWithoutExistence[$productId] = true;
                $line['_warehouseId'] = 0;
                $candidateLines[$lineId] = $line;
                continue;
            }

            $warehouseId = $existenceId > 0
                ? $repository->getWarehouseIdForExistence($existenceId)
                : null;
            if ($warehouseId === null || $warehouseId <= 0) {
                throw new \RuntimeException('No se puede determinar la bodega de la devolución', 403);
            }

            $hasWarehouseAccess = false;
            foreach ($this->authContext->getUserSalesWarehouseScopes($userId) as $scope) {
                if ((int) ($scope['idBodega'] ?? 0) === $warehouseId) {
                    $hasWarehouseAccess = true;
                    break;
                }
            }
            if (!$hasWarehouseAccess) {
                throw new \RuntimeException('No tiene acceso al documento de devolución', 403);
            }

            $line['_warehouseId'] = $warehouseId;
            $candidateLines[$lineId] = $line;
            $warehouseIds[$warehouseId] = true;
        }

        $warehouseIds = array_keys($warehouseIds);
        sort($warehouseIds, SORT_NUMERIC);
        foreach ($warehouseIds as $warehouseId) {
            if (!$repository->lockActiveWarehouse((int) $warehouseId)) {
                throw new \RuntimeException('La bodega de la devolución no existe o no está activa', 403);
            }
        }

        $productIds = [];
        foreach ($candidateLines as $line) {
            $productId = trim((string) ($line['idProducto'] ?? ''));
            if ($productId !== '') {
                $productIds[$productId] = true;
            }
        }
        $productIds = array_keys($productIds);
        sort($productIds, SORT_STRING);
        foreach ($productIds as $productId) {
            if (isset($serviceProductsWithoutExistence[$productId])) {
                $productType = $repository->getProductTypeForUpdate($productId);
                if ($productType === null) {
                    throw new \RuntimeException('El producto de la devolución no existe', 409);
                }
                if ($productType !== 2) {
                    throw new \RuntimeException('El producto de la devolución cambió durante la operación', 409);
                }
                continue;
            }

            if (!$repository->lockProductForUpdate($productId)) {
                throw new \RuntimeException('El producto de la devolución no existe', 409);
            }
        }

        uasort($candidateLines, static function (array $left, array $right): int {
            return [(int) $left['_warehouseId'], (string) $left['idProducto'], (int) $left['id_existencia']]
                <=> [(int) $right['_warehouseId'], (string) $right['idProducto'], (int) $right['id_existencia']];
        });
        $lockedExistences = [];
        foreach ($candidateLines as $line) {
            $existenceId = (int) ($line['id_existencia'] ?? 0);
            if ($existenceId <= 0 || isset($lockedExistences[$existenceId])) {
                continue;
            }
            if (!$repository->lockExistenceForUpdate(
                $existenceId,
                (string) $line['idProducto'],
                (int) $line['_warehouseId']
            )) {
                throw new \RuntimeException('La existencia de la devolución cambió durante la operación', 409);
            }
            $lockedExistences[$existenceId] = true;
        }

        $lineIds = array_keys($candidateLines);
        sort($lineIds, SORT_NUMERIC);
        $lines = [];
        foreach ($lineIds as $lineId) {
            $line = $repository->getDocumentLineForUpdate((int) $lineId);
            $candidate = $candidateLines[$lineId];
            if (
                $line === null
                || (string) ($line['idProducto'] ?? '') !== (string) ($candidate['idProducto'] ?? '')
                || (int) ($line['id_existencia'] ?? 0) !== (int) ($candidate['id_existencia'] ?? 0)
            ) {
                throw new \RuntimeException('La línea del documento cambió durante la operación', 409);
            }
            $line['_warehouseId'] = (int) $candidate['_warehouseId'];
            $lines[(int) $lineId] = $line;
        }

        return $lines;
    }

    private function assertReturnQuantity(array $line, float $quantity, int $lineId): void
    {
        if ($quantity <= 0 || $quantity > (float) ($line['cant_real_descontada'] ?? 0)) {
            throw new \RuntimeException("Cantidad de devolución inválida para la línea {$lineId}", 422);
        }
    }

    private function assertRequiredKeys(array $payload, array $keys): void
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload) || $payload[$key] === '' || $payload[$key] === null) {
                throw new \RuntimeException('Error de datos, faltan uno o más valores para la consulta', 422);
            }
        }
    }

    private function assertListPayload(mixed $list): void
    {
        if (!is_array($list) || $list === []) {
            throw new \RuntimeException('No existe informacion necesaria para generar el abono', 422);
        }
    }

    private function decodeDocumentCollection(array $rows, string $jsonColumn): array
    {
        foreach ($rows as $row) {
            if (!isset($row[$jsonColumn])) {
                continue;
            }

            $decoded = json_decode((string) $row[$jsonColumn], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new \RuntimeException('Error al decodificar JSON: ' . json_last_error_msg(), 500);
            }

            return is_array($decoded) ? array_values($decoded) : [];
        }

        return [];
    }

    private function procedureMessage(array $row, string $defaultMessage): string
    {
        $message = trim((string) ($row['msg'] ?? ''));
        return $message !== '' ? $message : $defaultMessage;
    }

    private function detectDocumentId(array $documents): ?int
    {
        foreach ($documents as $document) {
            if ((int) ($document['estado'] ?? 0) === 1 && isset($document['orden'])) {
                return (int) $document['orden'];
            }
        }

        if (isset($documents[0]['orden'])) {
            return (int) $documents[0]['orden'];
        }

        return null;
    }

    private function repository(): DocumentosRepository
    {
        return $this->repository;
    }

    private function summaryConfig(string $action): array
    {
        return match ($action) {
            'GET_RESUMEN_VENTA_PRODUCTOS' => ['procedure' => 'sp_resumenVentasProductos', 'jsonColumn' => 'resumenVentas', 'required' => ['_fechaInicio', '_fechaFin', '_idPrd'], 'usesIdPrd' => true],
            'GET_RESUMEN_VENTA_CATEGORIAS' => ['procedure' => 'sp_resumenVentasCategorias', 'jsonColumn' => 'resumenVentas', 'required' => ['_fechaInicio', '_fechaFin', '_idPrd'], 'usesIdPrd' => true],
            'GET_RESUMEN_VENTA_VENDEDOR' => ['procedure' => 'sp_resumenVentasVendedor', 'jsonColumn' => 'resumenVentas', 'required' => ['_fechaInicio', '_fechaFin', '_idPrd'], 'usesIdPrd' => true],
            'GET_RESUMEN_VENTA_CAJERO' => ['procedure' => 'sp_resumenVentasUsuario', 'jsonColumn' => 'resumenVentas', 'required' => ['_fechaInicio', '_fechaFin', '_idPrd'], 'usesIdPrd' => true],
            'GET_RESUMEN_VENTA_CLIENTE' => ['procedure' => 'sp_resumenVentasCliente', 'jsonColumn' => 'resumenVentas', 'required' => ['_fechaInicio', '_fechaFin', '_idPrd'], 'usesIdPrd' => true],
            'GET_RESUMEN_MOVIMIENTOS_CUENTAS' => ['procedure' => 'sp_resumen_movimientos_cuentas', 'jsonColumn' => 'resumenVentas', 'required' => ['_fechaInicio', '_fechaFin', '_idPrd'], 'usesIdPrd' => true],
            'GET_RESUMEN_CUENTAS_POR_COBRAR' => ['procedure' => 'sp_resumen_cuentas_por_cobrar', 'jsonColumn' => 'resumenCreditoPorCobrar', 'required' => ['_fechaInicio', '_fechaFin'], 'usesIdPrd' => false],
            'GET_RESUMEN_CUENTAS_POR_PAGAR' => ['procedure' => 'sp_resumen_cuentas_por_pagar', 'jsonColumn' => 'resumenCreditoPorCobrar', 'required' => ['_fechaInicio', '_fechaFin'], 'usesIdPrd' => false],
            'GET_RESUMEN_CUENTAS_POR_PAGAR_POR_PROVEEDOR' => ['procedure' => 'sp_resumen_cuentas_por_pagar_proveedor', 'jsonColumn' => 'resumenCreditoPorCobrar', 'required' => ['_fechaInicio', '_fechaFin', '_proveedor'], 'usesIdPrd' => false],
            'GET_RESUMEN_CUENTAS_POR_COBRAR_POR_CLIENTE' => ['procedure' => 'sp_resumen_cuentas_por_cobrar_por_cliente', 'jsonColumn' => 'resumenCreditoPorCobrar', 'required' => ['_fechaInicio', '_fechaFin', '_cliente'], 'usesIdPrd' => false],
            'GET_RESUMEN_VENTAS' => ['procedure' => $this->hasSummaryHourRange() ? 'sp_resumenVentasHoras' : 'sp_resumenVentas', 'jsonColumn' => 'resumenVentas', 'required' => ['_fechaInicio', '_fechaFin'], 'usesIdPrd' => false],
            'GET_RESUMEN_DEVOLUCIONES' => ['procedure' => 'sp_resumenDevoluciones', 'jsonColumn' => 'resumenVentas', 'required' => ['_fechaInicio', '_fechaFin'], 'usesIdPrd' => false],
            default => throw new \RuntimeException("Acción de resumen no soportada: {$action}", 404),
        };
    }

    private function normalizeSummaryIdPrd(string $action, mixed $value): mixed
    {
        if ($action === 'GET_RESUMEN_VENTA_CLIENTE') {
            $orders = $this->repository()->findSalesDocumentOrdersByCustomerSearch((string) $value);
            if ($orders === []) {
                throw new \RuntimeException('No existe informacion para generar el reporte !!!', 404);
            }

            return $orders;
        }

        if ($action === 'GET_RESUMEN_MOVIMIENTOS_CUENTAS') {
            return is_array($value) ? array_values($value) : [(int) $value];
        }

        return $value;
    }

    private function normalizeLegacySummaryRows(array $rows, string $jsonColumn): array
    {
        if ($rows === []) {
            throw new \RuntimeException('Error ejecutando procedimiento : empty result', 500);
        }

        $decoded = [];
        foreach ($rows as $row) {
            if (!isset($row[$jsonColumn])) {
                continue;
            }

            $decoded = json_decode((string) $row[$jsonColumn], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new \RuntimeException('Error al decodificar JSON: ' . json_last_error_msg(), 500);
            }
            break;
        }

        if (!is_array($decoded)) {
            $decoded = [];
        }

        return [
            'data' => $decoded,
            'numdata' => $decoded === [] ? 0 : 1,
        ];
    }

    private function normalizeHour(string $value): string
    {
        $parts = explode(':', $value);
        $hour = str_pad((string) ((int) ($parts[0] ?? 0)), 2, '0', STR_PAD_LEFT);
        $minute = str_pad((string) ((int) ($parts[1] ?? 0)), 2, '0', STR_PAD_LEFT);

        return $hour . ':' . $minute . ':00';
    }

    private function buildLegacySummaryTraceId(int $userId): string
    {
        return (string) $userId . date('U');
    }

    private function normalizePurchaseRequestId(string $requestId): string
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

    private function hasSummaryHourRange(): bool
    {
        $payload = $this->request->all();

        return isset($payload['_horaInicio'], $payload['_horaFin'])
            && trim((string) $payload['_horaInicio']) !== ''
            && trim((string) $payload['_horaFin']) !== '';
    }
}
