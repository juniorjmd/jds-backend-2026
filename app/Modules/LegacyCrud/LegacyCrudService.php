<?php
declare(strict_types=1);

namespace App\Modules\LegacyCrud;

use App\Core\Http\Request;
use App\Modules\Auth\AuthContext;
use RuntimeException;

final class LegacyCrudService
{
    public function __construct(
        private Request $request,
        private LegacyCrudRepository $repository,
        private AuthContext $authContext
    ) {}

    public function select(): array
    {
        $this->requireUser();
        $this->assertStockTableNotDirectlyReadable($this->table());
        $limit = $this->normalizeLimit($this->request->input('_limit'));
        $offset = $this->normalizeOffset($this->request->input('_offset'), $limit);
        $rows = $this->repository->select(
            table: $this->table(),
            columns: $this->columns(),
            where: $this->normalizeWhere($this->request->input('_where', [])),
            orderBy: $this->normalizeOrderBy($this->request->input('_orderBy', [])),
            limit: $limit,
            offset: $offset
        );

        return $this->formatRows($rows);
    }

    public function selectByLoggedUser(): array
    {
        $context = $this->requireUser();
        $this->assertStockTableNotDirectlyReadable($this->table());
        $column = (string) $this->request->input('_columnaUsuario', 'usuario');
        $where = $this->normalizeWhere($this->request->input('_where', []));
        $where[] = [
            'columna' => $column,
            'tipocomp' => '=',
            'dato' => (int) ($context['full_user']['ID'] ?? 0),
        ];

        $limit = $this->normalizeLimit($this->request->input('_limit'));
        $offset = $this->normalizeOffset($this->request->input('_offset'), $limit);
        $rows = $this->repository->select(
            table: $this->table(),
            columns: $this->columns(),
            where: $where,
            orderBy: $this->normalizeOrderBy($this->request->input('_orderBy', [])),
            limit: $limit,
            offset: $offset
        );

        return $this->formatRows($rows);
    }

    public function selectMany(): array
    {
        $this->requireUser();
        $tables = $this->request->input('_tablas', []);
        if (!is_array($tables) || $tables === []) {
            throw new RuntimeException('Debe enviar _tablas');
        }

        $results = [];
        foreach ($tables as $table) {
            $tableName = (string) $table;
            $this->assertStockTableNotDirectlyReadable($tableName);
            $results[] = $this->repository->select($tableName);
        }

        return [
            'records' => $results,
            'count' => count($results),
        ];
    }

    public function insert(): array
    {
        $this->requireUser();
        $this->assertStockTableNotDirectlyWritable($this->table());
        return $this->repository->insert($this->table(), $this->normalizeArrayData($this->request->input('_arraydatos', [])));
    }

    public function update(): array
    {
        $this->requireUser();
        $this->assertStockTableNotDirectlyWritable($this->table());
        return $this->repository->update(
            $this->table(),
            $this->normalizeArrayData($this->request->input('_arraydatos', [])),
            $this->normalizeWhere($this->request->input('_where', []))
        );
    }

    public function delete(): array
    {
        $this->requireUser();
        $this->assertStockTableNotDirectlyWritable($this->table());
        return $this->repository->delete(
            $this->table(),
            $this->normalizeWhere($this->request->input('_where', []))
        );
    }

    public function procedure(): array
    {
        $this->requireUser();
        $procedure = (string) $this->request->input('_procedure', '');
        if ($procedure === '') {
            throw new RuntimeException('Debe enviar _procedure');
        }

        $procedureName = $this->unqualifiedName($procedure);
        if (in_array($procedureName, [
            'sp_login',
            'sp_registrar_compra_bloqueada',
            'sp_aplicar_compra_idempotente',
            'sp_generar_movimientos_cuenta_inventario_compra',
        ], true)) {
            throw new RuntimeException('El procedimiento requiere su flujo autorizado', 403);
        }
        $blockedStockProcedures = [
            'sp_trasladar_producto',
            'sp_devolver_producto',
            'sp_devolver_producto_cotizacion',
            'sp_devolver_producto_devolucion',
            'sp_devolver_producto_nota_debito',
            'sp_facturar_orden_compra',
            'sp_cerrar_inventario_candidate_20261203',
        ];
        if (in_array($procedureName, $blockedStockProcedures, true)) {
            throw new RuntimeException(
                'El procedimiento modifica existencias y solo puede ejecutarse desde el flujo transaccional autorizado'
            );
        }

        $parameters = array_values($this->normalizeArrayData($this->request->input('_arraydatos', [])));
        if ($procedureName === 'sp_cerrar_inventario') {
            $context = $this->authContext->resolve($this->request, false, 'inventario_cerrar');
            if (($context['success'] ?? false) !== true) {
                throw new RuntimeException('Usuario no autorizado para cerrar inventarios');
            }

            $userId = (int) ($context['full_user']['ID'] ?? 0);
            if ($userId <= 0 || count($parameters) !== 7) {
                throw new RuntimeException('Parametros invalidos para cerrar el inventario');
            }

            $warehouseId = (int) ($parameters[1] ?? 0);
            $inventoryName = trim((string) ($parameters[2] ?? ''));
            $description = (string) ($parameters[3] ?? '');
            $inventoryType = (int) ($parameters[4] ?? 0);
            $requestId = trim((string) ($parameters[5] ?? ''));
            $items = json_decode((string) ($parameters[6] ?? ''), true);
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $requestId)
                || !is_array($items)
                || !in_array($inventoryType, [1, 2], true)
                || $inventoryName === '') {
                throw new RuntimeException('Payload invalido para cerrar el inventario');
            }

            $hasWarehouseAccess = false;
            foreach ($this->authContext->getUserWarehouseScopes($userId) as $scope) {
                if ((int) ($scope['idBodega'] ?? 0) === $warehouseId) {
                    $hasWarehouseAccess = true;
                    break;
                }
            }
            if (!$hasWarehouseAccess) {
                throw new RuntimeException('No tiene acceso a la bodega solicitada');
            }

            $normalizedItems = $this->normalizeInventoryCloseItems($items, $inventoryType);
            $hasNegativeAdjustment = $inventoryType === 2
                && array_filter(
                    $normalizedItems,
                    static fn (array $item): bool => (float) $item['cantidad'] < 0
                ) !== [];
            if ($hasNegativeAdjustment) {
                if (trim($description) === '') {
                    throw new RuntimeException('Debe indicar el motivo de los ajustes negativos');
                }

                $adjustmentPermission = $this->authContext->resolve(
                    $this->request,
                    false,
                    'inventario_ajuste_negativo'
                );
                if (($adjustmentPermission['success'] ?? false) !== true) {
                    throw new RuntimeException('Usuario no autorizado para aplicar ajustes negativos');
                }
            }
            $pendingItems = $this->normalizeInventoryCloseItems(
                $this->repository->getPendingInventoryItems($userId, $warehouseId),
                $inventoryType
            );
            if ($pendingItems !== [] && $pendingItems !== $normalizedItems) {
                throw new RuntimeException('Los productos enviados no coinciden con la precarga de inventario');
            }

            $canonicalPayload = json_encode([
                'usuario' => $userId,
                'bodega' => $warehouseId,
                'nombre' => $inventoryName,
                'descripcion' => $description,
                'tipo' => $inventoryType,
                'items' => $normalizedItems,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $rows = $this->repository->executeInventoryCloseProcedure(
                'sp_cerrar_inventario_candidate_20261203',
                [
                    $requestId,
                    hash('sha256', $canonicalPayload, true),
                    $userId,
                    $warehouseId,
                    $inventoryName,
                    $description,
                    $inventoryType,
                ],
                $warehouseId
            );
        } else {
            $rows = $this->repository->executeProcedure($procedure, $parameters);
        }

        return $this->formatRows($rows);
    }

    private function normalizeInventoryCloseItems(array $items, int $inventoryType): array
    {
        $quantities = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new RuntimeException('Cada linea del inventario debe ser un objeto');
            }

            $productId = trim((string) ($item['cod_producto'] ?? $item['idProducto'] ?? $item['id_producto'] ?? ''));
            $rawQuantity = $item['cantidad'] ?? null;
            if ($productId === '' || !is_numeric($rawQuantity)) {
                throw new RuntimeException('Producto o cantidad invalida en el inventario');
            }

            $quantity = (float) $rawQuantity;
            if (!is_finite($quantity)
                || ($inventoryType === 1 && $quantity < 0)
                || ($inventoryType === 2 && $quantity === 0.0)
                || abs($quantity) > 99999999.99
                || abs(($quantity * 100) - round($quantity * 100)) >= 0.000001) {
                throw new RuntimeException('Cantidad invalida para el tipo de inventario');
            }

            $quantities[$productId] = ($quantities[$productId] ?? 0.0) + $quantity;
            if ($quantities[$productId] > 99999999.99) {
                throw new RuntimeException('Cantidad acumulada invalida para el inventario');
            }
        }

        ksort($quantities, SORT_STRING);
        $normalized = [];
        foreach ($quantities as $productId => $quantity) {
            if (($inventoryType === 2 && $quantity === 0.0)
                || abs($quantity) > 99999999.99) {
                throw new RuntimeException('Cantidad acumulada invalida para el inventario');
            }
            $normalized[] = [
                'producto' => $productId,
                'cantidad' => number_format($quantity, 2, '.', ''),
            ];
        }

        return $normalized;
    }

    public function insertSelect(): array
    {
        $this->requireUser();
        $this->assertStockTableNotDirectlyWritable($this->table());
        $source = (string) $this->request->input('_tablaSelect', '');
        $this->assertProtectedTable($source);
        $result = $this->repository->insertSelect(
            table: $this->table(),
            tableSelect: $source,
            data: $this->normalizeInsertSelectData($this->request->input('_arraydatos', [])),
            deleteBefore: $this->normalizeDeleteBefore($this->request->input('_deleteBefore', [])),
            where: $this->normalizeWhere($this->request->input('_where', []))
        );

        return [
            'message' => 'Insercion realizada correctamente',
            'affected' => (int) ($result['affected'] ?? 0),
            'deleted' => (int) ($result['deleted'] ?? 0),
        ];
    }

    public function assignUserProfile(): array
    {
        $payload = $this->request->input('_parametro', []);
        if (!is_array($payload)) {
            throw new RuntimeException('Debe enviar _parametro');
        }

        $profileId = (int) ($payload['perfil'] ?? 0);
        $userId = (int) ($payload['usuario'] ?? 0);

        if ($profileId <= 0 || $userId <= 0) {
            throw new RuntimeException('Debe enviar perfil y usuario válidos');
        }

        $rows = $this->repository->assignUserProfile($profileId, $userId);
        $result = $rows[0] ?? [];
        $code = (int) ($result['_result'] ?? 0);

        if ($code !== 100) {
            throw new RuntimeException((string) ($result['msg'] ?? 'No fue posible asignar el perfil al usuario'));
        }

        return [
            'message' => (string) ($result['msg'] ?? 'Perfil asignado correctamente'),
            'result' => $result,
        ];
    }

    public function boxesByUser(): array
    {
        $userId = (int) $this->request->input('_usuario', 0);
        if ($userId <= 0) {
            throw new RuntimeException('Debe enviar _usuario');
        }

        $rows = $this->repository->listBoxesByUser($userId);
        $boxes = array_map(static function (array $row): array {
            $row['asignada'] = (bool) ($row['asignada'] ?? false);
            return $row;
        }, $rows);

        return [
            'boxes' => $boxes,
            'count' => count($boxes),
        ];
    }

    public function assignBoxesToUser(): array
    {
        $userId = (int) $this->request->input('_idUsuario', 0);
        $boxIds = $this->normalizeIntegerArray($this->request->input('_cajas', []));

        if ($userId <= 0) {
            throw new RuntimeException('Debe enviar _idUsuario');
        }

        $result = $this->repository->replaceUserBoxes($userId, $boxIds);

        return [
            'message' => 'Cajas asignadas correctamente',
            'assignedBoxIds' => $boxIds,
            'inserted' => (int) ($result['inserted'] ?? 0),
            'deleted' => (int) ($result['deleted'] ?? 0),
        ];
    }

    public function searchStockLocations(): array
    {
        $warehouses = $this->decodeWarehouseObjects($this->repository->activeWarehouses());
        $establishments = $this->repository->establishmentsWarehouseAssignments();

        if ((bool) $this->request->input('_principal', false) === true) {
            $locations = $this->mapAssignments(
                warehouses: $warehouses,
                establishments: $establishments,
                column: 'idAuxiliar',
                type: 'PRINCIPAL'
            );

            return ['locations' => $locations, 'count' => count($locations)];
        }

        if ((bool) $this->request->input('_fisicas', false) === true && $this->request->input('_id_principal') === null) {
            $locations = $this->mapAssignments(
                warehouses: $warehouses,
                establishments: $establishments,
                column: 'idBodegaStock',
                type: 'FISICA'
            );

            return ['locations' => $locations, 'count' => count($locations)];
        }

        if ((bool) $this->request->input('_virtual', false) === true) {
            $locations = $this->mapAssignments(
                warehouses: $warehouses,
                establishments: $establishments,
                column: 'idBodegaVitual',
                type: 'VIRTUAL'
            );

            return ['locations' => $locations, 'count' => count($locations)];
        }

        if ($this->request->input('_id_principal') !== null) {
            $principalId = (int) $this->request->input('_id_principal', 0);
            if ($principalId <= 0) {
                throw new RuntimeException('Debe enviar _id_principal');
            }

            $locationIds = [];
            foreach ($establishments as $establishment) {
                if ((int) ($establishment['idAuxiliar'] ?? 0) !== $principalId) {
                    continue;
                }

                if ((bool) $this->request->input('_existencia', false) === true) {
                    $locationIds[] = (int) ($establishment['estockExistencia'] ?? 0);
                } else {
                    $locationIds[] = (int) ($establishment['idBodegaStock'] ?? 0);
                    $locationIds[] = (int) ($establishment['idBodegaVitual'] ?? 0);
                }
            }

            $locationIds = array_values(array_unique(array_filter($locationIds)));
            $locations = array_values(array_filter($warehouses, static fn (array $warehouse) => in_array((int) ($warehouse['id'] ?? 0), $locationIds, true)));

            return ['locations' => $locations, 'count' => count($locations)];
        }

        return [
            'locations' => $warehouses,
            'count' => count($warehouses),
        ];
    }

    private function formatRows(array $rows): array
    {
        $objectColumns = $this->normalizeStringArray($this->request->input('_obj', []));

        if ($objectColumns !== []) {
            foreach ($rows as &$row) {
                foreach ($objectColumns as $column) {
                    if (!array_key_exists($column, $row) || !is_string($row[$column])) {
                        continue;
                    }

                    $decoded = json_decode($row[$column], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $row[$column] = $decoded;
                    }
                }
            }
            unset($row);
        }

        return [
            'records' => $rows,
            'count' => count($rows),
        ];
    }

    private function requireUser(): array
    {
        $context = $this->authContext->resolve($this->request);
        if (($context['success'] ?? false) !== true) {
            throw new RuntimeException((string) ($context['message'] ?? 'Usuario no autenticado'));
        }

        return $context;
    }

    private function assertStockTableNotDirectlyWritable(string $table): void
    {
        $this->assertProtectedTable($table);
        if (in_array(strtolower(trim($table)), [
            'inv_mst_producto_existencias',
            'vw_inv_mst_producto_existencias',
        ], true)) {
            throw new RuntimeException('Las existencias solo pueden modificarse mediante una operacion de inventario');
        }
    }

    private function assertStockTableNotDirectlyReadable(string $table): void
    {
        $this->assertProtectedTable($table);
        if (in_array(strtolower(trim($table)), [
            'inv_mst_producto_existencias',
            'vw_inv_mst_producto_existencias',
        ], true)) {
            throw new RuntimeException('Consulte existencias mediante una operacion de inventario autorizada');
        }
    }

    private function assertProtectedTable(string $table): void
    {
        if (in_array($this->unqualifiedName($table), [
            'session', 'vw_session', 'documentos_compra_aplicaciones', 'documentos_compra_ediciones',
        ], true)) {
            throw new RuntimeException('El objeto requiere su flujo autorizado', 403);
        }
    }

    private function unqualifiedName(string $identifier): string
    {
        $parts = explode('.', strtolower(trim($identifier)));
        return $parts[count($parts) - 1];
    }

    private function table(): string
    {
        $table = (string) $this->request->input('_tabla', '');
        if ($table === '') {
            throw new RuntimeException('Debe enviar _tabla');
        }

        return $table;
    }

    private function columns(): array
    {
        $columns = $this->request->input('_columnas', ['*']);
        if (!is_array($columns) || $columns === []) {
            return ['*'];
        }

        return array_map(fn (mixed $column) => (string) $column, $columns);
    }

    private function normalizeWhere(mixed $where): array
    {
        return is_array($where) ? $where : [];
    }

    private function normalizeOrderBy(mixed $orderBy): array
    {
        return is_array($orderBy) ? $orderBy : [];
    }

    private function normalizeLimit(mixed $limit): ?int
    {
        if (is_array($limit)) {
            return null;
        }

        if ($limit === null || $limit === '') {
            return null;
        }

        $value = (int) $limit;
        return $value > 0 ? $value : null;
    }

    private function normalizeOffset(mixed $offset, ?int $limit): ?int
    {
        if ($offset === null || $offset === '') {
            return null;
        }

        if ($limit === null || $limit <= 0 || is_array($offset) || !is_scalar($offset)) {
            throw new RuntimeException('_offset requiere un _limit positivo');
        }

        $rawOffset = (string) $offset;
        if (!preg_match('/^(0|[1-9][0-9]*)$/', $rawOffset)) {
            throw new RuntimeException('_offset debe ser un entero no negativo');
        }

        $value = filter_var($rawOffset, FILTER_VALIDATE_INT);
        if ($value === false || $value < 0) {
            throw new RuntimeException('_offset debe ser un entero no negativo');
        }

        return $value;
    }

    private function normalizeArrayData(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }

        $context = null;
        $normalized = [];

        foreach ($payload as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }

            $normalized[$key] = $this->normalizeValue($value, $context);
        }

        return $normalized;
    }

    private function normalizeValue(mixed $value, ?array &$context): mixed
    {
        if ($value === 'USUARIO_LOGUEADO') {
            $context ??= $this->requireUser();
            return (int) ($context['full_user']['ID'] ?? 0);
        }

        if (is_array($value) && count($value) === 2 && ($value[1] ?? null) === 'tabla') {
            return $value[0] ?? null;
        }

        if (is_array($value) && count($value) === 2) {
            return $value[0] ?? null;
        }

        return $value;
    }

    private function normalizeStringArray(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (mixed $value) => is_string($value) ? $value : '',
            $payload
        )));
    }

    private function normalizeDeleteBefore(mixed $payload): array
    {
        return is_array($payload) ? $payload : [];
    }

    private function normalizeIntegerArray(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $value) => (int) $value,
            $payload
        )));
    }

    private function normalizeInsertSelectData(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }

        $context = null;
        $normalized = [];

        foreach ($payload as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }

            if (is_array($value) && count($value) === 2 && ($value[1] ?? null) === 'tabla') {
                $normalized[$key] = [
                    'mode' => 'column',
                    'value' => (string) ($value[0] ?? ''),
                ];
                continue;
            }

            $normalized[$key] = [
                'mode' => 'value',
                'value' => $this->normalizeValue($value, $context),
            ];
        }

        return $normalized;
    }

    private function decodeWarehouseObjects(array $rows): array
    {
        return array_map(static function (array $row): array {
            if (isset($row['obj']) && is_string($row['obj'])) {
                $decoded = json_decode($row['obj'], true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $row = array_merge($row, $decoded);
                }
            }

            return $row;
        }, $rows);
    }

    private function mapAssignments(array $warehouses, array $establishments, string $column, string $type): array
    {
        return array_map(static function (array $warehouse) use ($establishments, $column, $type): array {
            $warehouseId = (int) ($warehouse['id'] ?? 0);
            $warehouse['asignado'] = 'NO';
            $warehouse['idEsta'] = 0;
            $warehouse['nombreEsta'] = '';
            $warehouse['tipLocacion'] = $type;

            foreach ($establishments as $establishment) {
                if ((int) ($establishment[$column] ?? 0) !== $warehouseId) {
                    continue;
                }

                $warehouse['asignado'] = 'SI';
                $warehouse['idEsta'] = (int) ($establishment['id'] ?? 0);
                $warehouse['nombreEsta'] = (string) ($establishment['nombre'] ?? '');
                break;
            }

            return $warehouse;
        }, $warehouses);
    }
}
