<?php
declare(strict_types=1);

namespace App\Modules\Documentos\Repositories;

use App\Core\Database\BaseRepository;
use App\Modules\Compras\Support\PurchaseCreditRequestJournal;

class DocumentosRepository extends BaseRepository
{
    use PurchaseCreditRequestJournal;

    public function beginTransaction(): bool
    {
        return parent::beginTransaction();
    }

    public function commitTransaction(): bool
    {
        return parent::commit();
    }

    public function rollBackTransaction(): bool
    {
        return !$this->connection()->inTransaction() || parent::rollBack();
    }

    public function lockDocumentForUpdate(int $documentId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM documentos WHERE orden = :documento LIMIT 1 FOR UPDATE',
            ['documento' => $documentId]
        );
    }

    public function isPurchaseDraftDocument(int $documentId): bool
    {
        $row = $this->fetchOne(
            'SELECT t.nombre
             FROM documentos d
             INNER JOIN tipos_de_documentos t ON t.id = d.tipoDocumentoFinal
             WHERE d.orden = :documento
             LIMIT 1',
            ['documento' => $documentId]
        );
        return $row !== null
            && in_array(strtolower((string) ($row['nombre'] ?? '')), ['compra_activa', 'comprobante_compras'], true);
    }

    public function getPurchaseIdempotencyPayload(int $documentId): array
    {
        $document = $this->fetchOne(
            'SELECT orden, idDocumentoFinal, cliente, id_cliente, establecimiento,
                    caja, fecha, hora, usuario, cod_vendedor, vendedor, valorParcial,
                    descuento, valorTotal, campo_info_1, campo_info_2, campo_info_3
             FROM documentos
             WHERE orden = :documento
             LIMIT 1',
            ['documento' => $documentId]
        );
        $lines = $this->fetchAll(
            'SELECT id, idProducto, nombreProducto, presioVenta, porcent_iva,
                    presioSinIVa, IVA, cantidadVendida, valorTotal,
                    cant_real_descontada, id_existencia, estado_linea_venta
             FROM documentos_listado_productos
             WHERE orden = :documento
               AND estado_linea_venta = \'A\'
             ORDER BY id',
            ['documento' => $documentId]
        );
        return ['document' => $document ?? [], 'lines' => $lines];
    }

    public function getDocumentPayments(int $documentId): array
    {
        return $this->fetchAll(
            'SELECT idMedioDePago, valorPagado, valorTotalAPagar,
                    valorRecibido, vueltos, referencia
             FROM documentos_pagos
             WHERE idDocumento = :documento
             ORDER BY id',
            ['documento' => $documentId]
        );
    }

    public function getPurchaseApplication(int $documentId): ?array
    {
        return $this->fetchOne(
            'SELECT id, id_documento, revision, request_id, content_hash, estado,
                    id_usuario, fecha_aplicacion, fecha_reversion
             FROM documentos_compra_aplicaciones
             WHERE id_documento = :documento
             ORDER BY revision DESC
             LIMIT 1',
            ['documento' => $documentId]
        );
    }

    public function getPurchaseApplicationByRequestId(string $requestId): ?array
    {
        return $this->fetchOne(
            'SELECT id, id_documento, revision, request_id, content_hash, estado,
                    id_usuario, fecha_aplicacion, fecha_reversion
             FROM documentos_compra_aplicaciones
             WHERE request_id = :request_id
             LIMIT 1',
            ['request_id' => $requestId]
        );
    }

    public function setPurchaseApplicationContext(
        int $documentId,
        string $requestId,
        string $contentHash,
        int $revision,
        int $userId
    ): void {
        $this->db->exec(
            'SET @jds_purchase_request_id = ' . $this->db->quote($requestId)
            . ', @jds_purchase_content_hash = ' . $this->db->quote($contentHash)
            . ', @jds_purchase_revision = ' . (string) $revision
            . ', @jds_purchase_document = ' . (string) $documentId
            . ', @jds_purchase_user = ' . (string) $userId
        );
    }

    public function getUserDocuments(int $userId, bool $validateBox): array
    {
        return $this->callProcedure('CALL getUserGenericDocuments(:idUser, :validarCaja)', [
            'idUser' => $userId,
            'validarCaja' => $validateBox ? 1 : 0,
        ]);
    }

    public function executeResumenProcedure(string $procedure, array $params): array
    {
        $placeholders = [];
        $bindings = [];

        foreach ($params as $name => $value) {
            $placeholder = ':' . $name;
            $placeholders[] = $placeholder;
            $bindings[$name] = $value;
        }

        return $this->callProcedure(
            sprintf('CALL %s(%s)', $procedure, implode(', ', $placeholders)),
            $bindings
        );
    }

    public function findSalesDocumentOrdersByCustomerSearch(string $search): array
    {
        $rows = $this->fetchAll(
            'SELECT orden FROM vw_obj_ventas WHERE identificacionCliente LIKE :search OR clienteNombre LIKE :search',
            ['search' => '%' . $search . '%']
        );

        return array_values(array_map(static fn (array $row): int => (int) ($row['orden'] ?? 0), $rows));
    }

    public function createDocumentByUser(int $userId): array
    {
        return $this->callProcedure('CALL crearNuevoDocumento(:usuario)', ['usuario' => $userId]);
    }

    public function createPurchaseDocumentByUser(int $userId, int $establishmentId): array
    {
        return $this->callProcedure('CALL crearNuevoDocumentoCompra(:usuario, :establecimiento)', [
            'usuario' => $userId,
            'establecimiento' => $establishmentId,
        ]);
    }

    public function changeActiveDocument(int $userId, int $documentId): array
    {
        return $this->callProcedure('CALL cambiarDocumentoActual(:usuario, :_documento)', [
            'usuario' => $userId,
            '_documento' => $documentId,
        ]);
    }

    public function changeActivePurchaseDocument(int $documentId): array
    {
        return $this->callProcedure('CALL cambiarDocumentoCompraActual(:_documento)', ['_documento' => $documentId]);
    }

    public function createExpenseDocumentByUser(int $userId): array
    {
        return $this->callProcedure('CALL crearNuevoDocumentoGasto(:usuario)', ['usuario' => $userId]);
    }

    public function createCreditAbonoByUser(int $userId, int $clientId): array
    {
        return $this->callProcedure('CALL crearNuevoDocumentoAbonoCxC(:usuario, :idCliente)', [
            'usuario' => $userId,
            'idCliente' => $clientId,
        ]);
    }

    public function createPayableCreditAbonoByUser(int $userId, int $clientId, int $establishmentId): array
    {
        return $this->callProcedure('CALL crearNuevoDocumentoAbonoCxP(:usuario, :idCliente, :establecimiento)', [
            'usuario' => $userId,
            'idCliente' => $clientId,
            'establecimiento' => $establishmentId,
        ]);
    }

    public function createDevolucionByUser(int $userId, int $documentId): array
    {
        return $this->callProcedure('CALL crearNuevoDocumentoDevolucion(:usuario, :idFactura)', [
            'usuario' => $userId,
            'idFactura' => $documentId,
        ]);
    }

    public function createNotaDebitoByUser(int $userId, string $documentCode): array
    {
        return $this->callProcedure('CALL crearNuevoDocumentoNotaDebito(:usuario, :idFactura)', [
            'usuario' => $userId,
            'idFactura' => $documentCode,
        ]);
    }

    public function returnProductFromDevolucionLine(int $lineId, float $quantity): array
    {
        return $this->callProcedure('CALL sp_devolver_producto_devolucion(:idFactura, :_cnt)', [
            'idFactura' => $lineId,
            '_cnt' => $quantity,
        ]);
    }

    public function returnProductFromNotaDebitoLine(int $lineId, float $quantity): array
    {
        $statement = $this->prepare('CALL sp_devolver_producto_nota_debito(:idFactura, :_cnt)');
        $statement->execute(['idFactura' => $lineId, '_cnt' => $quantity]);
        $result = [];
        try {
            do {
                if ($statement->columnCount() > 0) {
                    $rows = $statement->fetchAll();
                    if (isset($rows[0]['_result'])) {
                        $result = $rows;
                    }
                }
            } while ($statement->nextRowset());
        } finally {
            $statement->closeCursor();
        }
        return $result;
    }

    public function closeDocumentPayments(int $documentId): array
    {
        return $this->callProcedure('CALL actualizaCierresPagos(:documento)', ['documento' => $documentId]);
    }

    public function updateBonosBalance(int $documentId): array
    {
        return $this->callProcedure('CALL sp_actualizar_saldo_bonos(:documento)', ['documento' => $documentId]);
    }

    public function generateDeliveryDocument(int $documentId): array
    {
        return $this->callProcedure('CALL generarDomicilio(:documento)', ['documento' => $documentId]);
    }

    public function cancelDocumentByUser(int $userId, int $documentId): array
    {
        if (!$this->userOwnsDocument($userId, $documentId)) {
            return [[
                '_result' => -1,
                'msg' => 'Documento no existe o no pertenece al usuario',
            ]];
        }

        $deletedTypeId = $this->resolveDocumentTypeIdByName('eliminado');
        if ($deletedTypeId <= 0) {
            return [[
                '_result' => -1,
                'msg' => 'No existe el tipo de documento eliminado',
            ]];
        }

        $this->execute('SET SQL_SAFE_UPDATES = 0');
        $this->execute(
            'UPDATE documentos
             SET estado = 2,
                 tipoDocumentoFinal = :tipoDocumentoFinal,
                 usuario = :usuario
             WHERE orden = :documento',
            [
                'tipoDocumentoFinal' => $deletedTypeId,
                'usuario' => $userId,
                'documento' => $documentId,
            ]
        );

        $this->execute(
            "UPDATE documentos_listado_productos
             SET estado_linea_venta = 'E',
                 usuario = :usuario
             WHERE orden = :documento",
            [
                'usuario' => $userId,
                'documento' => $documentId,
            ]
        );

        return [[
            '_result' => 100,
            'msg' => 'Documento Cancelado con exito',
        ]];
    }

    public function returnProductFromSaleLine(int $lineId): array
    {
        return $this->callProcedure('CALL sp_devolver_producto(:_id_linea_devolucion)', [
            '_id_linea_devolucion' => $lineId,
        ]);
    }

    public function userOwnsDocument(int $userId, int $documentId): bool
    {
        return $this->fetchOne(
            'SELECT orden FROM documentos WHERE usuario = :usuario AND orden = :documento LIMIT 1',
            [
                'usuario' => $userId,
                'documento' => $documentId,
            ]
        ) !== null;
    }

    public function returnProductFromQuotationLine(int $lineId): array
    {
        return $this->callProcedure('CALL sp_devolver_producto_cotizacion(:_id_linea_devolucion)', [
            '_id_linea_devolucion' => $lineId,
        ]);
    }

    public function createQuotationByUser(int $userId, int $documentId): array
    {
        return $this->callProcedure('CALL SP_CREAR_DOCUMENTO_COTIZACION(:usuario, :documento)', [
            'usuario' => $userId,
            'documento' => $documentId,
        ]);
    }

    public function getDocumentObjectRow(int $documentId): ?array
    {
        return $this->fetchOne('SELECT * FROM vw_obj_documentos WHERE orden = :documento LIMIT 1', [
            'documento' => $documentId,
        ]);
    }

    public function getDocumentViewByCode(string $documentCode): ?array
    {
        return $this->fetchOne('SELECT * FROM vw_documentos WHERE idDocumentoFinal = :documento LIMIT 1', [
            'documento' => $documentCode,
        ]);
    }

    public function getCreditMovementByInvoice(int $invoiceId): ?array
    {
        $movements = $this->fetchAll(
            'SELECT id FROM mst_mov_credito WHERE idFacturaVenta = :factura ORDER BY id LIMIT 2 FOR UPDATE',
            ['factura' => $invoiceId]
        );
        if (count($movements) > 1) {
            throw new \RuntimeException('La compra tiene más de una cartera vinculada.', 409);
        }
        return $movements[0] ?? null;
    }

    public function getDocumentLine(int $lineId): ?array
    {
        return $this->fetchOne('SELECT * FROM documentos_listado_productos WHERE id = :linea LIMIT 1', [
            'linea' => $lineId,
        ]);
    }

    public function getProductType(string $productId): ?int
    {
        $row = $this->fetchOne(
            'SELECT tipo_producto FROM inv_mst_producto WHERE id = :producto LIMIT 1',
            ['producto' => $productId]
        );

        return $row === null ? null : (int) ($row['tipo_producto'] ?? 0);
    }

    public function getProductTypeForUpdate(string $productId): ?int
    {
        $row = $this->fetchOne(
            'SELECT tipo_producto FROM inv_mst_producto WHERE id = :producto LIMIT 1 FOR UPDATE',
            ['producto' => $productId]
        );

        return $row === null ? null : (int) ($row['tipo_producto'] ?? 0);
    }

    public function getDocumentLineForUpdate(int $lineId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM documentos_listado_productos WHERE id = :linea LIMIT 1 FOR UPDATE',
            ['linea' => $lineId]
        );
    }

    public function lockProductForUpdate(string $productId): bool
    {
        return $this->fetchOne(
            'SELECT id FROM inv_mst_producto WHERE id = :producto LIMIT 1 FOR UPDATE',
            ['producto' => $productId]
        ) !== null;
    }

    public function lockExistenceForUpdate(int $existenceId, string $productId, int $warehouseId): bool
    {
        return $this->fetchOne(
            'SELECT id FROM inv_mst_producto_existencias
             WHERE id = :existencia AND id_producto = :producto AND id_bodega = :bodega
             LIMIT 1 FOR UPDATE',
            [
                'existencia' => $existenceId,
                'producto' => $productId,
                'bodega' => $warehouseId,
            ]
        ) !== null;
    }

    public function getWarehouseIdForExistence(int $existenceId): ?int
    {
        $row = $this->fetchOne(
            'SELECT id_bodega FROM inv_mst_producto_existencias WHERE id = :existencia LIMIT 1',
            ['existencia' => $existenceId]
        );

        return $row === null ? null : (int) ($row['id_bodega'] ?? 0);
    }

    public function lockActiveWarehouse(int $warehouseId): bool
    {
        return $this->fetchOne(
            'SELECT id FROM inv_bodegas WHERE id = :bodega AND estado = 1 LIMIT 1 FOR UPDATE',
            ['bodega' => $warehouseId]
        ) !== null;
    }

    public function insertDocumentLine(array $line): int
    {
        $this->execute(
            'INSERT INTO documentos_listado_productos (
                idDocBase, orden, idDocumento, idProducto, nombreProducto, presioVenta,
                porcent_iva, presioSinIVa, IVA, id_externo_auxiliar, cantidadVendida,
                valorTotal, usuario, cant_real_descontada, id_existencia, estado_linea_venta
            ) VALUES (
                :idDocBase, :orden, :idDocumento, :idProducto, :nombreProducto, :presioVenta,
                :porcent_iva, :presioSinIVa, :IVA, :id_externo_auxiliar, :cantidadVendida,
                :valorTotal, :usuario, :cant_real_descontada, :id_existencia, :estado_linea_venta
            )',
            [
                'idDocBase' => $line['idDocBase'] ?? null,
                'orden' => $line['orden'],
                'idDocumento' => $line['idDocumento'],
                'idProducto' => $line['idProducto'],
                'nombreProducto' => $line['nombreProducto'],
                'presioVenta' => $line['presioVenta'],
                'porcent_iva' => $line['porcent_iva'],
                'presioSinIVa' => $line['presioSinIVa'],
                'IVA' => $line['IVA'],
                'id_externo_auxiliar' => $line['id_externo_auxiliar'] ?? null,
                'cantidadVendida' => $line['cantidadVendida'],
                'valorTotal' => $line['valorTotal'],
                'usuario' => $line['usuario'],
                'cant_real_descontada' => $line['cant_real_descontada'],
                'id_existencia' => $line['id_existencia'],
                'estado_linea_venta' => $line['estado_linea_venta'],
            ]
        );

        return (int) $this->db->lastInsertId();
    }

    public function updateDocumentTypeByName(int $documentId, string $typeName, bool $touchDateTime = false): bool
    {
        $typeId = $this->resolveDocumentTypeIdByName($typeName);
        if ($typeId <= 0) {
            return false;
        }

        $sql = 'UPDATE documentos SET documento_odoo = 0, tipoDocumentoFinal = :tipoDocumentoFinal';
        if ($touchDateTime) {
            $sql .= ', fecha = NOW(), hora = NOW()';
        }
        $sql .= ' WHERE orden = :documento';

        return $this->execute($sql, [
            'tipoDocumentoFinal' => $typeId,
            'documento' => $documentId,
        ]);
    }

    public function updateDocumentCounterByName(int $documentId, string $counterName, bool $touchDateTime = false): bool
    {
        $sql = 'UPDATE documentos SET tipoDocumentoFinal = getIdContadorByName(:contador)';
        if ($touchDateTime) {
            $sql .= ', fecha = NOW(), hora = NOW()';
        }
        $sql .= ' WHERE orden = :documento';

        return $this->execute($sql, ['contador' => $counterName, 'documento' => $documentId]);
    }

    public function updateExpenseDocumentMetadata(int $documentId, int $clientId, float $value): bool
    {
        return $this->execute(
            'UPDATE documentos
             SET tipoDocumentoFinal = getIdContadorByName(:contador),
                 cliente = :cliente,
                 id_cliente = :cliente,
                 campo_auxiliar_1 = :valor
             WHERE orden = :documento',
            [
                'contador' => 'gastos',
                'cliente' => $clientId,
                'valor' => $value * -1,
                'documento' => $documentId,
            ]
        );
    }

    public function updateDocumentToDelivery(int $documentId): bool
    {
        $typeId = $this->resolveDocumentTypeIdByName('domicilio');
        if ($typeId <= 0) {
            return false;
        }

        return $this->execute(
            'UPDATE documentos SET tipoDocumentoFinal = :tipoDocumentoFinal WHERE orden = :documento',
            [
                'tipoDocumentoFinal' => $typeId,
                'documento' => $documentId,
            ]
        );
    }

    private function resolveDocumentTypeIdByName(string $typeName): int
    {
        $row = $this->fetchOne(
            'SELECT MIN(id) AS id
             FROM tipos_de_documentos
             WHERE LOWER(nombre) = LOWER(:tipo)',
            ['tipo' => $typeName]
        );

        return (int) ($row['id'] ?? 0);
    }

    public function changeDocumentBox(int $boxId, int $userId, int $documentId): bool
    {
        return $this->execute(
            'UPDATE documentos SET caja = :caja, usuario = :usuario WHERE orden = :documento',
            ['caja' => $boxId, 'usuario' => $userId, 'documento' => $documentId]
        );
    }

    public function insertAccountingOperation(int $userId, string $documentCode, string $documentName, string $documentDescription, int $documentOrder, int $clientId): int
    {
        $this->execute(
            "INSERT INTO cnt_operaciones (
                usuario, fechaOperacion, fechaCreacion, nombre, descripcion, idDocumento, idPersona
            ) VALUES (
                :usuario, NOW(), NOW(),
                CONCAT('Opr. auto. POS - Mov. Cnt. Nota Debito Pagos','-Doc => ', :codigo),
                CONCAT('Documento creado desde Nota Debito : ', :nombre, '-', :descripcion, '- Compra => ', :codigoDescripcion),
                :documento, :persona
            )",
            [
                'usuario' => $userId,
                'codigo' => $documentCode,
                'codigoDescripcion' => $documentCode,
                'nombre' => $documentName,
                'descripcion' => $documentDescription,
                'documento' => $documentOrder,
                'persona' => $clientId,
            ]
        );

        return (int) $this->db->lastInsertId();
    }

    public function insertCreditMovementAbono(int $creditMovementId, int $userId, float $totalAbonos, int $comprobante): bool
    {
        $amount = number_format($totalAbonos, 2, '.', '');
        $reference = ['cartera' => $creditMovementId, 'comprobante' => $comprobante];
        // The caller holds the credit header lock before checking the debit note.
        $existing = $this->fetchAll(
            "SELECT totalAbonos FROM mst_mov_credito_abonos
             WHERE id_cartera = :cartera AND comprobante = :comprobante AND origen = 'devolucion'
             LIMIT 2 FOR UPDATE",
            $reference
        );
        if ($existing !== []) {
            if (count($existing) !== 1 || (string) $existing[0]['totalAbonos'] !== $amount) {
                throw new \RuntimeException('La nota débito ya registró una devolución distinta.', 409);
            }
            return true;
        }

        try {
            return $this->execute(
                "INSERT INTO mst_mov_credito_abonos (id_cartera, usuario_creacion, totalAbonos, comprobante, origen, fecha_creacion)
                 VALUES (:cartera, :usuario, :total, :comprobante, 'devolucion', CURRENT_TIMESTAMP())",
                $reference + ['usuario' => $userId, 'total' => $amount]
            );
        } catch (\PDOException $exception) {
            $databaseError = (int) ($exception->errorInfo[1] ?? 0);
            if ($databaseError === 30021) {
                throw new \RuntimeException('La devolución no puede aplicarse al saldo de la compra.', 422, $exception);
            }
            if ($databaseError === 30024) {
                throw new \RuntimeException('La cartera cambió o requiere conciliación. Vuelva a consultar la compra.', 409, $exception);
            }
            throw $exception;
        }
    }

    public function insertDebitCreditTransaction(int $accountId, float $debit, float $credit, int $userId, int $operationId, string $origin, int $thirdPartyId): bool
    {
        return $this->execute(
            'INSERT INTO cnt_transacciones (
                id_cuenta, valor_debito, valor_credito, fecha_transaccion, relacion_tabla,
                usuario, fecha_ingreso, cod_comprobante, origen_comprobante, cod_tercero
            ) VALUES (
                :cuenta, :debito, :credito, NOW(), :tabla,
                :usuario, NOW(), :comprobante, :origen, :tercero
            )',
            [
                'cuenta' => $accountId,
                'debito' => $debit,
                'credito' => $credit,
                'tabla' => 'documentos',
                'usuario' => $userId,
                'comprobante' => $operationId,
                'origen' => $origin,
                'tercero' => $thirdPartyId,
            ]
        );
    }

    public function insertPaymentReturnTransactionFromMedium(int $mediumId, float $amount, int $fallbackAccountId, int $userId, int $operationId, int $thirdPartyId): bool
    {
        return $this->execute(
            "INSERT INTO cnt_transacciones (
                id_cuenta, valor_debito, valor_credito, fecha_transaccion, relacion_tabla,
                usuario, fecha_ingreso, cod_comprobante, origen_comprobante, cod_tercero
            )
            SELECT CASE cuentaContable WHEN 0 THEN :fallback ELSE cuentaContable END,
                   :debito, 0, NOW(), 'documentos',
                   :usuario, NOW(), :comprobante, 'Nota Debito', :tercero
            FROM vw_medios
            WHERE id = :medio",
            [
                'fallback' => $fallbackAccountId,
                'debito' => $amount,
                'usuario' => $userId,
                'comprobante' => $operationId,
                'tercero' => $thirdPartyId,
                'medio' => $mediumId,
            ]
        );
    }
}
