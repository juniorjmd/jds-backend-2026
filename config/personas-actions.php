<?php
declare(strict_types=1);

use App\Modules\Personas\PersonasController;

return [
    'BUSCAR_ODOO_TITULO_PERSONA' => [PersonasController::class, 'searchOdooPersonTitle'],
    'GET_MAESTROS_CLIENTES' => [PersonasController::class, 'getClientMasters'],
    'BUSCAR_ODOO_TIPO_ID' => [PersonasController::class, 'searchLegacyCatalog'],
    'BUSCAR_ODOO_PAIS' => [PersonasController::class, 'searchLegacyCatalog'],
    'BUSCAR_ODOO_DEP' => [PersonasController::class, 'searchLegacyCatalog'],
    'BUSCAR_ODOO_CIUDAD' => [PersonasController::class, 'searchLegacyCatalog'],
    'BUSCAR_ODOO_TIPO_COMPANIA' => [PersonasController::class, 'searchLegacyCatalog'],
    'BUSCAR_ODOO_CATEGORIAS' => [PersonasController::class, 'searchLegacyCatalog'],
    'BUSCAR_ODOO_CATEGORIAS_PRD' => [PersonasController::class, 'searchLegacyCatalog'],
    'BUSCAR_ODOO_CLIENTES' => [PersonasController::class, 'searchLegacyClients'],
    'CREAR_CLIENTE_NUEVO_ODOO' => [PersonasController::class, 'createLegacyClient'],
    'ACTUALIZAR_CLIENTE_ODOO' => [PersonasController::class, 'updateLegacyClient'],
    'CREAR_CLIENTE_ODOO_A_CONTROL' => [PersonasController::class, 'syncLegacyClientToControl'],
    'CREAR_CLIENTE_NUEVO_ODOO_PLUS_DOC' => [PersonasController::class, 'createLegacyClientAndAssignDocument'],
];
