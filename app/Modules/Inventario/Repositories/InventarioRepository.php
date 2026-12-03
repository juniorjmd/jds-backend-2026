<?php
declare(strict_types=1);

namespace App\Modules\Inventario\Repositories;

use App\Core\Database\BaseRepository;

class InventarioRepository extends BaseRepository
{
    public function beginTransactionInternal(): bool
    {
        return parent::beginTransaction();
    }

    public function commitInternal(): bool
    {
        return parent::commit();
    }

    public function rollBackInternal(): bool
    {
        return parent::rollBack();
    }

    public function getCategories(): array
    {
        return $this->fetchAll('SELECT obj FROM vw_inv_categorias ORDER BY id ASC');
    }

    public function getWarehouses(): array
    {
        return $this->fetchAll('SELECT obj FROM vw_inv_bodegas WHERE estado = 1 ORDER BY id ASC');
    }

    public function getProductObjects(array $limit = []): array
    {
        return $this->fetchAll(
            $this->buildProductObjectQuery('', $limit),
            []
        );
    }

    public function getProductObjectsByName(string $searchText, array $limit = []): array
    {
        $normalized = $this->normalizeLimit($limit);
        $sql = sprintf(
            'SELECT * FROM vw_inv_mst_producto
             WHERE nombre LIKE :searchNombre
                OR nombre2 LIKE :searchNombre2
                OR nombre3 LIKE :searchNombre3
                OR barcode LIKE :searchBarcode
                OR cod_prd_externo LIKE :searchExterno
             ORDER BY id ASC
             LIMIT %d, %d',
            $normalized['inicio'],
            $normalized['cnt']
        );

        $search = '%' . trim($searchText) . '%';

        return $this->fetchAll($sql, [
            'searchNombre' => $search,
            'searchNombre2' => $search,
            'searchNombre3' => $search,
            'searchBarcode' => $search,
            'searchExterno' => $search,
        ]);
    }

    public function getProductsByCategory(int $categoryId, array $limit = []): array
    {
        return $this->callProcedure('CALL getAllProductosByCategoria(:categoria, :inicio, :cnt)', [
            'categoria' => $categoryId,
            'inicio' => $this->normalizeLimit($limit)['inicio'],
            'cnt' => $this->normalizeLimit($limit)['cnt'],
        ]);
    }

    public function getProductsByBrand(int $brandId, array $limit = []): array
    {
        return $this->callProcedure('CALL getAllProductosByMarca(:marca, :inicio, :cnt)', [
            'marca' => $brandId,
            'inicio' => $this->normalizeLimit($limit)['inicio'],
            'cnt' => $this->normalizeLimit($limit)['cnt'],
        ]);
    }

    public function getAllProductsLegacy(array $limit = []): array
    {
        $normalized = $this->normalizeLimit($limit);

        return $this->callProcedure('CALL getAllProductosCompletos(:inicio, :cnt)', [
            'inicio' => $normalized['inicio'],
            'cnt' => $normalized['cnt'],
        ]);
    }

    public function getProductComplete(string $productId): array
    {
        return $this->callProcedure('CALL getProductoCompleto(:producto)', [
            'producto' => trim($productId),
        ]);
    }

    public function getProductRowsByIdBarcodeOrExternal(string $value): array
    {
        return $this->fetchAll(
            'SELECT * FROM vw_inv_mst_producto
             WHERE id = :idValue OR barcode = :barcodeValue OR cod_prd_externo = :externalValue
             ORDER BY id ASC',
            [
                'idValue' => trim($value),
                'barcodeValue' => trim($value),
                'externalValue' => trim($value),
            ]
        );
    }

    public function searchLegacyOdooProducts(
        string $searchText = '',
        bool $byBarcode = false,
        bool $byBrand = false,
        bool $byCategory = false,
        int $limit = 20,
        int $offset = 0
    ): array {
        $limit = max(1, min($limit, 200));
        $offset = max(0, $offset);

        $sql = 'SELECT *
                FROM vw_inv_mst_producto
                WHERE estado = 1';
        $params = [];

        if ($searchText !== '') {
            if ($byBarcode) {
                $sql .= ' AND barcode = :barcode';
                $params['barcode'] = $searchText;
            } elseif ($byBrand) {
                $sql .= ' AND idMarca = :brand';
                $params['brand'] = (int) $searchText;
            } elseif ($byCategory) {
                $sql .= ' AND idCategoria = :category';
                $params['category'] = (int) $searchText;
            } else {
                $sql .= ' AND (
                    id = :exactId
                    OR barcode = :exactBarcode
                    OR cod_prd_externo = :exactExternal
                    OR nombre LIKE :likeSearch1
                    OR nombre2 LIKE :likeSearch2
                    OR nombre3 LIKE :likeSearch3
                )';
                $params['exactId'] = $searchText;
                $params['exactBarcode'] = $searchText;
                $params['exactExternal'] = $searchText;
                $params['likeSearch1'] = '%' . $searchText . '%';
                $params['likeSearch2'] = '%' . $searchText . '%';
                $params['likeSearch3'] = '%' . $searchText . '%';
            }
        }

        $sql .= sprintf(' ORDER BY id ASC LIMIT %d, %d', $offset, $limit);

        return $this->fetchAll($sql, $params);
    }

    public function getDocumentWarehouse(int $documentOrder): ?array
    {
        return $this->fetchOne(
            'SELECT idBodegaStock FROM vw_documentos WHERE orden = :documento LIMIT 1',
            ['documento' => $documentOrder]
        );
    }

    public function getActiveDocumentByUser(int $userId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM vw_documentos WHERE estado = 1 AND usuario = :usuario ORDER BY orden DESC LIMIT 1',
            ['usuario' => $userId]
        );
    }

    public function getActiveBoxByUser(int $userId): ?array
    {
        return $this->fetchOne(
            "SELECT * FROM vw_cajas WHERE estadoCaja = '1' AND usuarioEstadoCaja = :usuario LIMIT 1",
            ['usuario' => $userId]
        );
    }

    public function getProductExistence(string $productId, int $warehouseId): ?array
    {
        return $this->fetchOne(
            'SELECT nombreBodega, id_producto AS idProducto, cant_actual AS existencia, id_bodega AS idBodega
             FROM vw_inv_mst_producto_existencias
             WHERE id_bodega = :bodega AND id_producto = :producto
             LIMIT 1',
            [
                'bodega' => $warehouseId,
                'producto' => trim($productId),
            ]
        );
    }

    public function getProductExistenceRow(string $productId, int $warehouseId): ?array
    {
        return $this->fetchOne(
            'SELECT id, id_producto, id_bodega, cant_actual, ventas
             FROM inv_mst_producto_existencias
             WHERE id_producto = :producto AND id_bodega = :bodega
             LIMIT 1',
            [
                'producto' => trim($productId),
                'bodega' => $warehouseId,
            ]
        );
    }

    public function createProductExistence(string $productId, int $warehouseId): bool
    {
        return $this->execute(
            'INSERT INTO inv_mst_producto_existencias (
                id_producto, id_bodega, cant_inicial, cant_actual, ult_mov
             ) VALUES (
                :producto, :bodega, 0, 0, :movimiento
             )',
            [
                'producto' => trim($productId),
                'bodega' => $warehouseId,
                'movimiento' => 'Creacion de existencia',
            ]
        );
    }

    public function decreaseProductExistence(int $existenceId, float $quantity): bool
    {
        return $this->execute(
            'UPDATE inv_mst_producto_existencias
             SET cant_actual = (cant_actual - :cantidad),
                 ventas = (ventas + :cantidad)
             WHERE id = :existencia',
            [
                'cantidad' => $quantity,
                'existencia' => $existenceId,
            ]
        );
    }

    public function getProductRowById(string $productId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM vw_inv_mst_producto WHERE id = :producto LIMIT 1',
            ['producto' => trim($productId)]
        );
    }

    public function getDocumentLineByProduct(int $documentOrder, string $productId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM documentos_listado_productos WHERE orden = :documento AND idProducto = :producto LIMIT 1',
            [
                'documento' => $documentOrder,
                'producto' => trim($productId),
            ]
        );
    }

    public function insertLegacyStockMoveLine(array $line): bool
    {
        return $this->execute(
            'INSERT INTO documentos_listado_productos (
                orden, tipoDocumento, idDocumento, idDocumentoFinal, idProducto, nombreProducto, presioVenta,
                porcent_iva, presioSinIVa, IVA, cantidadVendida, descuento, valorTotal, usuario,
                cant_real_descontada, id_stock_move_odoo, id_existencia
            ) VALUES (
                :orden, :tipoDocumento, :idDocumento, :idDocumentoFinal, :idProducto, :nombreProducto, :presioVenta,
                :porcentIva, :presioSinIva, :iva, :cantidadVendida, :descuento, :valorTotal, :usuario,
                :cantRealDescontada, :stockMoveId, :idExistencia
            )',
            [
                'orden' => $line['orden'],
                'tipoDocumento' => $line['tipoDocumento'],
                'idDocumento' => $line['idDocumento'],
                'idDocumentoFinal' => $line['idDocumentoFinal'],
                'idProducto' => $line['idProducto'],
                'nombreProducto' => $line['nombreProducto'],
                'presioVenta' => $line['presioVenta'],
                'porcentIva' => $line['porcent_iva'],
                'presioSinIva' => $line['presioSinIVa'],
                'iva' => $line['IVA'],
                'cantidadVendida' => $line['cantidadVendida'],
                'descuento' => $line['descuento'],
                'valorTotal' => $line['valorTotal'],
                'usuario' => $line['usuario'],
                'cantRealDescontada' => $line['cant_real_descontada'],
                'stockMoveId' => $line['id_stock_move_odoo'],
                'idExistencia' => $line['id_existencia'],
            ]
        );
    }

    public function updateLegacyStockMoveLine(int $lineId, array $line): bool
    {
        return $this->execute(
            'UPDATE documentos_listado_productos
             SET presioVenta = :presioVenta,
                 porcent_iva = :porcentIva,
                 presioSinIVa = :presioSinIva,
                 IVA = :iva,
                 descuento = :descuento,
                 cantidadVendida = (cantidadVendida + :cantidadVendida),
                 valorTotal = (valorTotal + :valorTotal),
                 usuario = :usuario,
                 cant_real_descontada = (cant_real_descontada + :cantRealDescontada)
             WHERE id = :linea',
            [
                'presioVenta' => $line['presioVenta'],
                'porcentIva' => $line['porcent_iva'],
                'presioSinIva' => $line['presioSinIVa'],
                'iva' => $line['IVA'],
                'descuento' => $line['descuento'],
                'cantidadVendida' => $line['cantidadVendida'],
                'valorTotal' => $line['valorTotal'],
                'usuario' => $line['usuario'],
                'cantRealDescontada' => $line['cant_real_descontada'],
                'linea' => $lineId,
            ]
        );
    }

    public function savePrechartRow(string $productId, int $userId, float $quantity, int $warehouseId): bool
    {
        return $this->execute(
            'INSERT INTO inv_inventario_ingreso_auxiliar (
                cod_producto, cod_usuario, usuario_creacion, cantidad, bodega
             ) VALUES (
                :producto, :usuario, :usuarioCreacion, :cantidad, :bodega
             )',
            [
                'producto' => trim($productId),
                'usuario' => $userId,
                'usuarioCreacion' => $userId,
                'cantidad' => $quantity,
                'bodega' => $warehouseId,
            ]
        );
    }

    public function getPrechartRows(int $userId, int $warehouseId): array
    {
        return $this->fetchAll(
            'SELECT * FROM vw_inv_inventario_ingreso_auxiliar
             WHERE cod_usuario = :usuario AND bodega = :bodega
             ORDER BY id DESC',
            [
                'usuario' => $userId,
                'bodega' => $warehouseId,
            ]
        );
    }

    public function clearPrechartRows(int $userId, int $warehouseId): bool
    {
        return $this->execute(
            'DELETE FROM inv_inventario_ingreso_auxiliar
             WHERE bodega = :bodega AND cod_usuario = :usuario',
            [
                'bodega' => $warehouseId,
                'usuario' => $userId,
            ]
        );
    }

    public function barcodeExists(string $barcode, ?string $excludeId = null): bool
    {
        if (trim($barcode) === '') {
            return false;
        }

        $sql = 'SELECT id FROM inv_mst_producto WHERE barcode = :barcode';
        $params = ['barcode' => trim($barcode)];

        if ($excludeId !== null && trim($excludeId) !== '') {
            $sql .= ' AND id <> :excludeId';
            $params['excludeId'] = trim($excludeId);
        }

        return $this->fetchOne($sql . ' LIMIT 1', $params) !== null;
    }

    public function externalCodeExists(string $code, ?string $excludeId = null): bool
    {
        if (trim($code) === '') {
            return false;
        }

        $sql = 'SELECT id FROM inv_mst_producto WHERE cod_prd_externo = :code';
        $params = ['code' => trim($code)];

        if ($excludeId !== null && trim($excludeId) !== '') {
            $sql .= ' AND id <> :excludeId';
            $params['excludeId'] = trim($excludeId);
        }

        return $this->fetchOne($sql . ' LIMIT 1', $params) !== null;
    }

    public function categoryExists(int $categoryId): bool
    {
        return $this->fetchOne('SELECT id FROM inv_categorias WHERE id = :id LIMIT 1', ['id' => $categoryId]) !== null;
    }

    public function generateProductIdByCategory(int $categoryId): array
    {
        return $this->callProcedure('CALL getIdProductoCategoria(:categoriaID)', ['categoriaID' => $categoryId]);
    }

    public function insertProduct(array $product): bool
    {
        return $this->execute(
            'INSERT INTO inv_mst_producto (
                id, cod_prd_externo, usuario_creacion, idCategoria, idMarca, nombre, nombre2, nombre3,
                tipo_producto, precioVenta, porcent_iva, precioCompra, barcode, descripcion, infoTributaria, presentacion
             ) VALUES (
                :id, :codPrdExterno, :usuarioCreacion, :idCategoria, :idMarca, :nombre, :nombre2, :nombre3,
                :tipoProducto, :precioVenta, :porcentIva, :precioCompra, :barcode, :descripcion, :infoTributaria, :presentacion
             )',
            [
                'id' => (string) $product['id'],
                'codPrdExterno' => (string) $product['cod_prd_externo'],
                'usuarioCreacion' => (int) $product['usuario_creacion'],
                'idCategoria' => (int) $product['idCategoria'],
                'idMarca' => (int) $product['idMarca'],
                'nombre' => (string) $product['nombre'],
                'nombre2' => (string) ($product['nombre2'] ?? ''),
                'nombre3' => (string) ($product['nombre3'] ?? ''),
                'tipoProducto' => (string) ($product['tipo_producto'] ?? ''),
                'precioVenta' => (float) ($product['precioVenta'] ?? 0),
                'porcentIva' => (float) ($product['porcent_iva'] ?? 0),
                'precioCompra' => (float) ($product['precioCompra'] ?? 0),
                'barcode' => (string) $product['barcode'],
                'descripcion' => (string) ($product['descripcion'] ?? ''),
                'infoTributaria' => (string) ($product['infoTributaria'] ?? ''),
                'presentacion' => (string) ($product['presentacion'] ?? ''),
            ]
        );
    }

    public function updateProduct(array $product): bool
    {
        return $this->execute(
            'UPDATE inv_mst_producto
             SET usuario_edicion = :usuarioEdicion,
                 idMarca = :idMarca,
                 nombre = :nombre,
                 nombre2 = :nombre2,
                 nombre3 = :nombre3,
                 tipo_producto = :tipoProducto,
                 precioVenta = :precioVenta,
                 porcent_iva = :porcentIva,
                 precioCompra = :precioCompra,
                 barcode = :barcode,
                 cod_prd_externo = :codPrdExterno,
                 infoTributaria = :infoTributaria,
                 presentacion = :presentacion,
                 descripcion = :descripcion
             WHERE id = :id',
            [
                'usuarioEdicion' => (int) $product['usuario_edicion'],
                'idMarca' => (int) $product['idMarca'],
                'nombre' => (string) $product['nombre'],
                'nombre2' => (string) ($product['nombre2'] ?? ''),
                'nombre3' => (string) ($product['nombre3'] ?? ''),
                'tipoProducto' => (string) ($product['tipo_producto'] ?? ''),
                'precioVenta' => (float) ($product['precioVenta'] ?? 0),
                'porcentIva' => (float) ($product['porcent_iva'] ?? 0),
                'precioCompra' => (float) ($product['precioCompra'] ?? 0),
                'barcode' => (string) $product['barcode'],
                'codPrdExterno' => (string) $product['cod_prd_externo'],
                'infoTributaria' => (string) ($product['infoTributaria'] ?? ''),
                'presentacion' => (string) ($product['presentacion'] ?? ''),
                'descripcion' => (string) ($product['descripcion'] ?? ''),
                'id' => (string) $product['id'],
            ]
        );
    }

    public function ensureProductImagesRow(string $productId, int $userId): bool
    {
        $existing = $this->fetchOne(
            'SELECT id FROM inv_mst_producto_images WHERE id_producto = :producto LIMIT 1',
            ['producto' => trim($productId)]
        );

        if ($existing !== null) {
            return true;
        }

        return $this->execute(
            'INSERT INTO inv_mst_producto_images (id_producto, usuario_creacion) VALUES (:producto, :usuario)',
            [
                'producto' => trim($productId),
                'usuario' => $userId,
            ]
        );
    }

    public function replaceProductPrices(string $productId, array $prices, int $userId): void
    {
        $this->execute('DELETE FROM inv_mst_producto_precios WHERE id_producto = :producto', [
            'producto' => trim($productId),
        ]);

        foreach ($prices as $price) {
            $this->execute(
                'INSERT INTO inv_mst_producto_precios (
                    id_producto, valor_iva, precio_antes_de_iva, precio_con_iva, usuario_creacion
                 ) VALUES (
                    :producto, :valorIva, :precioAntesIva, :precioConIva, :usuario
                 )',
                [
                    'producto' => trim($productId),
                    'valorIva' => (float) ($price['valor_iva'] ?? 0),
                    'precioAntesIva' => (float) ($price['precio_antes_de_iva'] ?? 0),
                    'precioConIva' => (float) ($price['precio_con_iva'] ?? 0),
                    'usuario' => $userId,
                ]
            );
        }
    }

    public function transferBetweenWarehouses(int $sourceWarehouseId, int $targetWarehouseId, float $quantity, int $userId): array
    {
        return $this->callProcedure('CALL sp_trasladar_Producto(:origen, :destino, :cantidad, :usuario)', [
            'origen' => $sourceWarehouseId,
            'destino' => $targetWarehouseId,
            'cantidad' => $quantity,
            'usuario' => $userId,
        ]);
    }

    public function returnProductSaleLine(int $lineId): array
    {
        return $this->callProcedure('CALL sp_devolver_producto(:linea)', [
            'linea' => $lineId,
        ]);
    }

    private function buildProductObjectQuery(string $where = '', array $limit = []): string
    {
        $normalized = $this->normalizeLimit($limit);

        return sprintf(
            'SELECT obj FROM vw_inv_mst_producto_obj %s ORDER BY id ASC LIMIT %d, %d',
            $where,
            $normalized['inicio'],
            $normalized['cnt']
        );
    }

    private function normalizeLimit(array $limit): array
    {
        $inicio = 0;
        $cnt = 150;

        if (isset($limit[1])) {
            $inicio = max(0, (int) $limit[0]);
            $cnt = max(1, (int) $limit[1]);
        } elseif (isset($limit[0])) {
            $cnt = max(1, (int) $limit[0]);
        }

        return [
            'inicio' => $inicio,
            'cnt' => $cnt,
        ];
    }
}
