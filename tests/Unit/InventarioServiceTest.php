<?php
/**
 * tests/Unit/InventarioServiceTest.php
 * 
 * Tests para validar:
 * 1. InventarioService existe
 * 2. Estructura de respuesta
 * 3. Error handling
 * 4. Tipos de datos
 * 5. Autenticación requerida
 */

require_once __DIR__ . '/../../vendor/autoload.php';

class InventarioServiceTest
{
    private int $passCount = 0;
    private int $failCount = 0;

    private function createMockAuthContext(?array $user): object
    {
        return new class($user) {
            private $userData;

            public function __construct($data)
            {
                $this->userData = $data;
            }

            public function user(): ?array
            {
                return $this->userData;
            }

            public function resolve($request, bool $useRequestInvoker = true, ?string $requiredResource = null): array
            {
                return $this->userData === null
                    ? ['success' => false]
                    : ['success' => true, 'compact_user' => [
                        'id' => $this->userData['ID'] ?? 1,
                        'nombre' => $this->userData['USUARIO'] ?? 'admin',
                        'permisos' => [['nombre_recurso' => 'Inventarios', 'direccion' => ['/home/admin/inventarios']]],
                    ]];
            }

            public function getUserWarehouseScopes(int $userId): array
            {
                return [
                    ['idEstablecimiento' => 1, 'idBodega' => 1],
                    ['idEstablecimiento' => 1, 'idBodega' => 2],
                ];
            }

            public function getUserSalesWarehouseScopes(int $userId): array
            {
                return [
                    ['idBodega' => 1],
                    ['idBodega' => 2],
                ];
            }
        };
    }

    private function createFakeRepository(): object
    {
        return new class extends \App\Modules\Inventario\Repositories\InventarioRepository {
            public array $savedPrechartRows = [];

            public function getCategories(): array
            {
                return [
                    ['obj' => json_encode(['id' => 10, 'nombre' => 'Lavado'])],
                    ['obj' => json_encode(['id' => 11, 'nombre' => 'Servicios'])],
                ];
            }

            public function getWarehouses(): array
            {
                return [
                    ['obj' => json_encode(['id' => 1, 'nombre' => 'Bodega principal'])],
                ];
            }

            public function getProductObjects(array $limit = []): array
            {
                return [
                    ['obj' => json_encode(['id' => '101', 'idCategoria' => 10, 'idMarca' => 20, 'nombre' => 'Shampoo', 'barcode' => '770101'])],
                    ['obj' => json_encode(['id' => '202', 'idCategoria' => 11, 'idMarca' => 21, 'nombre' => 'Lavado Full', 'barcode' => '770202'])],
                ];
            }

            public function getProductObjectsByName(string $searchText, array $limit = []): array
            {
                return [
                    ['id' => '101', 'idCategoria' => 10, 'idMarca' => 20, 'nombre' => 'Shampoo', 'barcode' => '770101'],
                ];
            }

            public function getProductsByCategory(int $categoryId, array $limit = []): array
            {
                return [[
                    'producto' => json_encode([['id' => '101', 'idCategoria' => 10, 'nombre' => 'Shampoo']]),
                    'img' => json_encode([]),
                    'precios' => json_encode([['id_producto' => '101', 'objeto' => [['precio_con_iva' => 12000]]]]),
                    'existencias' => json_encode([['id_producto' => '101', 'objeto' => [['cant_actual' => 9]]]]),
                ]];
            }

            public function getProductsByBrand(int $brandId, array $limit = []): array
            {
                return [[
                    'producto' => json_encode([['id' => '202', 'idMarca' => 21, 'nombre' => 'Lavado Full']]),
                    'img' => json_encode([]),
                    'precios' => json_encode([['id_producto' => '202', 'objeto' => [['precio_con_iva' => 25000]]]]),
                    'existencias' => json_encode([['id_producto' => '202', 'objeto' => [['cant_actual' => 99]]]]),
                ]];
            }

            public function getAllProductsLegacy(array $limit = []): array
            {
                return [[
                    'producto' => json_encode([['id' => '101', 'nombre' => 'Shampoo']]),
                    'img' => json_encode([]),
                    'precios' => json_encode([['id_producto' => '101', 'objeto' => [['precio_con_iva' => 12000]]]]),
                    'existencias' => json_encode([['id_producto' => '101', 'objeto' => [['cant_actual' => 9]]]]),
                ]];
            }

            public function getProductComplete(string $productId): array
            {
                if ($productId === '404') {
                    return [];
                }

                return [[
                    'producto' => json_encode(['id' => $productId, 'nombre' => 'Producto', 'tipo_producto' => 1]),
                    'precios' => json_encode([['precio_con_iva' => 12000]]),
                    'existencias' => json_encode([
                        ['cant_actual' => 9, 'id_bodega' => 1],
                        ['cant_actual' => 99, 'id_bodega' => 99],
                    ]),
                ]];
            }

            public function getDocumentWarehouse(int $documentOrder): ?array
            {
                return ['idBodegaStock' => 1];
            }

            public function getActiveDocumentByUser(int $userId): ?array
            {
                return ['orden' => 123, 'tipoDocumentoFinal' => 1, 'idBodegaStock' => 1];
            }

            public function getActiveBoxByUser(int $userId): ?array
            {
                return ['id' => 1, 'idBodegaStock' => 1, 'idBodegaVitual' => 2];
            }

            public function getProductExistence(string $productId, int $warehouseId): ?array
            {
                return ['nombreBodega' => 'Bodega principal', 'idProducto' => $productId, 'existencia' => 5, 'idBodega' => $warehouseId];
            }

            public function getWarehouseIdForDocumentLine(int $lineId): ?int
            {
                return 1;
            }

            public function getProductExistenceRow(string $productId, int $warehouseId): ?array
            {
                return ['id' => 77, 'id_producto' => $productId, 'id_bodega' => $warehouseId, 'cant_actual' => 5, 'ventas' => 0];
            }

            public function lockActiveWarehouse(int $warehouseId): bool
            {
                return in_array($warehouseId, [1, 2], true);
            }

            public function lockActiveProduct(string $productId): bool
            {
                return $productId !== '';
            }

            public function createProductExistence(string $productId, int $warehouseId): bool
            {
                return true;
            }

            public function getProductRowById(string $productId): ?array
            {
                return ['id' => $productId, 'nombre' => 'Producto legacy', 'idCategoria' => 10];
            }

            public function beginTransactionInternal(): bool
            {
                return true;
            }

            public function commitInternal(): bool
            {
                return true;
            }

            public function rollBackInternal(): bool
            {
                return true;
            }

            public function decreaseProductExistence(int $existenceId, float $quantity): bool
            {
                return true;
            }

            public function getDocumentLineByProduct(int $documentOrder, string $productId): ?array
            {
                return null;
            }

            public function insertLegacyStockMoveLine(array $line): bool
            {
                return true;
            }

            public function updateLegacyStockMoveLine(int $lineId, array $line): bool
            {
                return true;
            }

            public function getProductRowsByIdBarcodeOrExternal(string $value): array
            {
                return [['id' => '101', 'barcode' => '770101', 'nombre' => 'Shampoo']];
            }

            public function searchLegacyOdooProducts(
                string $searchText = '',
                bool $byBarcode = false,
                bool $byBrand = false,
                bool $byCategory = false,
                int $limit = 20,
                int $offset = 0
            ): array
            {
                return [[
                    'id' => '12596Q',
                    'precioVenta' => 12000,
                    'cod_prd_externo' => '12596Q',
                    'estado' => 1,
                    'barcode' => '12596Q',
                    'nombre' => 'Producto legado',
                    'idCategoria' => 10,
                    'idMarca' => 20,
                    'cant_actual' => 8,
                ]];
            }

            public function savePrechartRow(string $productId, int $userId, float $quantity, int $warehouseId): bool
            {
                $this->savedPrechartRows[] = compact('productId', 'userId', 'quantity', 'warehouseId');
                return true;
            }

            public function getPrechartRows(int $userId, int $warehouseId): array
            {
                return [['id' => 1, 'cod_producto' => '101', 'cantidad' => 2, 'bodega' => $warehouseId]];
            }

            public function clearPrechartRows(int $userId, int $warehouseId): bool
            {
                return true;
            }

            public function barcodeExists(string $barcode, ?string $excludeId = null): bool
            {
                return false;
            }

            public function categoryExists(int $categoryId): bool
            {
                return true;
            }

            public function generateProductIdByCategory(int $categoryId): array
            {
                return [['obj' => json_encode(['estado' => 'ok', 'idProducto' => '12596Q'])]];
            }

            public function insertProduct(array $product): bool
            {
                return true;
            }

            public function ensureProductImagesRow(string $productId, int $userId): bool
            {
                return true;
            }

            public function replaceProductPrices(string $productId, array $prices, int $userId): void
            {
            }

            public function externalCodeExists(string $code, ?string $excludeId = null): bool
            {
                return false;
            }

            public function updateProduct(array $product): bool
            {
                return true;
            }

            public function transferBetweenWarehouses(int $sourceWarehouseId, int $targetWarehouseId, float $quantity, int $userId): array
            {
                return [['obj' => json_encode(['estado' => 'ok'])]];
            }

            public function returnProductSaleLine(int $lineId): array
            {
                return [['_result' => 100, 'msg' => 'ok']];
            }
        };
    }

    public function run()
    {
        echo "\n========== INVENTARIO SERVICE TEST ==========\n\n";

        $this->testInventarioServiceExists();
        $this->testResponseStructureSuccess();
        $this->testResponseStructureError();
        $this->testLegacyStockMoveCompatibility();
        $this->testLegacyStockMoveDevolucionCompatibility();
        $this->testProductsFiltersAndCatalogs();
        $this->testProductDetailScopesExistences();
        $this->testPrechartAcceptsPhysicalZeroAndRejectsInvalidCounts();
        $this->testServiceRequiresAuthentication();

        $this->printSummary();

        exit($this->failCount === 0 ? 0 : 1);
    }

    private function testInventarioServiceExists(): void
    {
        echo "TEST 1: InventarioService exists and has methods... ";

        try {
            $service = \App\Modules\Inventario\Services\InventarioService::class;

            $methods = [
                'recordStockMove',
                'recordStockMoveDevolución',
                'transferBetweenWarehouses',
                'createWarehouseTransferDraft',
                'updateWarehouseTransferDraft',
                'dispatchWarehouseTransfer',
                'receiveWarehouseTransfer',
                'cancelWarehouseTransfer',
                'listWarehouseTransfers',
                'getWarehouseTransfer',
                'getCategories',
                'cancelPrechart',
                'savePrechart',
                'getWarehouses',
                'createDiscountActivity',
                'createProduct',
                'updateProduct',
                'getAllProducts',
                'getAllProductsOld',
                'getProductsByCategory',
                'getProductsByBrand',
                'getProductsByName',
                'getProductById',
                'getProductExistenceByDocument',
                'getProductByIdOrBarcode',
                'searchLegacyOdooProduct',
                'returnProductSale',
            ];

            foreach ($methods as $method) {
                if (!method_exists($service, $method)) {
                    throw new \Exception("Method $method not found");
                }
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testResponseStructureSuccess(): void
    {
        echo "TEST 2: Response has correct standard payload structure... ";

        try {
            $body = ['action' => 'STOCK_MOVE', 'id_documento' => 123];
            $request = new \App\Core\Http\Request('POST', [], $body, [], []);

            $mockAuthContext = $this->createMockAuthContext(['USUARIO' => 'admin']);

            $service = new \App\Modules\Inventario\Services\InventarioService($request, $mockAuthContext, $this->createFakeRepository());
            $result = $service->recordStockMove(123, 567, 10, 'salida');

            if (!is_array($result)) {
                throw new \Exception("recordStockMove did not return array");
            }

            if (!isset($result['movement']) || !is_array($result['movement'])) {
                throw new \Exception("Response missing movement");
            }

            if (($result['movement']['productId'] ?? null) !== 567) {
                throw new \Exception("Response missing productId");
            }

            if (!array_key_exists('message', $result)) {
                throw new \Exception("Response missing message");
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testResponseStructureError(): void
    {
        echo "TEST 3: Error response has correct structure... ";

        try {
            $body = [];
            $request = new \App\Core\Http\Request('POST', [], $body, [], []);

            $mockAuthContext = $this->createMockAuthContext(null);

            $service = new \App\Modules\Inventario\Services\InventarioService($request, $mockAuthContext, $this->createFakeRepository());

            try {
                $service->recordStockMove(0, 0, 0);
                throw new \Exception("Expected exception for unauthenticated user");
            } catch (\Exception $e) {
                if (strpos($e->getMessage(), 'Usuario no autenticado') === false) {
                    throw new \Exception("Wrong error message: {$e->getMessage()}");
                }
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testLegacyStockMoveCompatibility(): void
    {
        echo "TEST 4: Legacy STOCK_MOVE returns compatible payload... ";

        try {
            $request = new \App\Core\Http\Request('POST', [], [], [], []);
            $mockAuthContext = $this->createMockAuthContext(['USUARIO' => 'admin']);
            $service = new \App\Modules\Inventario\Services\InventarioService($request, $mockAuthContext, $this->createFakeRepository());

            $result = $service->recordLegacyStockMove([
                '_cod_prd' => '12596Q',
                '_cantidad' => 1,
                '_precio_brt_prd' => 12000,
                '_precio_siniva_prd' => 10084,
                '_precio_iva_prd' => 1916,
                '_descuento' => 0,
                '_iva_porc' => 19,
            ]);

            if (($result['error'] ?? '') !== 'ok') {
                throw new \Exception('Legacy stock move did not return ok');
            }

            if (($result['numdata'] ?? 0) !== 1) {
                throw new \Exception('Legacy stock move did not return numdata=1');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testLegacyStockMoveDevolucionCompatibility(): void
    {
        echo "TEST 5: Legacy STOCK_MOVE_DEVOLUCION returns compatible payload... ";

        try {
            $request = new \App\Core\Http\Request('POST', [], [], [], []);
            $mockAuthContext = $this->createMockAuthContext(['USUARIO' => 'admin']);
            $service = new \App\Modules\Inventario\Services\InventarioService($request, $mockAuthContext, $this->createFakeRepository());

            $result = $service->recordLegacyStockMoveDevolucion([
                '_cod_linea' => 321,
                '_cantidad' => 1,
            ]);

            if (($result['error'] ?? '') !== 'ok') {
                throw new \Exception('Legacy stock move devolucion did not return ok');
            }

            if (($result['numdata'] ?? 0) !== 1) {
                throw new \Exception('Legacy stock move devolucion did not return numdata=1');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testProductsFiltersAndCatalogs(): void
    {
        echo "TEST 4: inventario catalogs and filters return expected payloads... ";

        try {
            $body = [];
            $request = new \App\Core\Http\Request('POST', [], $body, [], []);

            $mockAuthContext = $this->createMockAuthContext(['USUARIO' => 'admin', 'ID' => 1]);

            $service = new \App\Modules\Inventario\Services\InventarioService($request, $mockAuthContext, $this->createFakeRepository());
            $catalogs = $service->getCategories();
            if (($catalogs['count'] ?? 0) <= 0) {
                throw new \Exception("Categories response is empty");
            }

            $productsByCategory = $service->getProductsByCategory(10, [0, 10]);
            if (($productsByCategory['count'] ?? 0) !== 1) {
                throw new \Exception("Expected one product in category 10");
            }

            $productsByBrand = $service->getProductsByBrand(21, [0, 10]);
            if (($productsByBrand['count'] ?? 0) !== 1) {
                throw new \Exception("Expected one product in brand 21");
            }

            $legacyProduct = $service->searchLegacyOdooProduct(['_data' => '12596Q', '_limit' => 1]);
            if (($legacyProduct['numdata'] ?? 0) !== 1 || ($legacyProduct['data'][0]['id'] ?? '') !== '12596Q') {
                throw new \Exception("Expected legacy-compatible Odoo product payload");
            }

            $productExistence = $service->getProductExistenceByDocument('101', 1);
            if (($productExistence['productExistence']['idProducto'] ?? null) !== '101') {
                throw new \Exception("Expected product existence payload");
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testProductDetailScopesExistences(): void
    {
        echo "TEST 8: Product detail hides existences outside user scope... ";

        try {
            $request = new \App\Core\Http\Request('POST', [], [], [], []);
            $service = new \App\Modules\Inventario\Services\InventarioService(
                $request,
                $this->createMockAuthContext(['ID' => 1]),
                $this->createFakeRepository()
            );
            $result = $service->getProductById('101');
            $existences = $result['product']['existencias'] ?? [];

            if (count($existences) !== 1 || (int) ($existences[0]['id_bodega'] ?? 0) !== 1) {
                throw new \Exception('Product detail exposed an unauthorized warehouse');
            }

            echo "✓ PASSED\n";
            $this->passCount++;
        } catch (\Exception $e) {
            echo "✗ FAILED: {$e->getMessage()}\n";
            $this->failCount++;
        }
    }

    private function testPrechartAcceptsPhysicalZeroAndRejectsInvalidCounts(): void
    {
        echo "TEST 9: prechart accepts zero physical counts and rejects invalid quantities... ";

        try {
            $repository = $this->createFakeRepository();
            $service = new \App\Modules\Inventario\Services\InventarioService(
                new \App\Core\Http\Request('POST', [], [], [], []),
                $this->createMockAuthContext(['ID' => 1]),
                $repository
            );
            $result = $service->savePrechart([], 0, [
                'cod_producto' => '101',
                'cantidad' => 0,
                'bodega' => ['id' => 1],
                'tipoInventario' => 1,
            ]);

            if (($result['count'] ?? 0) !== 1
                || count($repository->savedPrechartRows) !== 1
                || $repository->savedPrechartRows[0]['quantity'] !== 0.0) {
                throw new \Exception('Zero physical count was not persisted');
            }

            try {
                $service->savePrechart([], 0, [
                    'cod_producto' => '101',
                    'cantidad' => 0,
                    'bodega' => ['id' => 1],
                    'tipoInventario' => 2,
                ]);
                throw new \Exception('Zero incremental adjustment should be rejected');
            } catch (\Exception $exception) {
                if ($exception->getMessage() === 'Zero incremental adjustment should be rejected') {
                    throw $exception;
                }
                if ($exception->getMessage() !== 'Producto, bodega o cantidad invalida para el inventario') {
                    throw $exception;
                }
            }
            try {
                $service->savePrechart([], 0, [
                    'cod_producto' => '101',
                    'cantidad' => -1,
                    'bodega' => ['id' => 1],
                    'tipoInventario' => 1,
                ]);
                throw new \Exception('Negative physical count should be rejected');
            } catch (\Exception $exception) {
                if ($exception->getMessage() === 'Negative physical count should be rejected') {
                    throw $exception;
                }
                if ($exception->getMessage() !== 'Producto, bodega o cantidad invalida para el inventario') {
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

    private function testServiceRequiresAuthentication(): void
    {
        echo "TEST 5: All methods require authentication... ";

        try {
            $body = [];
            $request = new \App\Core\Http\Request('POST', [], $body, [], []);

            $mockAuthContext = $this->createMockAuthContext(null);

            $service = new \App\Modules\Inventario\Services\InventarioService($request, $mockAuthContext, $this->createFakeRepository());

            $methods = [
                ['recordStockMove', [0, 0, 0]],
                ['recordStockMoveDevolución', [0, 0, 0]],
                ['transferBetweenWarehouses', [1, 2, '101', 1]],
                ['createWarehouseTransferDraft', [[]]],
                ['updateWarehouseTransferDraft', [1, []]],
                ['dispatchWarehouseTransfer', [1]],
                ['receiveWarehouseTransfer', [1]],
                ['cancelWarehouseTransfer', [1]],
                ['listWarehouseTransfers', []],
                ['getWarehouseTransfer', [1]],
                ['getCategories', []],
                ['cancelPrechart', [0]],
                ['savePrechart', [[], 0]],
                ['getWarehouses', []],
                ['createDiscountActivity', [['nombre' => 'Promo']]],
                ['createProduct', [['nombre' => 'Producto']]],
                ['updateProduct', [['nombre' => 'Producto']]],
                ['getAllProducts', [[]]],
                ['getAllProductsOld', [[]]],
                ['getProductsByCategory', [10, []]],
                ['getProductsByBrand', [20, []]],
                ['getProductsByName', ['shampoo', []]],
                ['getProductById', ['101']],
                ['getProductExistenceByDocument', ['101', 1]],
                ['getProductByIdOrBarcode', ['770101']],
                ['searchLegacyOdooProduct', [['_data' => '12596Q']]],
                ['returnProductSale', [['idProducto' => 101]]],
            ];

            foreach ($methods as [$method, $args]) {
                try {
                    $service->$method(...$args);
                    throw new \Exception("$method did not throw exception for unauthenticated user");
                } catch (\Exception $e) {
                    if (strpos($e->getMessage(), 'Usuario no autenticado') === false) {
                        throw $e;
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

    private function printSummary(): void
    {
        $total = $this->passCount + $this->failCount;
        echo "\n========== RESULT ==========\n";
        echo "PASSED: {$this->passCount}/{$total}\n";
        echo "FAILED: {$this->failCount}/{$total}\n";
        echo "===========================\n\n";
    }
}

$test = new InventarioServiceTest();
$test->run();
