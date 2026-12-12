<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

class InventarioTransferFakeRepository extends \App\Modules\Inventario\Repositories\InventarioRepository
{
    public array $stock = [1 => ['P1' => 100.0], 2 => ['P1' => 20.0]];
    public array $warehouseScopes = [
        ['idEstablecimiento' => 1, 'idBodega' => 1],
        ['idEstablecimiento' => 1, 'idBodega' => 2],
    ];
    public array $transfers = [];
    public array $items = [];
    public array $history = [];
    public int $detailReads = 0;
    private int $nextId = 1;
    private ?array $snapshot = null;

    public function getWarehouses(): array
    {
        return [
            ['obj' => json_encode(['id' => 1])],
            ['obj' => json_encode(['id' => 2])],
        ];
    }

    public function isActiveProduct(string $productId): bool { return $productId === 'P1'; }
    public function getProductRowById(string $productId): ?array
    {
        return $productId === 'P1' ? ['id' => 'P1', 'tipo_producto' => '1'] : null;
    }
    public function lockActiveProduct(string $productId): bool { return $this->isActiveProduct($productId); }
    public function lockActiveWarehouse(int $warehouseId): bool { return in_array($warehouseId, [1, 2], true); }

    public function getTransferByRequestId(string $requestId): ?array
    {
        foreach ($this->transfers as $transfer) {
            if ($transfer['request_id'] === $requestId) {
                return $transfer;
            }
        }
        return null;
    }

    public function beginTransactionInternal(): bool
    {
        $this->snapshot = [$this->stock, $this->transfers, $this->items, $this->history, $this->nextId];
        return true;
    }

    public function commitInternal(): bool { $this->snapshot = null; return true; }

    public function rollBackInternal(): bool
    {
        if ($this->snapshot !== null) {
            [$this->stock, $this->transfers, $this->items, $this->history, $this->nextId] = $this->snapshot;
            $this->snapshot = null;
        }
        return true;
    }

    public function insertTransfer(array $data): int
    {
        $id = $this->nextId++;
        $this->transfers[$id] = [
            'id' => $id,
            'numero' => $data['numero'],
            'id_bodega_origen' => $data['origen'],
            'id_bodega_destino' => $data['destino'],
            'descripcion' => $data['descripcion'],
            'observaciones' => $data['observaciones'],
            'estado' => $data['estado'],
            'request_id' => $data['requestId'],
            'usuario_creacion' => $data['usuario'],
        ];
        return $id;
    }

    public function setTransferNumber(int $id, string $number): void { $this->transfers[$id]['numero'] = $number; }
    public function insertTransferDetails(int $id, array $items): void { $this->items[$id] = $items; }
    public function updateDraftTransfer(int $id, string $description, string $observations): void
    {
        $this->transfers[$id]['descripcion'] = $description;
        $this->transfers[$id]['observaciones'] = $observations;
        $this->items[$id] = [];
    }
    public function getTransferHistory(int $id): array { return $this->history[$id] ?? []; }
    public function getTransfer(int $id, bool $lock = false): ?array { return $this->transfers[$id] ?? null; }
    public function getTransferDetails(int $id): array
    {
        $this->detailReads++;
        return array_map(static fn (array $item): array => $item + ['nombre' => 'Producto'], $this->items[$id] ?? []);
    }
    public function recordTransferState(int $id, ?string $previous, string $next, int $userId, string $observations = ''): void
    {
        $this->history[$id][] = ['estado_anterior' => $previous, 'estado_nuevo' => $next, 'usuario' => $userId, 'fecha' => 'now'];
    }
    public function updateTransferState(int $id, string $state, string $actorColumn, int $userId): void
    {
        $this->transfers[$id]['estado'] = $state;
        $this->transfers[$id][$actorColumn] = $userId;
    }
    public function lockProductExistence(string $productId, int $warehouseId): ?array
    {
        return isset($this->stock[$warehouseId][$productId])
            ? ['cant_actual' => $this->stock[$warehouseId][$productId]]
            : null;
    }
    public function dispatchTransferStock(string $productId, int $warehouseId, float $quantity, int $userId): bool
    {
        if (($this->stock[$warehouseId][$productId] ?? 0) < $quantity) {
            return false;
        }
        $this->stock[$warehouseId][$productId] -= $quantity;
        return true;
    }
    public function ensureProductExistence(string $productId, int $warehouseId): void
    {
        $this->stock[$warehouseId][$productId] ??= 0.0;
    }
    public function receiveTransferStock(string $productId, int $warehouseId, float $quantity, int $userId): bool
    {
        $this->stock[$warehouseId][$productId] += $quantity;
        return true;
    }
    public function updateDraftTransferState(int $id, string $state): void { $this->transfers[$id]['estado'] = $state; }
    public function listTransfers(array $filters, array $authorizedScopes = []): array
    {
        $authorized = array_fill_keys(
            array_map(static fn (array $scope): int => (int) ($scope['idBodega'] ?? 0), $authorizedScopes),
            true
        );

        return array_values(array_filter(
            $this->transfers,
            static fn (array $transfer): bool => isset($authorized[(int) $transfer['id_bodega_origen']])
                || isset($authorized[(int) $transfer['id_bodega_destino']])
        ));
    }
}

$auth = new class {
    public bool $inventoryAuthorized = true;
    public array $scopes = [
        ['idEstablecimiento' => 1, 'idBodega' => 1],
        ['idEstablecimiento' => 1, 'idBodega' => 2],
    ];

    public function resolve($request, bool $useRequestInvoker = true, ?string $requiredResource = null): array
    {
        if ($requiredResource !== null && !$this->inventoryAuthorized) {
            return ['success' => false];
        }

        return [
            'success' => true,
            'compact_user' => [
                'id' => 7,
                'nombre' => 'tester',
                'permisos' => [['nombre_recurso' => 'Inventarios', 'direccion' => ['/home/admin/inventarios']]],
            ],
        ];
    }

    public function getUserWarehouseScopes(int $userId): array
    {
        return $this->scopes;
    }
};
$repository = new InventarioTransferFakeRepository();
$service = new \App\Modules\Inventario\Services\InventarioService(
    new \App\Core\Http\Request('POST', [], [], [], []),
    $auth,
    $repository
);
$payload = [
    'id_bodega_origen' => 1,
    'id_bodega_destino' => 2,
    'descripcion' => 'Reposicion',
    'observaciones' => '',
    'request_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
    'items' => [['idProducto' => 'P1', 'cantidad' => 30]],
];

$auth->inventoryAuthorized = false;
try {
    $service->createWarehouseTransferDraft($payload);
    throw new RuntimeException('Inventory resource permission must be required');
} catch (Exception $exception) {
    if ($exception->getMessage() === 'Inventory resource permission must be required') {
        throw $exception;
    }
}
$auth->inventoryAuthorized = true;
$auth->scopes = [
    ['idEstablecimiento' => 1, 'idBodega' => 1],
    ['idEstablecimiento' => 2, 'idBodega' => 2],
];

$draft = $service->createWarehouseTransferDraft($payload)['transfer'];
if ($draft['estado'] !== 'BORRADOR' || $repository->stock[1]['P1'] !== 100.0 || $repository->stock[2]['P1'] !== 20.0) {
    throw new RuntimeException('Cross-establishment draft creation must not change stock');
}

$mismatchedRequest = $payload;
$mismatchedRequest['descripcion'] = 'Contenido diferente';
try {
    $service->createWarehouseTransferDraft($mismatchedRequest);
    throw new RuntimeException('A request_id reused with incompatible data must be rejected');
} catch (Exception $exception) {
    if ($exception->getMessage() === 'A request_id reused with incompatible data must be rejected') {
        throw $exception;
    }
}

$detailReadsBeforeDeniedAccess = $repository->detailReads;
$auth->scopes = [['idEstablecimiento' => 1, 'idBodega' => 1]];
$visibleFromSource = $service->getWarehouseTransfer((int) $draft['id'])['transfer'];
if ((int) $visibleFromSource['id'] !== (int) $draft['id']) {
    throw new RuntimeException('A user authorized for either endpoint must see transfer details');
}
if ($repository->detailReads <= $detailReadsBeforeDeniedAccess) {
    throw new RuntimeException('Authorized transfer details should be loaded');
}
$auth->scopes = [];
try {
    $service->getWarehouseTransfer((int) $draft['id']);
    throw new RuntimeException('A user without access to either endpoint must not retrieve transfer details');
} catch (Exception $exception) {
    if ($exception->getMessage() === 'A user without access to either endpoint must not retrieve transfer details') {
        throw $exception;
    }
}

$dispatchPayload = [
    'descripcion' => 'Reposicion urgente',
    'observaciones' => 'Conteo confirmado',
    'items' => [['idProducto' => 'P1', 'cantidad' => 25]],
];
$auth->scopes = [['idEstablecimiento' => 1, 'idBodega' => 1]];
$inTransit = $service->dispatchWarehouseTransfer((int) $draft['id'], $dispatchPayload)['transfer'];
if ($inTransit['estado'] !== 'EN_TRANSITO' || $repository->stock[1]['P1'] !== 75.0 || $repository->stock[2]['P1'] !== 20.0) {
    throw new RuntimeException('Source authorization must allow dispatch without destination authorization');
}
$service->dispatchWarehouseTransfer((int) $draft['id'], [
    'descripcion' => 'Changed after dispatch',
    'items' => [['idProducto' => 'P1', 'cantidad' => 99]],
]);
if ($repository->stock[1]['P1'] !== 75.0 || (float) $repository->items[$draft['id']][0]['cantidad'] !== 25.0) {
    throw new RuntimeException('Repeated dispatch must not replace dispatched details or subtract stock twice');
}
$auth->scopes = [['idEstablecimiento' => 2, 'idBodega' => 2]];
$pendingTransfers = $service->listWarehouseTransfers(['estado' => 'EN_TRANSITO'])['transfers'];
if (count($pendingTransfers) !== 1 || $pendingTransfers[0]['estado'] !== 'EN_TRANSITO') {
    throw new RuntimeException('Destination-authorized users must list pending receipts');
}
$received = $service->receiveWarehouseTransfer((int) $draft['id'])['transfer'];
if ($received['estado'] !== 'RECIBIDO' || $repository->stock[1]['P1'] !== 75.0 || $repository->stock[2]['P1'] !== 45.0) {
    throw new RuntimeException('Destination authorization must allow receipt without source authorization');
}
$service->receiveWarehouseTransfer((int) $draft['id']);
if ($repository->stock[2]['P1'] !== 45.0) {
    throw new RuntimeException('Repeated receipt must not duplicate stock');
}

$tooMuch = $payload;
$auth->scopes = [
    ['idEstablecimiento' => 1, 'idBodega' => 1],
    ['idEstablecimiento' => 2, 'idBodega' => 2],
];
$tooMuch['request_id'] = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
$tooMuch['items'] = [['idProducto' => 'P1', 'cantidad' => 100]];
$failedDraft = $service->createWarehouseTransferDraft($tooMuch)['transfer'];
try {
    $service->dispatchWarehouseTransfer((int) $failedDraft['id']);
    throw new RuntimeException('Dispatch should reject insufficient stock');
} catch (Exception $exception) {
    if ($exception->getMessage() === 'Dispatch should reject insufficient stock') {
        throw $exception;
    }
}
if ($repository->stock[1]['P1'] !== 75.0 || $repository->transfers[$failedDraft['id']]['estado'] !== 'BORRADOR') {
    throw new RuntimeException('Failed dispatch must roll back stock and retain draft state');
}

$invalidPrecision = $payload;
$invalidPrecision['request_id'] = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
$invalidPrecision['items'] = [['idProducto' => 'P1', 'cantidad' => 1.234]];
try {
    $service->createWarehouseTransferDraft($invalidPrecision);
    throw new RuntimeException('Transfer quantities with more than two decimals must be rejected');
} catch (Exception $exception) {
    if ($exception->getMessage() === 'Transfer quantities with more than two decimals must be rejected') {
        throw $exception;
    }
}

echo "Warehouse transfer lifecycle unit checks passed.\n";
