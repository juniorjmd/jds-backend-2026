<?php
declare(strict_types=1);

namespace App\Modules\Ventas\Repositories;

use App\Core\Database\BaseRepository;
use App\Modules\Compras\Support\PurchaseCreditRequestJournal;

class VentasRepository extends BaseRepository
{
    use PurchaseCreditRequestJournal;

    public function beginTransaction(): bool
    {
        return parent::beginTransaction();
    }

    public function beginPurchaseTransaction(): bool
    {
        // Same-document writers still serialize on the document row. Avoid gap locks
        // between different documents when replacing an empty set of payment rows.
        $this->connection()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        return $this->beginTransaction();
    }

    public function commitTransaction(): bool
    {
        return parent::commit();
    }

    public function rollBackTransaction(): bool
    {
        return !$this->connection()->inTransaction() || parent::rollBack();
    }

    public function lockDocumentForUpdate(int $documentOrder): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM documentos WHERE orden = :documento LIMIT 1 FOR UPDATE',
            ['documento' => $documentOrder]
        );
    }

    public function lockPurchaseEstablishments(int $origin, int $destination = 0): void
    {
        $ids = $destination > 0 && $destination !== $origin ? [$origin, $destination] : [$origin];
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            if ($this->fetchOne('SELECT id FROM establecimiento WHERE id = :id FOR UPDATE', ['id' => $id]) === null) {
                throw new \RuntimeException('Establecimiento de compra no disponible', 403);
            }
        }
    }

    public function getPurchaseWarehouseIds(int $documentOrder, int $establishmentId): array
    {
        $rows = $this->fetchAll(
            'SELECT COALESCE(b.id, 0) AS warehouse_id
             FROM (SELECT :establecimiento AS id) AS destino
             LEFT JOIN establecimiento e ON e.id = destino.id
             LEFT JOIN inv_bodegas b ON b.id = e.idBodegaStock AND b.estado = 1
             UNION
             SELECT COALESCE(b.id, 0)
             FROM documentos_listado_productos l
             LEFT JOIN inv_mst_producto_existencias i ON i.id = l.id_existencia AND i.id_producto = l.idProducto
             LEFT JOIN inv_bodegas b ON b.id = i.id_bodega AND b.estado = 1
             WHERE l.orden = :documento AND l.id_existencia > 0',
            ['establecimiento' => $establishmentId, 'documento' => $documentOrder]
        );
        return array_map('intval', array_column($rows, 'warehouse_id'));
    }

    public function getPurchaseIdempotencyPayload(int $documentOrder): array
    {
        $document = $this->fetchOne(
            'SELECT orden, idDocumentoFinal, cliente, id_cliente, establecimiento,
                    caja, fecha, hora, usuario, cod_vendedor, vendedor, valorParcial,
                    descuento, valorTotal, campo_info_1, campo_info_2, campo_info_3
             FROM documentos
             WHERE orden = :documento
             LIMIT 1',
            ['documento' => $documentOrder]
        );

        $lines = $this->fetchAll(
            'SELECT id, idProducto, nombreProducto, presioVenta, porcent_iva,
                    presioSinIVa, IVA, cantidadVendida, valorTotal,
                    cant_real_descontada, id_existencia, estado_linea_venta
             FROM documentos_listado_productos
             WHERE orden = :documento
               AND estado_linea_venta = \'A\'
             ORDER BY id',
            ['documento' => $documentOrder]
        );

        return [
            'document' => $document ?? [],
            'lines' => $lines,
        ];
    }

    public function getPurchaseApplication(int $documentOrder): ?array
    {
        return $this->fetchOne(
            'SELECT id, id_documento, revision, request_id, content_hash, estado,
                    id_usuario, fecha_aplicacion, fecha_reversion
             FROM documentos_compra_aplicaciones
             WHERE id_documento = :documento
             ORDER BY revision DESC
             LIMIT 1',
            ['documento' => $documentOrder]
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
        int $documentOrder,
        string $requestId,
        string $contentHash,
        int $revision,
        int $userId
    ): void {
        $this->db->exec(
            'SET @jds_purchase_request_id = ' . $this->db->quote($requestId)
            . ', @jds_purchase_content_hash = ' . $this->db->quote($contentHash)
            . ', @jds_purchase_revision = ' . (string) $revision
            . ', @jds_purchase_document = ' . (string) $documentOrder
            . ', @jds_purchase_user = ' . (string) $userId
        );
    }

    public function clearPurchaseApplicationContext(): void
    {
        $this->db->exec(
            'SET @jds_purchase_request_id = NULL, @jds_purchase_content_hash = NULL,
                 @jds_purchase_revision = NULL, @jds_purchase_document = NULL, @jds_purchase_user = NULL'
        );
    }

    public function getDocumentPayments(int $documentOrder): array
    {
        return $this->fetchAll(
            'SELECT idMedioDePago, valorPagado, valorTotalAPagar, valorRecibido, vueltos, referencia
             FROM documentos_pagos WHERE idDocumento = :documento AND idMedioDePago <> -1',
            ['documento' => $documentOrder]
        );
    }

    public function replaceDocumentPayments(int $documentOrder, array $payments): void
    {
        $this->execute('DELETE FROM documentos_pagos WHERE idDocumento = :documento', [
            'documento' => $documentOrder,
        ]);

        foreach ($payments as $payment) {
            $amount = (float) ($payment['valorPagado'] ?? 0);
            if ($amount <= 0) {
                continue;
            }

            $this->execute(
                'INSERT INTO documentos_pagos (
                    idDocumento, idMedioDePago, valorPagado, valorTotalAPagar, valorRecibido, vueltos, referencia
                ) VALUES (
                    :documento, :medio, :pagado, :total, :recibido, :vueltos, :referencia
                )',
                [
                    'documento' => $documentOrder,
                    'medio' => (int) ($payment['idMedioDePago'] ?? 0),
                    'pagado' => $amount,
                    'total' => (float) ($payment['valorTotalAPagar'] ?? 0),
                    'recibido' => (float) ($payment['valorRecibido'] ?? 0),
                    'vueltos' => (float) ($payment['vueltos'] ?? 0),
                    'referencia' => (string) ($payment['referencia'] ?? ''),
                ]
            );
        }
    }

    public function getDocumentRow(int $documentOrder): ?array
    {
        return $this->fetchOne('SELECT * FROM documentos WHERE orden = :documento LIMIT 1', [
            'documento' => $documentOrder,
        ]);
    }

    public function getDocumentObjectRow(int $documentOrder, bool $purchase = false): ?array
    {
        return $this->fetchOne(
            sprintf(
                'SELECT * FROM %s WHERE orden = :documento LIMIT 1',
                $purchase ? 'vw_obj_documentos_compra' : 'vw_obj_documentos'
            ),
            ['documento' => $documentOrder]
        );
    }

    public function updateSalesCreditDocument(int $documentOrder, string $counterName): bool
    {
        return $this->execute(
            'UPDATE documentos SET tipoDocumentoFinal = getIdContadorByName(:contador) WHERE orden = :documento',
            ['contador' => $counterName, 'documento' => $documentOrder]
        );
    }

    public function updatePurchaseCreditDocument(int $documentOrder): bool
    {
        return $this->execute(
            "UPDATE documentos
             SET campo_info_1 = 'Comprobante',
                 campo_info_2 = 'Compra',
                 tipoDocumentoFinal = getIdContadorByName('comprobante_compras')
             WHERE orden = :documento",
            ['documento' => $documentOrder]
        );
    }

    public function updateEditedPurchaseCreditDocument(
        int $documentOrder,
        string $externalInvoice,
        int $supplierId,
        int $establishmentId,
        string $date
    ): bool {
        return $this->execute(
            "UPDATE documentos
             SET campo_info_1 = 'Comprobante',
                 campo_info_2 = 'Compra',
                 estadoFactura = 'E',
                 campo_info_3 = :factura,
                 cliente = :proveedor,
                 id_cliente = :idCliente,
                 establecimiento = :establecimiento,
                 fecha = :fecha
             WHERE orden = :documento",
            [
                'factura' => $externalInvoice,
                'proveedor' => $supplierId,
                'idCliente' => $supplierId,
                'establecimiento' => $establishmentId,
                'fecha' => $date,
                'documento' => $documentOrder,
            ]
        );
    }

    public function closeDocumentPayments(int $documentOrder): array
    {
        return $this->callProcedure('CALL actualizaCierresPagos(:documento)', ['documento' => $documentOrder]);
    }

    public function insertAccountDocumentFromBase(
        array $document,
        string $counterName,
        string $label,
        int $installments = 0,
        int $installmentDays = 0
    ): int {
        $purchase = $counterName === 'comprobante_cuentas_por_pagar';
        $baseOrder = (int) ($document['orden'] ?? 0);
        $initialPayment = $purchase ? $this->getPurchaseInitialPaymentTotal($baseOrder) : null;
        $paymentParameters = $purchase
            ? ['abonoDescuento' => $initialPayment, 'abonoBase' => $initialPayment]
            : ['documentoDescuento' => $baseOrder, 'documentoBase' => $baseOrder];
        $discount = $purchase ? ':abonoDescuento' : 'getIngresosByDoc(:documentoDescuento)';
        $initial = $purchase ? ':abonoBase' : 'getIngresosByDoc(:documentoBase)';
        $this->execute(
            "INSERT INTO documentos (
                tipoDocumentoFinal, establecimiento, caja, cantidadVendida, valorParcial, descuento, valorTotal,
                fecha, hora, usuario, cod_vendedor, cliente, vendedor, id_cierre_caja, id_cierre_caja_p,
                campo_info_1, campo_info_2, campo_info_3, campo_auxiliar_2, campo_auxiliar_3
            ) VALUES (
                getIdContadorByName(:contador), :establecimiento, :caja, 1, :valorParcial,
                {$discount},
                (CAST(:valorTotalBase AS DECIMAL(16,2)) - {$initial}),
                :fecha, :hora, :usuario, :codVendedor, :cliente, :vendedor, 0, 0,
                'Comprobante', :label, :codigoDocumento, :cuotas, :plazos
            )",
            [
                'contador' => $counterName,
                'establecimiento' => (int) ($document['establecimiento'] ?? 0),
                'caja' => (int) ($document['caja'] ?? 0),
                'valorParcial' => (string) ($document['valorTotal'] ?? '0'),
                'valorTotalBase' => (string) ($document['valorTotal'] ?? '0'),
                'fecha' => (string) ($document['fecha'] ?? date('Y-m-d')),
                'hora' => (string) ($document['hora'] ?? date('H:i:s')),
                'usuario' => (int) ($document['usuario'] ?? 0),
                'codVendedor' => (int) ($document['cod_vendedor'] ?? 0),
                'cliente' => (int) ($document['cliente'] ?? 0),
                'vendedor' => (int) ($document['vendedor'] ?? 0),
                'label' => $label,
                'codigoDocumento' => (string) ($document['idDocumentoFinal'] ?? ''),
                'cuotas' => $installments,
                'plazos' => $installmentDays,
            ] + $paymentParameters
        );

        return (int) $this->db->lastInsertId();
    }

    public function findLinkedPurchaseAccountDocument(int $accountOrder, string $documentCode): ?array
    {
        return $this->fetchOne(
            "SELECT orden, campo_auxiliar_2, campo_auxiliar_3 FROM documentos
             WHERE orden = :cuenta AND campo_info_3 = :codigo
               AND tipoDocumentoFinal = getIdContadorByName('comprobante_cuentas_por_pagar')
             FOR UPDATE",
            ['cuenta' => $accountOrder, 'codigo' => $documentCode]
        );
    }

    public function updateLinkedPurchaseAccountDocument(
        int $linkedDocumentId,
        array $document,
        int $documentOrder,
        int $installments,
        int $installmentDays
    ): bool {
        $initial = $this->getPurchaseInitialPaymentTotal($documentOrder);
        return $this->execute(
            "UPDATE documentos
             SET valorParcial = :valorParcial,
                 establecimiento = :establecimiento,
                 fecha = :fecha,
                 descuento = :abonoDescuento,
                 valorTotal = (CAST(:valorTotalBase AS DECIMAL(16,2)) - :abonoBase),
                 cliente = :cliente,
                 campo_auxiliar_2 = :cuotas,
                 campo_auxiliar_3 = :plazos
             WHERE orden = :documento",
            [
                'valorParcial' => (string) ($document['valorTotal'] ?? '0'),
                'valorTotalBase' => (string) ($document['valorTotal'] ?? '0'),
                'abonoDescuento' => $initial,
                'establecimiento' => (int) ($document['establecimiento'] ?? 0),
                'fecha' => (string) ($document['fecha'] ?? date('Y-m-d')),
                'abonoBase' => $initial,
                'cliente' => (int) ($document['cliente'] ?? 0),
                'cuotas' => $installments,
                'plazos' => $installmentDays,
                'documento' => $linkedDocumentId,
            ]
        );
    }

    public function findCreditMovementByInvoice(int $documentOrder): ?array
    {
        $movements = $this->fetchAll(
            'SELECT id, comprobante, cuotas, plazos FROM mst_mov_credito
             WHERE idFacturaVenta = :documento ORDER BY id LIMIT 2 FOR UPDATE',
            ['documento' => $documentOrder]
        );
        if (count($movements) > 1) {
            throw new \RuntimeException('La compra tiene más de una cartera vinculada.', 409);
        }
        return $movements[0] ?? null;
    }

    public function updatePurchaseCreditMovement(int $movementId, array $document, int $documentOrder, int $installments, int $installmentDays): bool
    {
        return $this->execute(
            "UPDATE mst_mov_credito
             SET valorInicial = :valorInicial,
                 edicionCompra = 0,
                 abonoInicial = :abonoInicial,
                 idTercero = :tercero,
                 cuotas = :cuotas,
                 plazos = :plazos,
                 fecha_inicio = :fechaInicio
             WHERE id = :movimiento",
            [
                'valorInicial' => (string) ($document['valorTotal'] ?? '0'),
                'abonoInicial' => $this->getPurchaseInitialPaymentTotal($documentOrder),
                'tercero' => (int) ($document['cliente'] ?? 0),
                'cuotas' => $installments,
                'plazos' => $installmentDays,
                'fechaInicio' => (string) ($document['fecha'] ?? date('Y-m-d')),
                'movimiento' => $movementId,
            ]
        );
    }

    private function getPurchaseInitialPaymentTotal(int $documentOrder): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(valorPagado), 0) AS total
             FROM documentos_pagos
             WHERE idDocumento = :documento AND movimiento = 'I' AND idMedioDePago > 0",
            ['documento' => $documentOrder]
        );
        return (string) $row['total'];
    }

    public function rebuildPurchaseCreditInstallments(int $movementId): void
    {
        try {
            $this->callProcedure('CALL reconstruir_cuotas_compra_credito(:cartera)', ['cartera' => $movementId]);
        } catch (\PDOException $exception) {
            $databaseError = (int) ($exception->errorInfo[1] ?? 0);
            if ($databaseError === 30021) {
                throw new \RuntimeException('Los abonos o las cuotas no son compatibles con el saldo de la compra.', 422, $exception);
            }
            if ($databaseError === 30024) {
                throw new \RuntimeException('El historial de abonos no coincide con la cartera. Vuelva a consultar la compra.', 409, $exception);
            }
            throw $exception;
        }
    }

    public function hasInitialPurchaseCreditSchedule(int $movementId): bool
    {
        return $this->fetchOne(
            'SELECT credito.id
             FROM mst_mov_credito AS credito
             JOIN mst_mov_credito_cuotas AS cuota ON cuota.id_cartera = credito.id
             WHERE credito.id = :cartera
                AND credito.totalAbonos = 0 AND COALESCE(credito.totalDevolucion, 0) = 0
                AND NOT EXISTS (
                    SELECT 1 FROM mst_mov_credito_abonos AS abono
                    WHERE abono.id_cartera = credito.id AND abono.totalAbonos <> 0
                )
             GROUP BY credito.id, credito.cuotas, credito.valorInicial, credito.abonoInicial, credito.totalActual
             HAVING COUNT(*) = credito.cuotas
                AND COUNT(DISTINCT cuota.numero_cuota) = credito.cuotas
                AND MIN(cuota.numero_cuota) = 1 AND MAX(cuota.numero_cuota) = credito.cuotas
                AND SUM(CASE WHEN cuota.valorCuota >= 0 AND cuota.totalPagado = 0 AND cuota.totalActual >= 0
                    AND cuota.abono = 0 AND COALESCE(cuota.ultimoAbono, 0) = 0 AND cuota.fechaPago IS NULL
                    AND cuota.fecha_max_pago = DATE_ADD(credito.fecha_inicio, INTERVAL (cuota.numero_cuota * credito.plazos) DAY)
                    THEN 0 ELSE 1 END) = 0
                AND SUM(cuota.valorCuota) = credito.valorInicial - credito.abonoInicial
                AND SUM(cuota.totalActual) = credito.totalActual',
            ['cartera' => $movementId]
        ) !== null;
    }

    public function getProductById(string $productId): ?array
    {
        return $this->fetchOne('SELECT * FROM inv_mst_producto WHERE id = :producto LIMIT 1', [
            'producto' => $productId,
        ]);
    }

    public function getSaleDocumentView(int $documentOrder): ?array
    {
        return $this->fetchOne('SELECT * FROM vw_documentos WHERE orden = :documento LIMIT 1', [
            'documento' => $documentOrder,
        ]);
    }

    public function getProductExistence(string $productId, int $warehouseId): ?array
    {
        return $this->fetchOne(
            'SELECT cant_actual, id FROM inv_mst_producto_existencias WHERE id_producto = :producto AND id_bodega = :bodega LIMIT 1',
            ['producto' => $productId, 'bodega' => $warehouseId]
        );
    }

    public function lockActiveWarehouse(int $warehouseId): bool
    {
        return $this->fetchOne(
            'SELECT id FROM inv_bodegas WHERE id = :bodega AND estado = 1 LIMIT 1 FOR UPDATE',
            ['bodega' => $warehouseId]
        ) !== null;
    }

    public function getActiveProductForUpdate(string $productId): ?array
    {
        return $this->fetchOne(
            'SELECT id, nombre, tipo_producto, porcent_iva
             FROM inv_mst_producto
             WHERE id = :producto AND estado = 1
             LIMIT 1 FOR UPDATE',
            ['producto' => trim($productId)]
        );
    }

    public function updateProductExistence(int $existenceId, int $quantity): bool
    {
        $statement = $this->prepare(
            'UPDATE inv_mst_producto_existencias
             SET cant_actual = (cant_actual - :cantidadDescontada),
                 ventas = (ventas + :cantidadVendida)
             WHERE id = :existencia AND cant_actual >= :cantidadMinima'
        );
        $statement->execute([
            'cantidadDescontada' => $quantity,
            'cantidadVendida' => $quantity,
            'existencia' => $existenceId,
            'cantidadMinima' => $quantity,
        ]);

        return $statement->rowCount() === 1;
    }

    public function getDocumentLine(int $documentOrder, string $productId): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM documentos_listado_productos WHERE orden = :documento AND idProducto = :producto LIMIT 1',
            ['documento' => $documentOrder, 'producto' => $productId]
        );
    }

    public function insertDocumentLine(array $line): bool
    {
        return $this->execute(
            'INSERT INTO documentos_listado_productos (
                orden, tipoDocumento, idDocumento, idProducto, nombreProducto, presioVenta, porcent_iva,
                presioSinIVa, IVA, cantidadVendida, valorTotal, usuario, cant_real_descontada, id_existencia, costo
            ) VALUES (
                :orden, :tipoDocumento, :idDocumento, :idProducto, :nombreProducto, :presioVenta, :porcentIva,
                :presioSinIva, :iva, :cantidadVendida, :valorTotal, :usuario, :cantRealDescontada, :idExistencia,
                getCostoProducto(:idProductoCosto)
            )',
            [
                'orden' => $line['orden'],
                'tipoDocumento' => $line['tipoDocumento'],
                'idDocumento' => $line['idDocumento'],
                'idProducto' => $line['idProducto'],
                'nombreProducto' => $line['nombreProducto'],
                'presioVenta' => $line['presioVenta'],
                'porcentIva' => $line['porcent_iva'],
                'presioSinIva' => $line['presioSinIVa'],
                'iva' => $line['IVA'],
                'cantidadVendida' => $line['cantidadVendida'],
                'valorTotal' => $line['valorTotal'],
                'usuario' => $line['usuario'],
                'cantRealDescontada' => $line['cant_real_descontada'],
                'idExistencia' => $line['id_existencia'],
                'idProductoCosto' => $line['idProducto'],
            ]
        );
    }

    public function updateDocumentLine(int $lineId, array $line): bool
    {
        return $this->execute(
            'UPDATE documentos_listado_productos
             SET presioVenta = :presioVenta,
                 porcent_iva = :porcentIva,
                 presioSinIVa = :presioSinIva,
                 IVA = :iva,
                 cantidadVendida = (cantidadVendida + :cantidadVendidaIncremento),
                 valorTotal = (valorTotal + :valorTotalIncremento),
                 usuario = :usuario,
                 cant_real_descontada = (cant_real_descontada + :cantRealDescontadaIncremento)
             WHERE id = :linea',
            [
                'presioVenta' => $line['presioVenta'],
                'porcentIva' => $line['porcent_iva'],
                'presioSinIva' => $line['presioSinIVa'],
                'iva' => $line['IVA'],
                'cantidadVendidaIncremento' => $line['cantidadVendida'],
                'valorTotalIncremento' => $line['valorTotal'],
                'usuario' => $line['usuario'],
                'cantRealDescontadaIncremento' => $line['cant_real_descontada'],
                'linea' => $lineId,
            ]
        );
    }
}
