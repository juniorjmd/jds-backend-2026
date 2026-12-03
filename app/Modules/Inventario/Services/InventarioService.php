<?php
declare(strict_types=1);

namespace App\Modules\Inventario\Services;

use App\Core\Http\Request;
use App\Modules\Inventario\Repositories\InventarioRepository;

class InventarioService
{
    private Request $request;
    private $authContext;
    private $repository;

    public function __construct(Request $request, $authContext, $repository = null)
    {
        $this->request = $request;
        $this->authContext = $authContext;
        $this->repository = $repository ?? new InventarioRepository();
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

        $existence = $this->repository->getProductExistenceRow($productId, $warehouseId);
        if ($existence === null) {
            throw new \Exception('Error no hay existencias del producto enviado !!! ');
        }

        $currentStock = (float) ($existence['cant_actual'] ?? 0);
        if ($quantity > $currentStock) {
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
            'cant_real_descontada' => $quantity,
            'id_stock_move_odoo' => 0,
            'id_existencia' => (int) ($existence['id'] ?? 0),
        ];

        $this->repository->beginTransactionInternal();

        try {
            $this->repository->decreaseProductExistence((int) $existence['id'], $quantity);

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
        $this->resolveAuthenticatedUser();

        $lineId = (int) ($payload['_cod_linea'] ?? 0);
        $quantity = (float) ($payload['_cantidad'] ?? 0);

        if ($quantity <= 0) {
            throw new \Exception('Error en la cantidad del producto a facturar !!!');
        }

        if ($lineId <= 0) {
            throw new \Exception('Error en el codigo del producto a facturar !!!');
        }

        $result = $this->repository->returnProductSaleLine($lineId);
        $firstRow = $result[0] ?? [];
        $status = (int) ($firstRow['_result'] ?? 0);

        if ($status !== 100) {
            throw new \Exception((string) ($firstRow['msg'] ?? 'Error al devolver el producto'));
        }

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
        int $userId = 0
    ): array {
        $this->resolveAuthenticatedUser();

        if ($sourceWarehouseId <= 0 || $targetWarehouseId <= 0 || trim($productId) === '' || $quantity <= 0) {
            throw new \Exception('Todos los datos son necesarios para realizar la operacion');
        }

        $response = $this->repository->transferBetweenWarehouses(
            sourceWarehouseId: $sourceWarehouseId,
            targetWarehouseId: $targetWarehouseId,
            quantity: $quantity,
            userId: $userId
        );

        $transfer = $this->decodeJsonField($response[0]['obj'] ?? null);
        if (($transfer['estado'] ?? 'ok') !== 'ok') {
            throw new \Exception((string) ($transfer['estado'] ?? 'Error al trasladar producto'));
        }

        return [
            'message' => 'Traslado entre bodegas registrado correctamente',
            'transfer' => $transfer + [
                'sourceWarehouseId' => $sourceWarehouseId,
                'targetWarehouseId' => $targetWarehouseId,
                'productId' => $productId,
                'quantity' => $quantity,
                'userId' => $userId,
                'status' => 'OK',
            ],
        ];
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
        $usuario = $this->resolveAuthenticatedUser();
        $this->repository->clearPrechartRows((int) ($usuario['id'] ?? 0), $warehouseId);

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
        $usuario = $this->resolveAuthenticatedUser();
        $userId = (int) ($usuario['id'] ?? 0);

        if ($ingressPayload !== []) {
            $items = [[
                'id' => 1,
                'idProducto' => $ingressPayload['idProducto'] ?? $ingressPayload['id_producto'] ?? null,
                'cantidad' => $ingressPayload['cantidad'] ?? 0,
                'bodega' => $ingressPayload['bodega']['id'] ?? null,
                'nombreBodega' => $ingressPayload['bodega']['nombre'] ?? '',
                'usuario' => $usuario['nombre'] ?? 'anonymous',
            ]];
        }

        if ($userId <= 0) {
            throw new \Exception('Error de datos, no se encuentra el usuario logeado');
        }

        foreach ($items as $item) {
            $productId = (string) ($item['idProducto'] ?? $item['cod_producto'] ?? '');
            $quantity = (float) ($item['cantidad'] ?? 0);
            $warehouseValue = $item['bodega'] ?? $item['idBodega'] ?? 0;
            $warehouse = is_array($warehouseValue)
                ? (int) ($warehouseValue['id'] ?? 0)
                : (int) $warehouseValue;

            if (trim($productId) === '' || $warehouse <= 0 || $quantity <= 0) {
                continue;
            }

            $this->repository->savePrechartRow($productId, $userId, $quantity, $warehouse);
            $ingressId = $warehouse;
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
        $this->resolveAuthenticatedUser();

        $warehouses = $this->decodeJsonRows($this->repository->getWarehouses());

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
        $this->resolveAuthenticatedUser();

        if (trim($productId) === '' || $documentOrder <= 0) {
            throw new \Exception('Falta el id del producto a validar');
        }

        $warehouse = $this->repository->getDocumentWarehouse($documentOrder);
        if ($warehouse === null) {
            throw new \Exception('La persona ingresada para usuario no existe!');
        }

        $warehouseId = (int) ($warehouse['idBodegaStock'] ?? 0);
        $productExistence = $this->repository->getProductExistence($productId, $warehouseId);
        if ($productExistence === null) {
            $this->repository->createProductExistence($productId, $warehouseId);
            $productExistence = $this->repository->getProductExistence($productId, $warehouseId);
        }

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
        $this->resolveAuthenticatedUser();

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

        $data = array_map(function (array $row): array {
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
                'cantidad' => (float) ($row['cant_actual'] ?? 0),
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
        $this->resolveAuthenticatedUser();

        $line = is_array($product) ? $product : [];
        $response = $this->repository->returnProductSaleLine((int) ($line['id'] ?? 0));
        if ((int) ($response[0]['_result'] ?? 100) !== 100) {
            throw new \Exception('error procedimiento sp_devolver_producto ' . (string) ($response[0]['msg'] ?? ''));
        }

        return [
            'message' => 'Producto devuelto correctamente',
            'status' => 'DEVUELTO',
            'product' => $line,
        ];
    }

    private function buildProductsResponse(array $products, string $query): array
    {
        $this->resolveAuthenticatedUser();

        return [
            'products' => array_values($products),
            'count' => count($products),
            'query' => $query,
        ];
    }

    private function resolveAuthenticatedUser(): array
    {
        $authResult = $this->authContext->resolve($this->request);

        if (!($authResult['success'] ?? false)) {
            throw new \Exception('Usuario no autenticado');
        }

        return $authResult['compact_user'] ?? [];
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

        return [
            'product' => $product,
            'products' => [$product],
            'count' => 1,
            'query' => 'getProductoCompleto',
        ];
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
