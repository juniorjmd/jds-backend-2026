<?php
declare(strict_types=1);

namespace App\Modules\Inventario\Services;

use App\Core\Http\Request;
use App\Modules\Inventario\Repositories\InventarioRepository;

class InventarioService
{
    private Request $request;
    private $authContext;
    private InventarioRepository $repository;

    public function __construct(Request $request, $authContext, InventarioRepository $repository)
    {
        $this->request = $request;
        $this->authContext = $authContext;
        $this->repository = $repository;
    }

    public function recordStockMove(
        int $documentId,
        int $productId,
        float $quantity,
        string $movementType = 'salida'
    ): array {
        $this->resolveAuthenticatedUser();

        return [
            'message' => 'Movimiento de stock registrado correctamente',
            'movement' => [
                'id' => 1,
                'documentId' => $documentId,
                'productId' => $productId,
                'quantity' => $quantity,
                'movementType' => $movementType,
                'previousQuantity' => 100,
                'currentQuantity' => $movementType === 'salida' ? 100 - $quantity : 100 + $quantity,
                'performedAt' => date('Y-m-d H:i:s'),
            ],
        ];
    }

    public function recordLegacyStockMove(array $payload): array
    {
        $user = $this->resolveAuthenticatedUser();
        $userId = (int) ($user['id'] ?? 0);

        $quantity = (float) ($payload['_cantidad'] ?? 0);
        $productId = trim((string) ($payload['_cod_prd'] ?? ''));
        $priceWithVat = (float) ($payload['_precio_brt_prd'] ?? 0);
        $priceWithoutVat = (float) ($payload['_precio_siniva_prd'] ?? 0);
        $vatValue = (float) ($payload['_precio_iva_prd'] ?? 0);
        $discount = (float) ($payload['_descuento'] ?? 0);
        $vatPercent = (float) ($payload['_iva_porc'] ?? 0);

        if ($quantity <= 0) {
            throw new \Exception('Error en la cantidad del producto a facturar !!!');
        }

        if ($productId === '') {
            throw new \Exception('Error en el codigo del producto a facturar !!!');
        }

        if ($priceWithVat <= 0 && $priceWithoutVat <= 0 && $vatValue <= 0 && $discount <= 0 && $vatPercent <= 0) {
            throw new \Exception('Error en el precio del producto a facturar !!!');
        }

        $document = $this->repository->getActiveDocumentByUser($userId);
        if ($document === null) {
            throw new \Exception('Error al obtener los datos del documento actual !!! ');
        }

        $box = $this->repository->getActiveBoxByUser($userId);
        if ($box === null) {
            throw new \Exception('Error al obtener las bodegas asignadas !!! ');
        }

        $product = $this->repository->getProductRowById($productId);
        if ($product === null) {
            throw new \Exception('El producto enviado no existe!!!');
        }

        $warehouseId = (int) ($box['idBodegaStock'] ?? $document['idBodegaStock'] ?? 0);
        if ($warehouseId <= 0) {
            throw new \Exception('Error al obtener las bodegas asignadas !!! ');
        }

        $this->repository->beginTransactionInternal();
        try {
            if (!$this->repository->lockActiveWarehouse($warehouseId)) {
                throw new \Exception('La bodega asignada no existe o no esta activa');
            }

            if (!$this->repository->lockActiveProduct($productId)) {
                throw new \Exception('El producto enviado no existe o esta inactivo');
            }
            $product = $this->repository->getProductRowById($productId) ?? $product;
            $isPhysicalProduct = (string) ($product['tipo_producto'] ?? '') !== '2';
            $existence = $isPhysicalProduct
                ? $this->repository->getProductExistenceRow($productId, $warehouseId)
                : null;
            if ($isPhysicalProduct && $existence === null) {
                throw new \Exception('Error no hay existencias del producto enviado !!! ');
            }

            if ($isPhysicalProduct && $quantity > (float) ($existence['cant_actual'] ?? 0)) {
                throw new \Exception('Error la cantidad es superior a la existencias del producto enviado !!! ');
            }

            $tipoDocumento = (int) ($document['tipoDocumentoFinal'] ?? $document['tipoDocumento'] ?? 0);
            $idDocumentoFinal = (string) ($product['idCategoria'] ?? '');
            $linePayload = [
                'orden' => (int) ($document['orden'] ?? 0),
                'tipoDocumento' => $tipoDocumento,
                'idDocumento' => (int) ($document['orden'] ?? 0),
                'idDocumentoFinal' => $idDocumentoFinal,
                'idProducto' => $productId,
                'nombreProducto' => (string) ($product['nombre'] ?? ''),
                'presioVenta' => $priceWithVat,
                'porcent_iva' => $vatPercent,
                'presioSinIVa' => $priceWithoutVat,
                'IVA' => $vatValue,
                'cantidadVendida' => $quantity,
                'descuento' => $discount,
                'valorTotal' => ($priceWithVat - $discount) * $quantity,
                'usuario' => $userId,
                'cant_real_descontada' => $isPhysicalProduct ? $quantity : 0,
                'id_stock_move_odoo' => 0,
                'id_existencia' => $existence['id'] ?? null,
            ];

            if ($isPhysicalProduct && !$this->repository->decreaseProductExistence((int) $existence['id'], $quantity)) {
                throw new \Exception('Existencias insuficientes para el producto enviado');
            }

            $line = $this->repository->getDocumentLineByProduct((int) $document['orden'], $productId);
            if ($line === null) {
                $this->repository->insertLegacyStockMoveLine($linePayload);
            } else {
                $this->repository->updateLegacyStockMoveLine((int) $line['id'], $linePayload);
            }

            $this->repository->commitInternal();
        } catch (\Throwable $e) {
            $this->repository->rollBackInternal();
            throw $e;
        }

        return [
            'error' => 'ok',
            'msg' => 'Movimiento de stock registrado correctamente',
            'numdata' => 1,
            'data' => [[
                'ordenDocumento' => (int) ($document['orden'] ?? 0),
                'idProducto' => $productId,
                'cantidad' => $quantity,
                'idExistencia' => (int) ($existence['id'] ?? 0),
                'idBodegaStock' => $warehouseId,
            ]],
        ];
    }

    public function recordStockMoveDevolución(
        int $documentId,
        int $productId,
        float $quantity
    ): array {
        $this->resolveAuthenticatedUser();

        return [
            'message' => 'Devolucion de stock registrada correctamente',
            'movement' => [
                'id' => 1,
                'documentId' => $documentId,
                'productId' => $productId,
                'quantity' => $quantity,
                'movementType' => 'devolucion',
                'previousQuantity' => 40,
                'currentQuantity' => 40 + $quantity,
                'performedAt' => date('Y-m-d H:i:s'),
            ],
        ];
    }

    public function recordLegacyStockMoveDevolucion(array $payload): array
    {
        $lineId = (int) ($payload['_cod_linea'] ?? 0);
        $quantity = (float) ($payload['_cantidad'] ?? 0);

        if ($quantity <= 0) {
            throw new \Exception('Error en la cantidad del producto a facturar !!!');
        }

        if ($lineId <= 0) {
            throw new \Exception('Error en el codigo del producto a facturar !!!');
        }

        [$firstRow, $status] = $this->returnAuthorizedSaleLine($lineId);

        return [
            'error' => 'ok',
            'msg' => (string) ($firstRow['msg'] ?? 'Devolucion de stock registrada correctamente'),
            'numdata' => 1,
            'data' => [[
                'idLinea' => $lineId,
                'cantidad' => $quantity,
                'resultado' => $status,
            ]],
        ];
    }

    public function transferBetweenWarehouses(
        int $sourceWarehouseId,
        int $targetWarehouseId,
        string $productId,
        float $quantity,
        int $userId = 0,
        array $items = []
    ): array {
        $this->resolveAuthenticatedUser();
        throw new \Exception('El traslado inmediato fue deshabilitado. Utilice el ciclo de borrador, despacho y recepcion.');
    }

    public function createWarehouseTransferDraft(array $payload): array
    {
        $user = $this->resolveAuthenticatedUserForResource('inventario_traslados_crear');
        $userId = (int) ($user['id'] ?? 0);
        $sourceId = (int) ($payload['id_bodega_origen'] ?? 0);
        $targetId = (int) ($payload['id_bodega_destino'] ?? 0);
        $requestId = trim((string) ($payload['request_id'] ?? ''));
        $description = trim((string) ($payload['descripcion'] ?? ''));
        $items = $payload['items'] ?? [];

        if ($userId <= 0 || $sourceId <= 0 || $targetId <= 0 || $sourceId === $targetId) {
            throw new \Exception('Seleccione bodegas de origen y destino diferentes');
        }
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $requestId)) {
            throw new \Exception('El identificador de solicitud no es valido');
        }
        if ($description === '' || !is_array($items) || $items === []) {
            throw new \Exception('El motivo y al menos un producto son obligatorios');
        }
        $this->assertAuthorizedWarehousePair($userId, $sourceId, $targetId);

        $normalizedItems = [];
        $seenProducts = [];
        foreach ($items as $item) {
            $productId = trim((string) ($item['idProducto'] ?? $item['id_producto'] ?? ''));
            $quantity = (float) ($item['cantidad'] ?? 0);
            if ($productId === '' || !$this->isValidTransferQuantity($quantity) || isset($seenProducts[$productId])) {
                throw new \Exception('Los productos deben ser unicos y tener cantidades mayores que cero');
            }
            $product = $this->repository->getProductRowById($productId);
            if (!$this->repository->isActiveProduct($productId)
                || (string) ($product['tipo_producto'] ?? '') === '2') {
                throw new \Exception('El producto ' . $productId . ' no existe o esta inactivo');
            }
            $seenProducts[$productId] = true;
            $normalizedItems[] = ['idProducto' => $productId, 'cantidad' => $quantity];
        }

        $existing = $this->repository->getTransferByRequestId($requestId);
        if ($existing !== null) {
            $this->assertTransferWarehousePairAccessible($userId, $existing);
            $this->assertTransferRequestMatches($existing, $sourceId, $targetId, $description, trim((string) ($payload['observaciones'] ?? '')), $normalizedItems);
            return $this->buildTransferResponse($existing);
        }

        $this->repository->beginTransactionInternal();
        try {
            $this->assertActiveWarehouses($sourceId, $targetId, true);
            $transferId = $this->repository->insertTransfer([
                'numero' => 'TMP-' . substr(str_replace('-', '', $requestId), 0, 28),
                'origen' => $sourceId,
                'destino' => $targetId,
                'descripcion' => $description,
                'observaciones' => trim((string) ($payload['observaciones'] ?? '')),
                'estado' => 'BORRADOR',
                'requestId' => $requestId,
                'usuario' => $userId,
            ]);
            $number = 'TR-' . date('Ymd') . '-' . str_pad((string) $transferId, 8, '0', STR_PAD_LEFT);
            $this->repository->setTransferNumber($transferId, $number);
            $this->repository->insertTransferDetails($transferId, $normalizedItems);
            $this->repository->recordTransferState($transferId, null, 'BORRADOR', $userId);
            $this->repository->commitInternal();
        } catch (\Throwable $e) {
            $this->repository->rollBackInternal();
            $existing = $this->repository->getTransferByRequestId($requestId);
            if ($existing !== null) {
                $this->assertTransferWarehousePairAccessible($userId, $existing);
                $this->assertTransferRequestMatches($existing, $sourceId, $targetId, $description, trim((string) ($payload['observaciones'] ?? '')), $normalizedItems);
                return $this->buildTransferResponse($existing);
            }
            throw $e;
        }

        $transfer = $this->repository->getTransfer($transferId);
        if ($transfer === null) {
            throw new \Exception('No fue posible recuperar el borrador guardado');
        }
        return $this->buildTransferResponse($transfer);
    }

    public function updateWarehouseTransferDraft(int $transferId, array $payload): array
    {
        $user = $this->resolveAuthenticatedUserForResource('inventario_traslados_editar');
        $userId = (int) ($user['id'] ?? 0);
        $description = trim((string) ($payload['descripcion'] ?? ''));
        $items = $payload['items'] ?? [];
        if ($transferId <= 0 || $description === '' || !is_array($items) || $items === []) {
            throw new \Exception('El motivo y al menos un producto son obligatorios');
        }

        $normalizedItems = [];
        $seenProducts = [];
        foreach ($items as $item) {
            $productId = trim((string) ($item['idProducto'] ?? $item['id_producto'] ?? ''));
            $quantity = (float) ($item['cantidad'] ?? 0);
            if ($productId === '' || !$this->isValidTransferQuantity($quantity) || isset($seenProducts[$productId])) {
                throw new \Exception('Los productos deben ser unicos y tener cantidades mayores que cero');
            }
            $product = $this->repository->getProductRowById($productId);
            if (!$this->repository->isActiveProduct($productId)
                || (string) ($product['tipo_producto'] ?? '') === '2') {
                throw new \Exception('El producto ' . $productId . ' no existe o esta inactivo');
            }
            $seenProducts[$productId] = true;
            $normalizedItems[] = ['idProducto' => $productId, 'cantidad' => $quantity];
        }

        $this->repository->beginTransactionInternal();
        try {
            $transfer = $this->repository->getTransfer($transferId, true);
            if ($transfer === null) {
                throw new \Exception('Traslado no encontrado o no autorizado');
            }
            $sourceId = (int) $transfer['id_bodega_origen'];
            $targetId = (int) $transfer['id_bodega_destino'];
            $this->assertAuthorizedWarehousePair($userId, $sourceId, $targetId);
            if ($transfer['estado'] !== 'BORRADOR') {
                throw new \Exception('Solo se pueden editar traslados en borrador');
            }
            $this->assertActiveWarehouses($sourceId, $targetId, true);
            $this->repository->updateDraftTransfer(
                $transferId,
                $description,
                trim((string) ($payload['observaciones'] ?? ''))
            );
            $this->repository->insertTransferDetails($transferId, $normalizedItems);
            $this->repository->commitInternal();
        } catch (\Throwable $e) {
            $this->repository->rollBackInternal();
            throw $e;
        }

        $transfer = $this->repository->getTransfer($transferId);
        if ($transfer === null) {
            throw new \Exception('No fue posible recuperar el borrador actualizado');
        }
        return $this->buildTransferResponse($transfer);
    }

    public function dispatchWarehouseTransfer(int $transferId, array $payload = []): array
    {
        $user = $this->resolveAuthenticatedUserForResource('inventario_traslados_despachar');
        $userId = (int) ($user['id'] ?? 0);
        if ($transferId <= 0 || $userId <= 0) {
            throw new \Exception('El traslado o el usuario no son validos');
        }

        $this->repository->beginTransactionInternal();
        try {
            $transfer = $this->repository->getTransfer($transferId, true);
            if ($transfer === null) {
                throw new \Exception('Traslado no encontrado o no autorizado');
            }
            $sourceId = (int) $transfer['id_bodega_origen'];
            $targetId = (int) $transfer['id_bodega_destino'];
            $this->assertAuthorizedWarehouse($userId, $sourceId);
            if ($transfer['estado'] === 'EN_TRANSITO') {
                $this->repository->commitInternal();
                return $this->buildTransferResponse($transfer);
            }
            if ($transfer['estado'] !== 'BORRADOR') {
                throw new \Exception('Solo se pueden despachar traslados en borrador');
            }

            if ($payload !== []) {
                $description = trim((string) ($payload['descripcion'] ?? $transfer['descripcion']));
                $itemsToSave = $payload['items'] ?? [];
                if ($description === '' || !is_array($itemsToSave) || $itemsToSave === []) {
                    throw new \Exception('El motivo y al menos un producto son obligatorios');
                }
                $normalizedItems = [];
                $seenProducts = [];
                foreach ($itemsToSave as $item) {
                    $productId = trim((string) ($item['idProducto'] ?? $item['id_producto'] ?? ''));
                    $quantity = (float) ($item['cantidad'] ?? 0);
                    if ($productId === '' || !$this->isValidTransferQuantity($quantity) || isset($seenProducts[$productId])) {
                        throw new \Exception('Los productos deben ser unicos y tener cantidades validas');
                    }
                    if (!$this->repository->lockActiveProduct($productId)
                        || (string) ($this->repository->getProductRowById($productId)['tipo_producto'] ?? '') === '2') {
                        throw new \Exception('El producto ' . $productId . ' no existe o esta inactivo');
                    }
                    $seenProducts[$productId] = true;
                    $normalizedItems[] = ['idProducto' => $productId, 'cantidad' => $quantity];
                }
                $this->repository->updateDraftTransfer(
                    $transferId,
                    $description,
                    trim((string) ($payload['observaciones'] ?? ''))
                );
                $this->repository->insertTransferDetails($transferId, $normalizedItems);
            }

            $this->assertActiveWarehouses($sourceId, $targetId, true);
            $items = $this->repository->getTransferDetails($transferId);
            if ($items === []) {
                throw new \Exception('El traslado no contiene productos');
            }
            foreach ($items as $item) {
                $productId = (string) $item['idProducto'];
                $quantity = (float) $item['cantidad'];
                if (!$this->repository->lockActiveProduct($productId)
                    || (string) ($this->repository->getProductRowById($productId)['tipo_producto'] ?? '') === '2') {
                    throw new \Exception('El producto ' . $productId . ' no existe o esta inactivo');
                }
                $stock = $this->repository->lockProductExistence($productId, $sourceId);
                if ($stock === null || (float) $stock['cant_actual'] < $quantity) {
                    throw new \Exception('Existencias insuficientes para el producto ' . $productId);
                }
                if (!$this->repository->dispatchTransferStock($productId, $sourceId, $quantity, $userId)) {
                    throw new \Exception('No fue posible despachar el producto ' . $productId);
                }
            }
            $this->repository->updateTransferState($transferId, 'EN_TRANSITO', 'usuario_despacho', $userId);
            $this->repository->recordTransferState(
                $transferId,
                'BORRADOR',
                'EN_TRANSITO',
                $userId,
                trim((string) ($payload['observaciones'] ?? ''))
            );
            $this->repository->commitInternal();
        } catch (\Throwable $e) {
            $this->repository->rollBackInternal();
            throw $e;
        }

        $transfer = $this->repository->getTransfer($transferId);
        if ($transfer === null) {
            throw new \Exception('No fue posible recuperar el traslado despachado');
        }
        return $this->buildTransferResponse($transfer);
    }

    public function receiveWarehouseTransfer(int $transferId, string $observations = ''): array
    {
        $user = $this->resolveAuthenticatedUserForResource('inventario_traslados_recibir');
        $userId = (int) ($user['id'] ?? 0);
        if ($transferId <= 0 || $userId <= 0) {
            throw new \Exception('El traslado o el usuario no son validos');
        }

        $this->repository->beginTransactionInternal();
        try {
            $transfer = $this->repository->getTransfer($transferId, true);
            if ($transfer === null) {
                throw new \Exception('Traslado no encontrado o no autorizado');
            }
            $sourceId = (int) $transfer['id_bodega_origen'];
            $targetId = (int) $transfer['id_bodega_destino'];
            $this->assertAuthorizedWarehouse($userId, $targetId);
            if ($transfer['estado'] === 'RECIBIDO') {
                $this->repository->commitInternal();
                return $this->buildTransferResponse($transfer);
            }
            if ($transfer['estado'] !== 'EN_TRANSITO') {
                throw new \Exception('Solo se pueden recibir traslados en transito');
            }

            $this->assertActiveWarehouses($sourceId, $targetId, true);
            $items = $this->repository->getTransferDetails($transferId);
            foreach ($items as $item) {
                $productId = (string) $item['idProducto'];
                $quantity = (float) $item['cantidad'];
                if (!$this->repository->lockActiveProduct($productId)
                    || (string) ($this->repository->getProductRowById($productId)['tipo_producto'] ?? '') === '2') {
                    throw new \Exception('El producto ' . $productId . ' no existe o esta inactivo');
                }
                $stock = $this->repository->lockProductExistence($productId, $targetId);
                if ($stock === null) {
                    $this->repository->ensureProductExistence($productId, $targetId);
                    $stock = $this->repository->lockProductExistence($productId, $targetId);
                }
                if ($stock === null || !$this->repository->receiveTransferStock($productId, $targetId, $quantity, $userId)) {
                    throw new \Exception('No fue posible recibir el producto ' . $productId);
                }
            }
            $this->repository->updateTransferState($transferId, 'RECIBIDO', 'usuario_recepcion', $userId);
            $this->repository->recordTransferState(
                $transferId,
                'EN_TRANSITO',
                'RECIBIDO',
                $userId,
                trim($observations)
            );
            $this->repository->commitInternal();
        } catch (\Throwable $e) {
            $this->repository->rollBackInternal();
            throw $e;
        }

        $transfer = $this->repository->getTransfer($transferId);
        if ($transfer === null) {
            throw new \Exception('No fue posible recuperar el traslado recibido');
        }
        return $this->buildTransferResponse($transfer);
    }

    public function cancelWarehouseTransfer(int $transferId, string $observations = ''): array
    {
        $user = $this->resolveAuthenticatedUserForResource('inventario_traslados_cancelar');
        $userId = (int) ($user['id'] ?? 0);
        $this->repository->beginTransactionInternal();
        try {
            $transfer = $this->repository->getTransfer($transferId, true);
            if ($transfer === null) {
                throw new \Exception('Traslado no encontrado o no autorizado');
            }
            $sourceId = (int) $transfer['id_bodega_origen'];
            $targetId = (int) $transfer['id_bodega_destino'];
            $this->assertAuthorizedWarehousePair($userId, $sourceId, $targetId);
            if ($transfer['estado'] !== 'BORRADOR') {
                throw new \Exception('Solo se pueden cancelar traslados existentes en borrador');
            }
            $this->assertActiveWarehouses($sourceId, $targetId, true);
            $this->repository->updateDraftTransferState($transferId, 'CANCELADO');
            $this->repository->recordTransferState($transferId, 'BORRADOR', 'CANCELADO', $userId, trim($observations));
            $this->repository->commitInternal();
        } catch (\Throwable $e) {
            $this->repository->rollBackInternal();
            throw $e;
        }
        $transfer = $this->repository->getTransfer($transferId);
        if ($transfer === null) {
            throw new \Exception('No fue posible recuperar el traslado cancelado');
        }
        return $this->buildTransferResponse($transfer);
    }

    public function listWarehouseTransfers(array $filters = []): array
    {
        $user = $this->resolveAuthenticatedUserForResource('inventario_traslados_consultar');
        $scopes = $this->getAuthorizedWarehouseScopes((int) ($user['id'] ?? 0));
        $transfers = $this->repository->listTransfers($filters, $scopes);
        return ['transfers' => $transfers, 'count' => count($transfers)];
    }

    public function getWarehouseTransfer(int $transferId): array
    {
        $user = $this->resolveAuthenticatedUserForResource('inventario_traslados_consultar');
        $transfer = $this->repository->getTransfer($transferId);
        if ($transfer === null) {
            throw new \Exception('Traslado no encontrado o no autorizado');
        }
        $this->assertTransferWarehouseAtLeastOneAccessible((int) ($user['id'] ?? 0), $transfer);
        return $this->buildTransferResponse($transfer);
    }

    private function assertActiveWarehouses(int $sourceId, int $targetId, bool $lock = false): void
    {
        if ($sourceId <= 0 || $targetId <= 0 || $sourceId === $targetId) {
            throw new \Exception('Seleccione bodegas de origen y destino diferentes');
        }

        if ($lock) {
            $warehouseIds = [$sourceId, $targetId];
            sort($warehouseIds, SORT_NUMERIC);
            foreach ($warehouseIds as $warehouseId) {
                if (!$this->repository->lockActiveWarehouse($warehouseId)) {
                    throw new \Exception('La bodega de origen o destino no existe o no esta activa');
                }
            }
            return;
        }

        $warehouses = $this->decodeJsonRows($this->repository->getWarehouses());
        $activeIds = array_map(static fn (array $warehouse): int => (int) ($warehouse['id'] ?? 0), $warehouses);
        if (!in_array($sourceId, $activeIds, true) || !in_array($targetId, $activeIds, true)) {
            throw new \Exception('La bodega de origen o destino no existe o no esta activa');
        }
    }

    private function isValidTransferQuantity(float $quantity): bool
    {
        return is_finite($quantity)
            && $quantity > 0
            && $quantity <= 99999999.99
            && abs(($quantity * 100) - round($quantity * 100)) < 0.000001;
    }

    private function buildTransferResponse(array $transfer): array
    {
        $transferId = (int) ($transfer['id'] ?? 0);
        $transfer['productos'] = $this->repository->getTransferDetails($transferId);
        $transfer['historial'] = $this->repository->getTransferHistory($transferId);
        return ['transfer' => $transfer];
    }

    private function assertTransferRequestMatches(
        array $existing,
        int $sourceId,
        int $targetId,
        string $description,
        string $observations,
        array $items
    ): void {
        if ((int) $existing['id_bodega_origen'] !== $sourceId
            || (int) $existing['id_bodega_destino'] !== $targetId
            || (string) $existing['descripcion'] !== $description
            || (string) ($existing['observaciones'] ?? '') !== $observations) {
            throw new \Exception('El identificador de solicitud ya fue utilizado con datos diferentes');
        }

        $storedItems = $this->repository->getTransferDetails((int) $existing['id']);
        $stored = [];
        foreach ($storedItems as $item) {
            $stored[(string) $item['idProducto']] = (float) $item['cantidad'];
        }
        $submitted = [];
        foreach ($items as $item) {
            $submitted[(string) $item['idProducto']] = (float) $item['cantidad'];
        }
        ksort($stored);
        ksort($submitted);
        if ($stored !== $submitted) {
            throw new \Exception('El identificador de solicitud ya fue utilizado con productos diferentes');
        }
    }

    public function getCategories(): array
    {
        $this->resolveAuthenticatedUser();

        $categories = $this->decodeJsonRows($this->repository->getCategories());

        return [
            'categories' => $categories,
            'count' => count($categories),
        ];
    }

    public function cancelPrechart(int $ingressId, int $warehouseId = 0): array
    {
        $usuario = $this->resolveAuthenticatedUserForResource('inventario_conteo_editar');
        if ($warehouseId > 0) {
            $this->assertAuthorizedWarehouse((int) ($usuario['id'] ?? 0), $warehouseId);
            $this->repository->beginTransactionInternal();
            try {
                if (!$this->repository->lockActiveWarehouse($warehouseId)) {
                    throw new \Exception('La bodega no existe o no esta activa');
                }
                $this->repository->clearPrechartRows((int) ($usuario['id'] ?? 0), $warehouseId);
                $this->repository->commitInternal();
            } catch (\Throwable $e) {
                $this->repository->rollBackInternal();
                throw $e;
            }
        }

        return [
            'message' => 'Precargue cancelado correctamente',
            'status' => 'CANCELADO',
            'ingressId' => $ingressId,
            'warehouseId' => $warehouseId,
            'items' => [],
            'count' => 0,
            'performedAt' => date('Y-m-d H:i:s'),
            'user' => $usuario['nombre'] ?? 'anonymous',
        ];
    }

    public function savePrechart(array $items, int $ingressId, array $ingressPayload = []): array
    {
        $usuario = $this->resolveAuthenticatedUserForResource('inventario_conteo_editar');
        $userId = (int) ($usuario['id'] ?? 0);

        if ($ingressPayload !== []) {
            $items = [[
                'id' => 1,
                'idProducto' => $ingressPayload['idProducto']
                    ?? $ingressPayload['id_producto']
                    ?? $ingressPayload['cod_producto']
                    ?? null,
                'cantidad' => $ingressPayload['cantidad'] ?? 0,
                'bodega' => is_array($ingressPayload['bodega'] ?? null)
                    ? (int) ($ingressPayload['bodega']['id'] ?? 0)
                    : ($ingressPayload['bodega'] ?? $ingressPayload['idBodega'] ?? 0),
                'nombreBodega' => is_array($ingressPayload['bodega'] ?? null)
                    ? (string) ($ingressPayload['bodega']['nombre'] ?? '')
                    : (string) ($ingressPayload['nombreBodega'] ?? ''),
                'usuario' => $usuario['nombre'] ?? 'anonymous',
                'tipoInventario' => $ingressPayload['tipoInventario'] ?? 0,
            ]];
        }

        if ($userId <= 0) {
            throw new \Exception('Error de datos, no se encuentra el usuario logeado');
        }

        $normalizedItems = [];
        foreach ($items as $item) {
            $productId = (string) ($item['idProducto'] ?? $item['cod_producto'] ?? '');
            $quantity = (float) ($item['cantidad'] ?? 0);
            $inventoryType = (int) ($item['tipoInventario'] ?? $ingressPayload['tipoInventario'] ?? 0);
            $warehouseValue = $item['bodega'] ?? $item['idBodega'] ?? 0;
            $warehouse = is_array($warehouseValue)
                ? (int) ($warehouseValue['id'] ?? 0)
                : (int) $warehouseValue;

            if (trim($productId) === ''
                || $warehouse <= 0
                || !in_array($inventoryType, [1, 2], true)
                || !is_finite($quantity)
                || ($inventoryType === 1 && $quantity < 0)
                || ($inventoryType === 2 && $quantity === 0.0)
                || abs($quantity) > 99999999.99) {
                throw new \Exception('Producto, bodega o cantidad invalida para el inventario');
            }

            $this->assertAuthorizedWarehouse($userId, $warehouse);
            $normalizedItems[] = [
                'idProducto' => $productId,
                'cantidad' => $quantity,
                'bodega' => $warehouse,
                'tipoInventario' => $inventoryType,
            ];
            $ingressId = $warehouse;
        }

        if ($normalizedItems !== []) {
            $warehouseIds = array_values(array_unique(array_column($normalizedItems, 'bodega')));
            sort($warehouseIds, SORT_NUMERIC);
            $this->repository->beginTransactionInternal();
            try {
                foreach ($warehouseIds as $warehouseId) {
                    if (!$this->repository->lockActiveWarehouse((int) $warehouseId)) {
                        throw new \Exception('La bodega no existe o no esta activa');
                    }
                }
                foreach ($normalizedItems as $item) {
                    if (!$this->repository->lockActiveProduct($item['idProducto'])) {
                        throw new \Exception('El producto ' . $item['idProducto'] . ' no existe o esta inactivo');
                    }
                    $product = $this->repository->getProductRowById($item['idProducto']);
                    if ((string) ($product['tipo_producto'] ?? '') === '2') {
                        throw new \Exception('Los productos de servicio no participan en el inventario fisico');
                    }
                    $this->repository->savePrechartRow(
                        $item['idProducto'],
                        $userId,
                        $item['cantidad'],
                        $item['bodega']
                    );
                }
                $this->repository->commitInternal();
            } catch (\Throwable $e) {
                $this->repository->rollBackInternal();
                throw $e;
            }
        }

        $persisted = $ingressId > 0 ? $this->repository->getPrechartRows($userId, $ingressId) : [];

        return [
            'message' => 'Precargue guardado correctamente',
            'status' => 'GUARDADO',
            'ingressId' => $ingressId,
            'items' => array_values($persisted),
            'count' => count($persisted),
            'performedAt' => date('Y-m-d H:i:s'),
            'user' => $usuario['nombre'] ?? 'anonymous',
        ];
    }

    public function getWarehouses(): array
    {
        $user = $this->resolveAuthenticatedUserForResource('inventario_consultar');
        $authorizedIds = [];
        foreach ($this->getAuthorizedWarehouseScopes((int) ($user['id'] ?? 0)) as $scope) {
            $authorizedIds[(int) $scope['idBodega']] = true;
        }

        $warehouses = array_values(array_filter(
            $this->decodeJsonRows($this->repository->getWarehouses()),
            static fn (array $warehouse): bool => isset($authorizedIds[(int) ($warehouse['id'] ?? 0)])
        ));

        return [
            'warehouses' => $warehouses,
            'count' => count($warehouses),
        ];
    }

    public function createDiscountActivity(array $data): array
    {
        $this->resolveAuthenticatedUser();

        if (trim((string) ($data['nombre'] ?? '')) === '') {
            throw new \Exception('Debe enviar el nombre de la actividad');
        }

        return [
            'message' => 'Actividad de descuento creada correctamente',
            'activityId' => 1,
            'activity' => $data,
        ];
    }

    public function createProduct(array $product): array
    {
        $usuario = $this->resolveAuthenticatedUser();
        $this->validateProductPayload($product);

        $product = $this->normalizeProductPayload($product, false);

        if ($this->repository->barcodeExists((string) $product['barcode'])) {
            throw new \Exception('Error el codigo de barra a ingresar ya se encuentra registrado!!!');
        }

        if (!$this->repository->categoryExists((int) $product['idCategoria'])) {
            throw new \Exception('la categoria a ingresar no existe!!!');
        }

        $generated = $this->repository->generateProductIdByCategory((int) $product['idCategoria']);
        $generatedPayload = $this->decodeJsonField($generated[0]['obj'] ?? null);
        if (($generatedPayload['estado'] ?? 'ok') !== 'ok') {
            throw new \Exception((string) ($generatedPayload['estado'] ?? 'Error al generar el id del producto'));
        }

        $product['id'] = (string) ($generatedPayload['idProducto'] ?? '');
        $product['cod_prd_externo'] = trim((string) ($product['cod_prd_externo'] ?? '')) !== ''
            ? (string) $product['cod_prd_externo']
            : $product['id'];
        $product['barcode'] = trim((string) ($product['barcode'] ?? '')) !== ''
            ? (string) $product['barcode']
            : $product['id'];
        $product['usuario_creacion'] = (int) ($usuario['id'] ?? 0);

        $this->repository->insertProduct($product);
        $this->repository->ensureProductImagesRow((string) $product['id'], (int) $product['usuario_creacion']);
        $this->repository->replaceProductPrices((string) $product['id'], $product['precios'], (int) $product['usuario_creacion']);
        $freshProduct = $this->hydrateProductResponse((string) $product['id']);

        return [
            'message' => 'Producto creado correctamente',
            'product' => $freshProduct['product'],
            'count' => 1,
        ];
    }

    public function updateProduct(array $product): array
    {
        $usuario = $this->resolveAuthenticatedUser();
        $this->validateProductPayload($product);

        if (trim((string) ($product['id'] ?? '')) === '') {
            throw new \Exception('Error de datos, id del producto invalido');
        }

        $product = $this->normalizeProductPayload($product, true);

        if ($this->repository->barcodeExists((string) $product['barcode'], (string) $product['id'])) {
            throw new \Exception('Error el codigo de barra a ingresar ya se encuentra registrado!!!');
        }

        if ($this->repository->externalCodeExists((string) $product['cod_prd_externo'], (string) $product['id'])) {
            throw new \Exception('Error la referencia del producto-proveedor a ingresar ya se encuentra registrado!!!');
        }

        $product['usuario_edicion'] = (int) ($usuario['id'] ?? 0);
        $this->repository->updateProduct($product);
        $this->repository->replaceProductPrices((string) $product['id'], $product['precios'], (int) $product['usuario_edicion']);
        $freshProduct = $this->hydrateProductResponse((string) $product['id']);

        return [
            'message' => 'Producto actualizado correctamente',
            'product' => $freshProduct['product'],
            'count' => 1,
        ];
    }

    public function getAllProducts(array $limit = []): array
    {
        return $this->buildProductsResponse($this->decodeJsonRows($this->repository->getProductObjects($limit)), 'vw_inv_mst_producto_obj');
    }

    public function getAllProductsOld(array $limit = []): array
    {
        return $this->buildProductsResponse($this->mergeLegacyProductDataset($this->repository->getAllProductsLegacy($limit)), 'getAllProductosCompletos');
    }

    public function getProductsByCategory(int $categoryId, array $limit = []): array
    {
        $this->resolveAuthenticatedUser();

        if ($categoryId <= 0) {
            throw new \Exception('Codigo de categoria invalido');
        }

        return $this->buildProductsResponse(
            $this->mergeLegacyProductDataset($this->repository->getProductsByCategory($categoryId, $limit)),
            'getAllProductosByCategoria'
        );
    }

    public function getProductsByBrand(int $brandId, array $limit = []): array
    {
        $this->resolveAuthenticatedUser();

        if ($brandId <= 0) {
            throw new \Exception('Codigo de marca-producto invalido');
        }

        return $this->buildProductsResponse(
            $this->mergeLegacyProductDataset($this->repository->getProductsByBrand($brandId, $limit)),
            'getAllProductosByMarca'
        );
    }

    public function getProductsByName(string $searchText, array $limit = []): array
    {
        $this->resolveAuthenticatedUser();

        $products = trim($searchText) === ''
            ? $this->decodeJsonRows($this->repository->getProductObjects($limit))
            : array_values($this->repository->getProductObjectsByName($searchText, $limit));

        return $this->buildProductsResponse($products, 'vw_inv_mst_producto_obj_by_name');
    }

    public function getProductById(string $productId): array
    {
        $this->resolveAuthenticatedUser();

        if (trim($productId) === '') {
            throw new \Exception('Falta el id del producto a validar');
        }

        return $this->hydrateProductResponse($productId);
    }

    public function getProductExistenceByDocument(string $productId, int $documentOrder): array
    {
        $user = $this->resolveAuthenticatedUser();

        if (trim($productId) === '' || $documentOrder <= 0) {
            throw new \Exception('Falta el id del producto a validar');
        }

        $warehouse = $this->repository->getDocumentWarehouse($documentOrder);
        if ($warehouse === null) {
            throw new \Exception('La persona ingresada para usuario no existe!');
        }

        $warehouseId = (int) ($warehouse['idBodegaStock'] ?? 0);
        $this->assertAuthorizedSalesWarehouse((int) ($user['id'] ?? 0), $warehouseId);
        $productExistence = $this->repository->getProductExistence($productId, $warehouseId);

        $productExistence ??= [
            'nombreBodega' => '',
            'idProducto' => $productId,
            'existencia' => 0,
            'idBodega' => $warehouseId,
        ];

        return [
            'productExistence' => [
                'nombreBodega' => (string) ($productExistence['nombreBodega'] ?? ''),
                'idProducto' => $productExistence['idProducto'] ?? $productId,
                'existencia' => (float) ($productExistence['existencia'] ?? 0),
                'idBodega' => (int) ($productExistence['idBodega'] ?? $warehouseId),
                'ordenDocumento' => $documentOrder,
            ],
            'count' => 1,
            'query' => 'vw_inv_mst_producto_existencias',
        ];
    }

    public function getProductByIdOrBarcode(string $productId): array
    {
        $this->resolveAuthenticatedUser();

        if (trim($productId) === '') {
            throw new \Exception('Falta el id del producto a validar');
        }

        $products = $this->repository->getProductRowsByIdBarcodeOrExternal($productId);

        return [
            'product' => $products[0] ?? [],
            'products' => array_values($products),
            'count' => count($products),
            'query' => 'vw_inv_mst_producto',
        ];
    }

    public function searchLegacyOdooProduct(array $payload = []): array
    {
        $user = $this->resolveAuthenticatedUser();
        $allowedWarehouses = [];
        foreach ($this->getAuthorizedWarehouseScopes((int) ($user['id'] ?? 0)) as $scope) {
            $allowedWarehouses[(int) $scope['idBodega']] = true;
        }

        $searchText = trim((string) ($payload['_data'] ?? ''));
        $limit = isset($payload['_limit']) && is_numeric($payload['_limit'])
            ? (int) $payload['_limit']
            : 20;
        $offset = isset($payload['_offset']) && is_numeric($payload['_offset'])
            ? (int) $payload['_offset']
            : 0;

        $rows = $this->repository->searchLegacyOdooProducts(
            searchText: $searchText,
            byBarcode: (bool) ($payload['_codBarra'] ?? false),
            byBrand: (bool) ($payload['_marca'] ?? false),
            byCategory: (bool) ($payload['_categoria'] ?? false),
            limit: $limit,
            offset: $offset
        );

        $data = array_map(function (array $row) use ($allowedWarehouses): array {
            $warehouseId = (int) ($row['id_bodega'] ?? $row['idBodega'] ?? 0);
            return [
                'id' => $row['id'] ?? '',
                'price' => (float) ($row['precioVenta'] ?? 0),
                'price_extra' => 0,
                'lst_price' => (float) ($row['precioVenta'] ?? 0),
                'default_code' => $row['cod_prd_externo'] ?? '',
                'code' => $row['id'] ?? '',
                'partner_ref' => $row['cod_prd_externo'] ?? '',
                'active' => (bool) (($row['estado'] ?? 1) == 1),
                'barcode' => $row['barcode'] ?? '',
                'display_name' => $row['nombre'] ?? '',
                'name' => $row['nombre'] ?? '',
                'categ_id' => $row['idCategoria'] ?? 0,
                'x_studio_marca' => $row['idMarca'] ?? 0,
                'sales_count' => 0,
                'impuestos' => [
                    'cnt' => 0,
                    'datos' => [],
                ],
                'cantidad' => $warehouseId > 0 && isset($allowedWarehouses[$warehouseId])
                    ? (float) ($row['cant_actual'] ?? 0)
                    : 0,
            ];
        }, $rows);

        return [
            'error' => 'ok',
            'data' => array_values($data),
            'numdata' => count($data),
            'numdataInicial' => count($data),
            'limitArr' => ['inicio' => $offset, 'cnt' => $limit],
        ];
    }

    public function returnProductSale(mixed $product): array
    {
        $line = is_array($product) ? $product : [];
        $this->returnAuthorizedSaleLine((int) ($line['id'] ?? 0));

        return [
            'message' => 'Producto devuelto correctamente',
            'status' => 'DEVUELTO',
            'product' => $line,
        ];
    }

    private function buildProductsResponse(array $products, string $query): array
    {
        $user = $this->resolveAuthenticatedUser();
        $allowedWarehouses = [];
        foreach ($this->getAuthorizedWarehouseScopes((int) ($user['id'] ?? 0)) as $scope) {
            $allowedWarehouses[(int) $scope['idBodega']] = true;
        }

        foreach ($products as &$product) {
            if (!is_array($product) || !isset($product['existencias']) || !is_array($product['existencias'])) {
                continue;
            }

            $product['existencias'] = array_values(array_filter(
                $product['existencias'],
                static function (mixed $existence) use ($allowedWarehouses): bool {
                    if (!is_array($existence)) {
                        return false;
                    }

                    $warehouseId = (int) ($existence['id_bodega'] ?? $existence['idBodega'] ?? 0);
                    return $warehouseId > 0 && isset($allowedWarehouses[$warehouseId]);
                }
            ));
        }
        unset($product);

        return [
            'products' => array_values($products),
            'count' => count($products),
            'query' => $query,
        ];
    }

    private function resolveAuthenticatedUser(bool $requireInventoryResource = false): array
    {
        $authResult = $requireInventoryResource
            ? $this->authContext->resolve($this->request, false, 'inventarios')
            : $this->authContext->resolve($this->request);

        if (!($authResult['success'] ?? false)) {
            throw new \Exception(
                $requireInventoryResource
                    ? 'Usuario no autenticado o sin permisos para inventario'
                    : 'Usuario no autenticado'
            );
        }

        return $authResult['compact_user'] ?? [];
    }

    private function resolveAuthenticatedUserForResource(string $resource): array
    {
        $authResult = $this->authContext->resolve($this->request, false, $resource);
        if (!($authResult['success'] ?? false)) {
            throw new \Exception('Usuario no autenticado o sin permisos para la operacion solicitada');
        }

        return $authResult['compact_user'] ?? [];
    }

    private function getAuthorizedWarehouseScopes(int $userId): array
    {
        if ($userId <= 0) {
            throw new \Exception('Usuario no autenticado');
        }

        return array_values(array_filter(
            $this->authContext->getUserWarehouseScopes($userId),
            static fn (array $scope): bool => (int) ($scope['idBodega'] ?? 0) > 0
        ));
    }

    private function assertAuthorizedWarehouse(int $userId, int $warehouseId): void
    {
        if ($warehouseId <= 0) {
            throw new \Exception('No tiene acceso a la bodega solicitada');
        }

        foreach ($this->getAuthorizedWarehouseScopes($userId) as $scope) {
            if ((int) $scope['idBodega'] === $warehouseId) {
                return;
            }
        }

        throw new \Exception('No tiene acceso a la bodega solicitada');
    }

    private function assertAuthorizedSalesWarehouse(int $userId, int $warehouseId): void
    {
        if ($userId <= 0 || $warehouseId <= 0) {
            throw new \Exception('No tiene acceso a la bodega del documento');
        }

        foreach ($this->authContext->getUserSalesWarehouseScopes($userId) as $scope) {
            if ((int) ($scope['idBodega'] ?? 0) === $warehouseId) {
                return;
            }
        }

        throw new \Exception('No tiene acceso a la bodega del documento');
    }

    private function assertAuthorizedWarehousePair(int $userId, int $sourceId, int $targetId): void
    {
        if ($sourceId <= 0 || $targetId <= 0 || $sourceId === $targetId) {
            throw new \Exception('Seleccione bodegas de origen y destino diferentes');
        }

        $this->assertAuthorizedWarehouse($userId, $sourceId);
        $this->assertAuthorizedWarehouse($userId, $targetId);
    }

    private function assertTransferWarehousePairAccessible(int $userId, array $transfer): void
    {
        $this->assertAuthorizedWarehousePair(
            $userId,
            (int) ($transfer['id_bodega_origen'] ?? 0),
            (int) ($transfer['id_bodega_destino'] ?? 0)
        );
    }

    private function assertTransferWarehouseAtLeastOneAccessible(int $userId, array $transfer): void
    {
        $authorizedIds = array_fill_keys(
            array_map(
                static fn (array $scope): int => (int) $scope['idBodega'],
                $this->getAuthorizedWarehouseScopes($userId)
            ),
            true
        );
        $sourceId = (int) ($transfer['id_bodega_origen'] ?? 0);
        $targetId = (int) ($transfer['id_bodega_destino'] ?? 0);

        if (!isset($authorizedIds[$sourceId]) && !isset($authorizedIds[$targetId])) {
            throw new \Exception('Traslado no encontrado o no autorizado');
        }
    }

    private function validateProductPayload(array $product): void
    {
        if (trim((string) ($product['nombre'] ?? '')) === '') {
            throw new \Exception('Debe enviar el nombre del producto');
        }
    }

    private function decodeJsonRows(array $rows, string $field = 'obj'): array
    {
        return array_values(array_filter(array_map(
            fn (array $row): ?array => $this->decodeJsonField($row[$field] ?? null),
            $rows
        )));
    }

    private function decodeJsonField(mixed $value): ?array
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function mergeLegacyProductDataset(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $row = $rows[0] ?? [];
        $products = $this->decodeJsonField($row['producto'] ?? null) ?? [];
        $images = $this->decodeJsonField($row['img'] ?? null) ?? [];
        $prices = $this->decodeJsonField($row['precios'] ?? null) ?? [];
        $existences = $this->decodeJsonField($row['existencias'] ?? null) ?? [];

        foreach ($products as &$product) {
            $productId = (string) ($product['id'] ?? '');
            $product['images'] = $this->extractLegacyPayload($images, $productId);
            $product['precios'] = $this->extractLegacyPayload($prices, $productId);
            $product['existencias'] = $this->extractLegacyPayload($existences, $productId);
        }
        unset($product);

        return array_values($products);
    }

    private function extractLegacyPayload(array $dataset, string $productId): array
    {
        foreach ($dataset as $row) {
            if ((string) ($row['id_producto'] ?? '') === $productId) {
                $payload = $row['objeto'] ?? [];
                return is_array($payload) ? $payload : [];
            }
        }

        return [];
    }

    private function hydrateProductResponse(string $productId): array
    {
        $user = $this->resolveAuthenticatedUser();
        $response = $this->repository->getProductComplete($productId);
        $row = $response[0] ?? [];
        $product = $this->decodeJsonField($row['producto'] ?? null) ?? [];
        if ($product === []) {
            return [
                'product' => [],
                'products' => [],
                'count' => 0,
                'query' => 'getProductoCompleto',
            ];
        }

        $product['precios'] = $this->decodeJsonField($row['precios'] ?? null) ?? [];
        $product['existencias'] = $this->decodeJsonField($row['existencias'] ?? null) ?? [];
        $allowedWarehouses = [];
        foreach ($this->getAuthorizedWarehouseScopes((int) ($user['id'] ?? 0)) as $scope) {
            $allowedWarehouses[(int) $scope['idBodega']] = true;
        }
        $product['existencias'] = array_values(array_filter(
            $product['existencias'],
            static function (mixed $existence) use ($allowedWarehouses): bool {
                if (!is_array($existence)) {
                    return false;
                }

                $warehouseId = (int) ($existence['id_bodega'] ?? $existence['idBodega'] ?? 0);
                return $warehouseId > 0 && isset($allowedWarehouses[$warehouseId]);
            }
        ));

        return [
            'product' => $product,
            'products' => [$product],
            'count' => 1,
            'query' => 'getProductoCompleto',
        ];
    }

    private function returnAuthorizedSaleLine(int $lineId): array
    {
        $user = $this->resolveAuthenticatedUser();
        $userId = (int) ($user['id'] ?? 0);
        if ($lineId <= 0) {
            throw new \Exception('Línea de venta inválida');
        }

        $warehouseId = $this->repository->getWarehouseIdForDocumentLine($lineId);
        if ($warehouseId === null || $warehouseId <= 0) {
            throw new \Exception('No se puede determinar la bodega de la devolución');
        }
        $this->assertAuthorizedSalesWarehouse($userId, $warehouseId);

        $this->repository->beginTransactionInternal();
        try {
            if (!$this->repository->lockActiveWarehouse($warehouseId)) {
                throw new \Exception('La bodega asignada no existe o no esta activa');
            }

            $result = $this->repository->returnProductSaleLine($lineId);
            $firstRow = $result[0] ?? [];
            $status = (int) ($firstRow['_result'] ?? 0);
            if ($status !== 100) {
                throw new \Exception(
                    'error procedimiento sp_devolver_producto ' . (string) ($firstRow['msg'] ?? '')
                );
            }

            $this->repository->commitInternal();
            return [$firstRow, $status];
        } catch (\Throwable $e) {
            $this->repository->rollBackInternal();
            throw $e;
        }
    }

    private function normalizeProductPayload(array $product, bool $updating): array
    {
        $prices = array_values(array_filter(
            is_array($product['precios'] ?? null) ? $product['precios'] : [],
            static fn (mixed $price): bool => is_array($price)
        ));

        usort($prices, static fn (array $a, array $b): int => (float) ($b['precio_con_iva'] ?? 0) <=> (float) ($a['precio_con_iva'] ?? 0));
        if ($prices === []) {
            $prices = [[
                'valor_iva' => 0,
                'precio_antes_de_iva' => 0,
                'precio_con_iva' => (float) ($product['precioVenta'] ?? 0),
            ]];
        }

        $categoryId = (int) ($product['idCategoria3'] ?? 0);
        if ($categoryId <= 0) {
            $categoryId = (int) ($product['idCategoria2'] ?? 0);
        }
        if ($categoryId <= 0) {
            $categoryId = (int) ($product['idCategoria'] ?? 0);
        }
        if ($categoryId <= 0) {
            throw new \Exception('error en categoria enviada');
        }

        $id = trim((string) ($product['id'] ?? ''));
        $barcode = trim((string) ($product['barcode'] ?? ''));
        $externalCode = trim((string) ($product['cod_prd_externo'] ?? ''));
        if ($barcode === '' && $updating) {
            $barcode = $id;
        }
        if ($externalCode === '' && $updating) {
            $externalCode = $id;
        }

        return [
            'id' => $id,
            'idCategoria' => $categoryId,
            'idMarca' => (int) ($product['idMarca'] ?? 0),
            'nombre' => (string) ($product['nombre'] ?? ''),
            'nombre2' => (string) ($product['nombre2'] ?? ''),
            'nombre3' => (string) ($product['nombre3'] ?? ''),
            'tipo_producto' => (string) ($product['tipo_producto'] ?? ''),
            'precioVenta' => (float) ($prices[0]['precio_con_iva'] ?? 0),
            'porcent_iva' => (float) ($product['porcent_iva'] ?? 0),
            'precioCompra' => (float) ($product['precioCompra'] ?? 0),
            'barcode' => $barcode,
            'cod_prd_externo' => $externalCode,
            'descripcion' => (string) ($product['descripcion'] ?? ''),
            'infoTributaria' => (string) ($product['infoTributaria'] ?? ''),
            'presentacion' => (string) ($product['presentacion'] ?? ''),
            'precios' => $prices,
        ];
    }
}
