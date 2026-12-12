<?php
declare(strict_types=1);

use App\Core\Database\ConnectionFactory;
use App\Core\Http\Request;
use App\Core\Tenancy\TenantRegistry;
use App\Core\Tenancy\TenantResolver;

require_once __DIR__ . '/../../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(dirname(__DIR__, 2));
$dotenv->safeLoad();

$registry = TenantRegistry::fromEnvironment();
$functionalTenant = $registry->find('empresa-funcional');
if ($functionalTenant === null
    || $functionalTenant->databaseHost() !== '127.0.0.1'
    || $functionalTenant->databasePort() !== 3307
    || $functionalTenant->databaseName() !== 'jds_carwash_test') {
    fwrite(STDERR, "FAIL: refusing to run outside the isolated functional QA tenant.\n");
    exit(1);
}

$apiUrl = 'http://jds-carwash.test:8081';
$apiParts = parse_url($apiUrl);
if (($apiParts['scheme'] ?? '') !== 'http'
    || ($apiParts['host'] ?? '') !== 'jds-carwash.test'
    || (int) ($apiParts['port'] ?? 0) !== 8081
    || ($apiParts['path'] ?? '') !== '') {
    fwrite(STDERR, "FAIL: API base URL must be the functional WAMP QA VirtualHost.\n");
    exit(1);
}

function phase31Assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function phase31Uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);

    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-'
        . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

function phase31VerifyWampApi(string $baseUrl): void
{
    $handle = curl_init($baseUrl . '/api/');
    if ($handle === false) {
        throw new RuntimeException('Could not initialize the WAMP API preflight.');
    }

    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Origin: http://jds-carwash.test:8081',
        ],
        CURLOPT_POSTFIELDS => json_encode(['action' => 'PING'], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
    ]);

    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    if (!is_string($body)) {
        throw new RuntimeException('The WAMP API preflight request failed.');
    }

    $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if ($status !== 200 || ($response['data']['pong'] ?? false) !== true) {
        throw new RuntimeException('The WAMP API preflight did not return the expected tenant-safe ping.');
    }
}

function phase31ApiRequest(string $baseUrl, string $method, array $payload, ?string $token): array
{
    $headers = [
        'Content-Type: application/json',
        'Origin: http://jds-carwash.test:8081',
    ];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $handle = curl_init($baseUrl . '/api/inventario/' . $method);
    if ($handle === false) {
        throw new RuntimeException('Could not initialize the local API client.');
    }

    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
    ]);

    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);

    if ($body === false) {
        throw new RuntimeException('Local API request failed: ' . $error);
    }

    $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

    return ['status' => $status, 'body' => $decoded];
}

function phase31Insert(PDO $db, string $sql, array $parameters = []): int
{
    $statement = $db->prepare($sql);
    $statement->execute($parameters);

    return (int) $db->lastInsertId();
}

function phase31DeleteIds(PDO $db, string $table, string $column, array $ids): void
{
    if ($ids === []) {
        return;
    }

    $placeholders = [];
    $parameters = [];
    foreach (array_values($ids) as $index => $id) {
        $key = 'id_' . $index;
        $placeholders[] = ':' . $key;
        $parameters[$key] = $id;
    }

    $statement = $db->prepare(
        'DELETE FROM `' . $table . '` WHERE `' . $column . '` IN (' . implode(', ', $placeholders) . ')'
    );
    $statement->execute($parameters);
}

function phase31CreateUser(
    PDO $db,
    array &$fixtureIds,
    string $prefix,
    string $role,
    int $activeStateId,
    array $resourceIds,
    array $permissions
): array {
    $name = $prefix . ' ' . $role;
    $personId = phase31Insert(
        $db,
        'INSERT INTO mst_per_clientes (
            numIdentificacion, nombre, email, sec_nombre, apellido, sec_apellido,
            usuario_creacion, fecha_creacion, estado
         ) VALUES (:identificacion, :nombre, :email, :sec_nombre, :apellido, :sec_apellido, 0, NOW(), :estado)',
        [
            'identificacion' => $prefix . '-' . $role,
            'nombre' => $name,
            'email' => strtolower($prefix . '-' . $role) . '@example.invalid',
            'sec_nombre' => '',
            'apellido' => 'Fixture',
            'sec_apellido' => '',
            'estado' => $activeStateId,
        ]
    );
    $fixtureIds['people'][] = $personId;

    $profileId = phase31Insert(
        $db,
        'INSERT INTO perfiles (Perf_Nombre, estado) VALUES (:nombre, 1)',
        ['nombre' => $prefix . '-' . $role]
    );
    $fixtureIds['profiles'][] = $profileId;

    $userId = phase31Insert(
        $db,
        'INSERT INTO usuarios (
            Login, estado, usr_registro, Fecha_Registro, pass, change_pass,
            idPersona, Nombre1, Apellido1
         ) VALUES (:login, :estado, 0, :fecha, :pass, 0, :persona, :nombre, :apellido)',
        [
            'login' => strtolower($prefix . '-' . $role),
            'estado' => 'A',
            'fecha' => date('Y-m-d H:i:s'),
            'pass' => random_bytes(20),
            'persona' => $personId,
            'nombre' => $name,
            'apellido' => 'Fixture',
        ]
    );
    $fixtureIds['users'][] = $userId;

    $db->prepare(
        'INSERT INTO perfil_usuario (id_perfil, id_usuario) VALUES (:perfil, :usuario)'
    )->execute(['perfil' => $profileId, 'usuario' => $userId]);

    foreach ($permissions as $permission) {
        $db->prepare(
            'INSERT INTO perfil_recurso (id_perfil, id_recurso, estado) VALUES (:perfil, :recurso, :estado)'
        )->execute([
            'perfil' => $profileId,
            'recurso' => $resourceIds[$permission],
            'estado' => (string) $activeStateId,
        ]);
    }

    $token = bin2hex(random_bytes(32));
    $fixtureIds['tokens'][] = $token;
    $db->prepare(
        'INSERT INTO `session` (nombre, estado, usuario, `key`, fecha_hora_ini)
         VALUES (:nombre, :estado, :usuario, :token, NOW())'
    )->execute([
        'nombre' => $name,
        'estado' => $activeStateId,
        'usuario' => $userId,
        'token' => $token,
    ]);

    return ['id' => $userId, 'token' => $token];
}

function phase31Cleanup(PDO $db, array $fixtureIds): void
{
    $transferIds = [];
    if ($fixtureIds['requests'] !== []) {
        $placeholders = [];
        $parameters = [];
        foreach ($fixtureIds['requests'] as $index => $requestId) {
            $key = 'request_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $requestId;
        }
        $statement = $db->prepare(
            'SELECT id FROM inv_traslado_bodegas WHERE request_id IN (' . implode(', ', $placeholders) . ')'
        );
        $statement->execute($parameters);
        $transferIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    if ($transferIds !== []) {
        phase31DeleteIds($db, 'inv_traslado_bodegas_detalle', 'id_traslado', $transferIds);
        phase31DeleteIds($db, 'inv_traslado_bodegas_historial', 'id_traslado', $transferIds);
        phase31DeleteIds($db, 'inv_traslado_bodegas', 'id', $transferIds);
    }

    if ($fixtureIds['tokens'] !== []) {
        $placeholders = [];
        $parameters = [];
        foreach ($fixtureIds['tokens'] as $index => $token) {
            $key = 'token_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $token;
        }
        $statement = $db->prepare(
            'DELETE FROM `session` WHERE `key` IN (' . implode(', ', $placeholders) . ')'
        );
        $statement->execute($parameters);
    }

    phase31DeleteIds($db, 'rel_usuario_bodegas', 'id_usuario', $fixtureIds['users']);
    phase31DeleteIds($db, 'perfil_usuario', 'id_usuario', $fixtureIds['users']);
    phase31DeleteIds($db, 'perfil_recurso', 'id_perfil', $fixtureIds['profiles']);
    phase31DeleteIds($db, 'usuarios', 'ID', $fixtureIds['users']);
    phase31DeleteIds($db, 'perfiles', 'id', $fixtureIds['profiles']);
    phase31DeleteIds($db, 'recurso', 'id', $fixtureIds['resources']);
    phase31DeleteIds($db, 'mst_per_clientes', 'id', $fixtureIds['people']);
    phase31DeleteIds($db, 'inv_mst_producto_existencias', 'id_bodega', $fixtureIds['warehouses']);
    if ($fixtureIds['products'] !== []) {
        $statement = $db->prepare(
            'DELETE FROM inv_mst_producto_existencias WHERE id_producto = :producto'
        );
        foreach ($fixtureIds['products'] as $productId) {
            $statement->execute(['producto' => $productId]);
        }
    }
    phase31DeleteIds($db, 'inv_mst_producto', 'id', $fixtureIds['products']);
    phase31DeleteIds($db, 'inv_categorias', 'id', $fixtureIds['categories']);
    phase31DeleteIds(
        $db,
        'establecimiento_medios_de_pago',
        'establecimiento',
        $fixtureIds['establishments']
    );
    phase31DeleteIds($db, 'establecimiento', 'id', $fixtureIds['establishments']);
    phase31DeleteIds($db, 'inv_bodegas', 'id', $fixtureIds['warehouses']);
    phase31DeleteIds($db, 'sucursales', 'id_suc', $fixtureIds['branches']);
    phase31DeleteIds($db, 'recurso_tipo', 'idtipoRecurso', $fixtureIds['resourceTypes']);
    phase31DeleteIds($db, 'estado_registro', 'id', $fixtureIds['states']);
}

$fixtureIds = [
    'branches' => [],
    'establishments' => [],
    'warehouses' => [],
    'products' => [],
    'categories' => [],
    'people' => [],
    'users' => [],
    'profiles' => [],
    'resources' => [],
    'resourceTypes' => [],
    'states' => [],
    'tokens' => [],
    'requests' => [],
];
$db = null;
$testFailure = null;
$prefix = 'P31' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 7));

try {
    $request = new Request(
        'GET',
        ['host' => 'jds-carwash.test:8081'],
        [],
        [],
        ['SOFDLA_TENANT_ID' => 'empresa-funcional']
    );
    $resolvedTenant = (new TenantResolver($registry))->resolve($request);
    $tenantContext = (new ConnectionFactory())->connect($resolvedTenant);
    $db = $tenantContext->connection();
    $identity = $db->query('SELECT DATABASE() AS db, @@port AS port, CURRENT_USER() AS account_name')->fetch();
    phase31Assert(
        $identity['db'] === 'jds_carwash_test'
            && (int) $identity['port'] === 3307
            && str_starts_with((string) $identity['account_name'], $functionalTenant->databaseUsername() . '@'),
        'Database identity preflight failed.'
    );
    phase31VerifyWampApi($apiUrl);

    $db->beginTransaction();
    $activeState = $db->query("SELECT id FROM estado_registro WHERE estado = 'A' ORDER BY id LIMIT 1")->fetchColumn();
    if ($activeState === false) {
        $idOneState = $db->query('SELECT id FROM estado_registro WHERE id = 1')->fetchColumn();
        phase31Assert($idOneState === false, 'Cannot seed active status id 1 because it is already occupied.');
        $db->exec("INSERT INTO estado_registro (id, estado, nombre_estado) VALUES (1, 'A', 'Activo')");
        $fixtureIds['states'][] = 1;
    }
    $activeStateId = (int) $db->query("SELECT GETIDESTADO('A')")->fetchColumn();
    phase31Assert(
        $activeStateId === 1,
        'The isolated database must use active state id 1 to match current inventory active-row checks.'
    );

    $resourceTypeId = phase31Insert(
        $db,
        'INSERT INTO recurso_tipo (nombre_recurso) VALUES (:nombre)',
        ['nombre' => $prefix]
    );
    $fixtureIds['resourceTypes'][] = $resourceTypeId;

    $permissionNames = [
        'inventario_traslados_crear',
        'inventario_traslados_editar',
        'inventario_traslados_cancelar',
        'inventario_traslados_despachar',
        'inventario_traslados_recibir',
        'inventario_traslados_consultar',
    ];
    $resourceIds = [];
    foreach ($permissionNames as $permissionName) {
        $resourceId = phase31Insert(
            $db,
            'INSERT INTO recurso (tipo_recurso, nombre_recurso, estado, padreId, display_nombre)
             VALUES (:tipo, :nombre, 1, 0, :display)',
            ['tipo' => $resourceTypeId, 'nombre' => $permissionName, 'display' => $permissionName]
        );
        $fixtureIds['resources'][] = $resourceId;
        $resourceIds[$permissionName] = $resourceId;
    }

    $manager = phase31CreateUser(
        $db,
        $fixtureIds,
        $prefix,
        'manager',
        $activeStateId,
        $resourceIds,
        ['inventario_traslados_crear', 'inventario_traslados_editar', 'inventario_traslados_cancelar', 'inventario_traslados_consultar']
    );
    $dispatcher = phase31CreateUser(
        $db,
        $fixtureIds,
        $prefix,
        'dispatcher',
        $activeStateId,
        $resourceIds,
        ['inventario_traslados_crear', 'inventario_traslados_despachar', 'inventario_traslados_consultar']
    );
    $receiver = phase31CreateUser(
        $db,
        $fixtureIds,
        $prefix,
        'receiver',
        $activeStateId,
        $resourceIds,
        ['inventario_traslados_recibir', 'inventario_traslados_consultar']
    );
    $outsider = phase31CreateUser(
        $db,
        $fixtureIds,
        $prefix,
        'outsider',
        $activeStateId,
        $resourceIds,
        ['inventario_traslados_consultar']
    );

    $branchIds = [];
    foreach (['source', 'target'] as $branchName) {
        $branchIds[$branchName] = phase31Insert(
            $db,
            'INSERT INTO sucursales (
                nombre_suc, nom_database, tel1, tel2, dir, mail, ciudad, descripcion,
                inventario, salidas, entradas, ventas, salidasimplicito, entradasimplicito,
                ventasimplicito, entradastemp, salidastemp, ventastemp
             ) VALUES (
                :nombre, :database, :tel1, :tel2, :dir, :mail, :ciudad, :descripcion,
                :inventario, :salidas, :entradas, :ventas, :salidasimplicito, :entradasimplicito,
                :ventasimplicito, :entradastemp, :salidastemp, :ventastemp
             )',
            [
                'nombre' => $prefix . '-' . $branchName,
                'database' => strtolower($prefix . '_' . $branchName),
                'tel1' => '0',
                'tel2' => '0',
                'dir' => 'synthetic fixture',
                'mail' => strtolower($prefix . '-' . $branchName) . '@example.invalid',
                'ciudad' => 'test',
                'descripcion' => 'synthetic fixture',
                'inventario' => '0',
                'salidas' => '0',
                'entradas' => '0',
                'ventas' => '0',
                'salidasimplicito' => '0',
                'entradasimplicito' => '0',
                'ventasimplicito' => '0',
                'entradastemp' => '0',
                'salidastemp' => '0',
                'ventastemp' => '0',
            ]
        );
        $fixtureIds['branches'][] = $branchIds[$branchName];
    }

    $warehouseIds = [];
    foreach (['source', 'target'] as $warehouseName) {
        $warehouseIds[$warehouseName] = phase31Insert(
            $db,
            'INSERT INTO inv_bodegas (nombre, descripcion, tipo, usuario_creacion, fecha_creacion, estado)
             VALUES (:nombre, :descripcion, 1, :usuario, NOW(), 1)',
            [
                'nombre' => $prefix . '-' . $warehouseName,
                'descripcion' => 'Synthetic Fase 3.1 authorization fixture',
                'usuario' => $manager['id'],
            ]
        );
        $fixtureIds['warehouses'][] = $warehouseIds[$warehouseName];
    }

    foreach (['source', 'target'] as $warehouseName) {
        $otherName = $warehouseName === 'source' ? 'target' : 'source';
        $fixtureIds['establishments'][] = phase31Insert(
            $db,
            'INSERT INTO establecimiento (
                nombre, descripcion, tipo, usuario_creacion, estado, idAuxiliar, nombreAuxiliar,
                idBodegaStock, idBodegaVitual, NameBodegaStock, NameBodegaVirtual,
                estockExistencia, NameBodegaExistencia, idSucursal, idRetefuenteCompra,
                idCCntCPagar, idCCntIvaCompra, idCCntCCobrar, idCCnttIvaVenta,
                idCCntCostoVenta, idCCntVenta, idCCntIngDifBonoRegalo, idCCntCajaGeneral,
                idRetefuenteVenta, idDescuentoCompra, idDescuentoVenta, tel1, tel2,
                direccion, pais, departamento, ciudad, nit, logo
             ) VALUES (
                :nombre, :descripcion, 1, :usuario, 1, 0, :auxiliar,
                :stock, :virtual, :stock_name, :virtual_name,
                0, :existence_name, :sucursal, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                "0", "0", "synthetic fixture", "Colombia", "test", "test", "", "synthetic"
             )',
            [
                'nombre' => $prefix . '-' . $warehouseName,
                'descripcion' => 'Synthetic establishment fixture',
                'usuario' => $manager['id'],
                'auxiliar' => 'Synthetic',
                'stock' => $warehouseIds[$warehouseName],
                'virtual' => $warehouseIds[$otherName],
                'stock_name' => $prefix . '-' . $warehouseName,
                'virtual_name' => 'Historical Odoo reference',
                'existence_name' => 'Synthetic',
                'sucursal' => $branchIds[$warehouseName],
            ]
        );
    }

    $establishments = $db->prepare(
        'SELECT idBodegaStock, idBodegaVitual, idSucursal
         FROM establecimiento
         WHERE idBodegaStock IN (:origen, :destino)
         ORDER BY idBodegaStock'
    );
    $establishments->execute([
        'origen' => $warehouseIds['source'],
        'destino' => $warehouseIds['target'],
    ]);
    $establishmentRows = $establishments->fetchAll();
    phase31Assert(
        count($establishmentRows) === 2
            && (int) $establishmentRows[0]['idSucursal'] !== (int) $establishmentRows[1]['idSucursal']
            && (int) $establishmentRows[0]['idBodegaStock'] === (int) $establishmentRows[1]['idBodegaVitual']
            && (int) $establishmentRows[1]['idBodegaStock'] === (int) $establishmentRows[0]['idBodegaVitual'],
        'Synthetic transfer locations did not model separate branches and historical virtual references.'
    );

    $productId = substr($prefix, 0, 7) . 'PRD';
    $fixtureIds['products'][] = $productId;
    $categoryId = phase31Insert(
        $db,
        'INSERT INTO inv_categorias (
            letra, nombre, descripcion, tipo, usuario_creacion, fecha_creacion, idCuentaContable
         ) VALUES (:letra, :nombre, :descripcion, 1, :usuario, NOW(), 0)',
        [
            'letra' => $prefix,
            'nombre' => $prefix . ' synthetic category',
            'descripcion' => 'Synthetic Fase 3.1 fixture category',
            'usuario' => $manager['id'],
        ]
    );
    $fixtureIds['categories'][] = $categoryId;
    $db->prepare(
        'INSERT INTO inv_mst_producto (
            id, usuario_creacion, idCategoria, idMarca, nombre, tipo_producto,
            precioVenta, porcent_iva, precioCompra, estado, fecha_creacion, cod_prd_externo
         ) VALUES (:id, :usuario, :categoria, 0, :nombre, "1", 10, 0, 1, 1, NOW(), :externo)'
    )->execute([
        'id' => $productId,
        'usuario' => $manager['id'],
        'categoria' => $categoryId,
        'nombre' => $prefix . ' synthetic physical item',
        'externo' => $prefix . '-external',
    ]);

    $db->prepare(
        'UPDATE inv_mst_producto_existencias
         SET cant_inicial = 10, cant_actual = 10, ult_mov = :movimiento, usuario_edicion = :usuario
         WHERE id_producto = :producto AND id_bodega = :bodega'
    )->execute([
        'movimiento' => 'Synthetic Fase 3.1 opening balance',
        'usuario' => $manager['id'],
        'producto' => $productId,
        'bodega' => $warehouseIds['source'],
    ]);

    foreach ([
        [$manager['id'], 'source'],
        [$manager['id'], 'target'],
        [$dispatcher['id'], 'source'],
        [$receiver['id'], 'target'],
    ] as [$userId, $warehouseName]) {
        $db->prepare(
            'INSERT INTO rel_usuario_bodegas (id_usuario, id_bodega, estado, creado_por)
             VALUES (:usuario, :bodega, 1, :creado_por)'
        )->execute([
            'usuario' => $userId,
            'bodega' => $warehouseIds[$warehouseName],
            'creado_por' => $manager['id'],
        ]);
    }
    $fixtureIds['requests'][] = phase31Uuid();
    $fixtureIds['requests'][] = phase31Uuid();
    $db->commit();

    $productCheck = $db->prepare(
        'SELECT p.estado, p.tipo_producto, v.id AS view_product_id
         FROM inv_mst_producto p
         LEFT JOIN vw_inv_mst_producto v ON v.id = p.id
         WHERE p.id = :producto'
    );
    $productCheck->execute(['producto' => $productId]);
    $localProduct = $productCheck->fetch();
    phase31Assert(
        $localProduct !== false
            && (int) $localProduct['estado'] === 1
            && (string) $localProduct['tipo_producto'] === '1'
            && (string) $localProduct['view_product_id'] === $productId,
        'Synthetic product preflight failed: ' . json_encode($localProduct, JSON_THROW_ON_ERROR)
    );

    $receiverProduct = phase31ApiRequest($apiUrl, 'getProductById', ['id_producto' => $productId], $receiver['token']);
    $receiverProductData = $receiverProduct['body']['data']['product'] ?? [];
    phase31Assert(
        $receiverProduct['status'] === 200
            && ($receiverProduct['body']['ok'] ?? false)
            && (string) ($receiverProductData['tipo_producto'] ?? '') === '1',
        'API product preflight did not return the active physical product.'
    );

    $ping = phase31ApiRequest($apiUrl, 'createWarehouseTransferDraft', [], null);
    phase31Assert($ping['status'] >= 400 && ($ping['body']['ok'] ?? true) === false, 'Unauthenticated transfer creation was not rejected.');
    echo "PASS: unauthenticated inventory endpoint denied\n";

    $blockedDraft = phase31ApiRequest($apiUrl, 'createWarehouseTransferDraft', [
        'id_bodega_origen' => $warehouseIds['source'],
        'id_bodega_destino' => $warehouseIds['target'],
        'request_id' => $fixtureIds['requests'][1],
        'descripcion' => 'Scope boundary test',
        'items' => [['idProducto' => $productId, 'cantidad' => 1]],
    ], $dispatcher['token']);
    phase31Assert($blockedDraft['status'] >= 400 && ($blockedDraft['body']['ok'] ?? true) === false, 'Single-warehouse user created a two-warehouse draft.');
    echo "PASS: draft creation requires authorization on both warehouses\n";

    $draftPayload = [
        'id_bodega_origen' => $warehouseIds['source'],
        'id_bodega_destino' => $warehouseIds['target'],
        'request_id' => $fixtureIds['requests'][0],
        'descripcion' => 'Cross-branch synthetic transfer',
        'items' => [['idProducto' => $productId, 'cantidad' => 3]],
        'id_usuario' => $outsider['id'],
    ];
    $created = phase31ApiRequest($apiUrl, 'createWarehouseTransferDraft', $draftPayload, $manager['token']);
    phase31Assert(
        $created['status'] === 200 && ($created['body']['ok'] ?? false),
        'Authorized manager could not create draft: '
            . (string) ($created['body']['error']['message'] ?? 'unexpected response')
    );
    $transfer = $created['body']['data']['transfer'] ?? [];
    $transferId = (int) ($transfer['id'] ?? 0);
    phase31Assert($transferId > 0 && (int) ($transfer['usuario_creacion'] ?? 0) === $manager['id'], 'Draft creator was not resolved from the authenticated session.');
    echo "PASS: authorized draft created across establishments without box assignments\n";

    $repeated = phase31ApiRequest($apiUrl, 'createWarehouseTransferDraft', $draftPayload, $manager['token']);
    phase31Assert(
        $repeated['status'] === 200
            && (int) ($repeated['body']['data']['transfer']['id'] ?? 0) === $transferId,
        'Same request_id and payload did not return the existing draft.'
    );
    $mismatch = $draftPayload;
    $mismatch['items'][0]['cantidad'] = 4;
    $mismatchResponse = phase31ApiRequest($apiUrl, 'createWarehouseTransferDraft', $mismatch, $manager['token']);
    phase31Assert($mismatchResponse['status'] >= 400 && ($mismatchResponse['body']['ok'] ?? true) === false, 'Incompatible request_id payload was accepted.');
    echo "PASS: transfer request idempotency and payload mismatch validation\n";

    $visibleExistences = $receiverProduct['body']['data']['product']['existencias'] ?? [];
    $visibleWarehouseIds = array_map(
        static fn (array $row): int => (int) ($row['id_bodega'] ?? $row['idBodega'] ?? 0),
        is_array($visibleExistences) ? $visibleExistences : []
    );
    phase31Assert(
        $visibleWarehouseIds === [$warehouseIds['target']],
        'Product detail exposed inventory outside the receiver warehouse scope.'
    );
    echo "PASS: general inventory detail is restricted to the receiver warehouse\n";

    $receiverDispatch = phase31ApiRequest($apiUrl, 'dispatchWarehouseTransfer', [
        'id_traslado' => $transferId,
    ], $receiver['token']);
    phase31Assert($receiverDispatch['status'] >= 400 && ($receiverDispatch['body']['ok'] ?? true) === false, 'Receiver was allowed to dispatch from an unauthorized source.');

    $dispatchPayload = [
        'id_traslado' => $transferId,
        'id_usuario' => $manager['id'],
        'descripcion' => 'Cross-branch synthetic transfer',
        'items' => [['idProducto' => $productId, 'cantidad' => 3]],
    ];
    $dispatched = phase31ApiRequest($apiUrl, 'dispatchWarehouseTransfer', $dispatchPayload, $dispatcher['token']);
    phase31Assert(
        $dispatched['status'] === 200
            && ($dispatched['body']['ok'] ?? false)
            && ($dispatched['body']['data']['transfer']['estado'] ?? '') === 'EN_TRANSITO'
            && (int) ($dispatched['body']['data']['transfer']['usuario_despacho'] ?? 0) === $dispatcher['id'],
        'Source-only dispatcher could not dispatch, or request-supplied identity was trusted.'
    );
    echo "PASS: dispatch authorization is independent and uses authenticated identity\n";

    $receiverList = phase31ApiRequest($apiUrl, 'listWarehouseTransfers', ['estado' => 'EN_TRANSITO'], $receiver['token']);
    $listedIds = array_map(
        static fn (array $row): int => (int) ($row['id'] ?? 0),
        $receiverList['body']['data']['transfers'] ?? []
    );
    phase31Assert(
        $receiverList['status'] === 200
            && ($receiverList['body']['ok'] ?? false)
            && in_array($transferId, $listedIds, true),
        'Destination-only receiver could not list pending receipt.'
    );

    $receiverDetail = phase31ApiRequest($apiUrl, 'getWarehouseTransfer', ['id_traslado' => $transferId], $receiver['token']);
    $detailJson = json_encode($receiverDetail['body']['data'] ?? [], JSON_THROW_ON_ERROR);
    phase31Assert(
        $receiverDetail['status'] === 200
            && ($receiverDetail['body']['ok'] ?? false)
            && !str_contains($detailJson, 'cant_actual')
            && !str_contains($detailJson, 'existencias'),
        'Transfer detail was unavailable to the receiver or exposed general stock fields.'
    );

    $outsiderDetail = phase31ApiRequest($apiUrl, 'getWarehouseTransfer', ['id_traslado' => $transferId], $outsider['token']);
    phase31Assert(
        $outsiderDetail['status'] >= 400 && ($outsiderDetail['body']['ok'] ?? true) === false,
        'User without a warehouse scope received transfer detail.'
    );
    echo "PASS: receiver can list and inspect pending receipt; unauthorized history is denied\n";

    $dispatcherReceive = phase31ApiRequest($apiUrl, 'receiveWarehouseTransfer', [
        'id_traslado' => $transferId,
    ], $dispatcher['token']);
    phase31Assert($dispatcherReceive['status'] >= 400 && ($dispatcherReceive['body']['ok'] ?? true) === false, 'Source-only dispatcher was allowed to receive.');

    $received = phase31ApiRequest($apiUrl, 'receiveWarehouseTransfer', [
        'id_traslado' => $transferId,
        'observaciones' => 'Synthetic destination receipt',
        'id_usuario' => $manager['id'],
    ], $receiver['token']);
    phase31Assert(
        $received['status'] === 200
            && ($received['body']['ok'] ?? false)
            && ($received['body']['data']['transfer']['estado'] ?? '') === 'RECIBIDO'
            && (int) ($received['body']['data']['transfer']['usuario_recepcion'] ?? 0) === $receiver['id'],
        'Destination-only receiver could not receive, or request-supplied identity was trusted.'
    );

    $stock = $db->prepare(
        'SELECT id_bodega, cant_inicial, compras, ventas, ajustes, trasladoIn, trasladoOut, cant_actual
         FROM inv_mst_producto_existencias
         WHERE id_producto = :producto AND id_bodega IN (:origen, :destino)
         ORDER BY id_bodega'
    );
    $stock->execute([
        'producto' => $productId,
        'origen' => $warehouseIds['source'],
        'destino' => $warehouseIds['target'],
    ]);
    $stockRows = $stock->fetchAll();
    phase31Assert(count($stockRows) === 2, 'Expected one product/warehouse existence row per fixture warehouse.');
    $stockByWarehouse = [];
    foreach ($stockRows as $row) {
        $stockByWarehouse[(int) $row['id_bodega']] = $row;
    }
    phase31Assert(
        (float) $stockByWarehouse[$warehouseIds['source']]['cant_actual'] === 7.0
            && (float) $stockByWarehouse[$warehouseIds['source']]['trasladoOut'] === 3.0
            && (float) $stockByWarehouse[$warehouseIds['target']]['cant_actual'] === 3.0
            && (float) $stockByWarehouse[$warehouseIds['target']]['trasladoIn'] === 3.0,
        'Physical stock and transfer movement counters do not match the completed transfer.'
    );

    $boxCount = $db->prepare(
        'SELECT COUNT(*) FROM rel_usuario_cajas WHERE idUsuario IN (:manager, :dispatcher, :receiver, :outsider)'
    );
    $boxCount->execute([
        'manager' => $manager['id'],
        'dispatcher' => $dispatcher['id'],
        'receiver' => $receiver['id'],
        'outsider' => $outsider['id'],
    ]);
    phase31Assert((int) $boxCount->fetchColumn() === 0, 'Fixture unexpectedly depended on cashbox assignments.');
    echo "PASS: receipt updates physical stock and transit counters exactly once\n";
} catch (Throwable $e) {
    $testFailure = $e;
} finally {
    if ($db instanceof PDO) {
        try {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            phase31Cleanup($db, $fixtureIds);
        } catch (Throwable $cleanupError) {
            $testFailure ??= new RuntimeException(
                'Fixture cleanup failed: ' . $cleanupError->getMessage(),
                (int) $cleanupError->getCode(),
                $cleanupError
            );
        }
    }
}

if ($testFailure !== null) {
    fwrite(STDERR, 'FAIL: ' . $testFailure->getMessage() . PHP_EOL);
    exit(1);
}

echo "PASS: synthetic authorization fixtures cleaned from jds_carwash_test\n";
