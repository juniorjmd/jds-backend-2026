<?php
declare(strict_types=1);

use App\Modules\Ventas\VentasController;

return [
    'ASIGNAR_PAGOS_DOCUMENTOS' => [VentasController::class, 'assignDocumentPayments'],
    'ASIGNAR_PAGOS_DOCUMENTOS_COMPRA_CREDITO' => [VentasController::class, 'assignPurchaseCreditPayments'],
    'ASIGNAR_PAGOS_DOCUMENTOS_COMPRA_CREDITO_EDICION' => [VentasController::class, 'updatePurchaseCreditPayments'],
    'ASIGNAR_PAGOS_DOCUMENTOS_CREDITO' => [VentasController::class, 'assignSalesCreditPayments'],
    'insertar_producto_venta' => [VentasController::class, 'insertSaleProduct'],
];
