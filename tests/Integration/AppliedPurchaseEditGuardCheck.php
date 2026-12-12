<?php
declare(strict_types=1);

$required = [
    'PHASE33_TEST_DB_HOST',
    'PHASE33_TEST_DB_PORT',
    'PHASE33_TEST_DB_NAME',
    'PHASE33_TEST_DB_USER',
    'PHASE33_TEST_DB_PASSWORD',
];

foreach ($required as $name) {
    if (getenv($name) === false || getenv($name) === '') {
        fwrite(STDERR, "BLOCKED: missing {$name}\n");
        exit(2);
    }
}

if (getenv('PHASE33_TEST_DB_HOST') !== '127.0.0.1'
    || getenv('PHASE33_TEST_DB_PORT') !== '3307'
    || getenv('PHASE33_TEST_DB_NAME') !== 'jds_carwash_test'
    || getenv('PHASE33_TEST_DB_USER') !== 'jds_phase3_test') {
    fwrite(STDERR, "BLOCKED: refused outside jds_carwash_test:3307\n");
    exit(2);
}

try {
    $pdo = new PDO(
        'mysql:host=127.0.0.1;port=3307;dbname=jds_carwash_test;charset=utf8mb4',
        'jds_phase3_test',
        getenv('PHASE33_TEST_DB_PASSWORD'),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
    $identity = $pdo->query(
        'SELECT DATABASE() db_name, @@port port, CURRENT_USER() effective_user'
    )->fetch();
    if (($identity['db_name'] ?? null) !== 'jds_carwash_test'
        || (int) ($identity['port'] ?? 0) !== 3307
        || !str_starts_with((string) ($identity['effective_user'] ?? ''), 'jds_phase3_test@127.0.0.1')) {
        throw new RuntimeException('Test database identity mismatch');
    }
} catch (Throwable $e) {
    fwrite(STDERR, "BLOCKED: isolated database connection failed\n");
    exit(2);
}

function expectPurchaseRevisionConflict(PDO $pdo, string $sql, array $params): void
{
    try {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
    } catch (PDOException $e) {
        if ((string) ($e->errorInfo[0] ?? $e->getCode()) === '45000'
            && str_contains($e->getMessage(), 'PURCHASE_REVISION_REQUIRED')) {
            return;
        }
        throw $e;
    }

    throw new RuntimeException('Applied purchase mutation was not rejected');
}

$document = $pdo->query(
    'SELECT d.orden, d.usuario
     FROM documentos d
     INNER JOIN documentos_listado_productos l ON l.orden = d.orden
     WHERE d.tipoDocumentoFinal = getIdContadorByName(\'comprobante_compras\')
     ORDER BY d.orden
     LIMIT 1'
)->fetch();

if ($document === false) {
    fwrite(STDERR, "BLOCKED: no document line is available for the isolated trigger check\n");
    exit(2);
}

$documentOrder = (int) $document['orden'];
$userId = max(1, (int) ($document['usuario'] ?? 1));
$application = $pdo->prepare(
    "SELECT revision
     FROM documentos_compra_aplicaciones
     WHERE id_documento = :documento AND estado = 'APLICADA'
     ORDER BY revision DESC
     LIMIT 1"
);
$application->execute(['documento' => $documentOrder]);
$hasAppliedApplication = $application->fetch() !== false;

$pdo->beginTransaction();
$failure = null;
try {
    $pdo->exec('SET @jds_purchase_revision_document_id = ' . $documentOrder);

    if (!$hasAppliedApplication) {
        $revisionQuery = $pdo->prepare(
            'SELECT COALESCE(MAX(revision), 0) + 1 revision
             FROM documentos_compra_aplicaciones
             WHERE id_documento = :documento'
        );
        $revisionQuery->execute(['documento' => $documentOrder]);
        $revision = (int) $revisionQuery->fetchColumn();

        $insertApplication = $pdo->prepare(
            "INSERT INTO documentos_compra_aplicaciones (
                id_documento, revision, request_id, content_hash, estado, id_usuario
            ) VALUES (
                :documento, :revision, :request_id, :content_hash, 'APLICADA', :usuario
            )"
        );
        $insertApplication->execute([
            'documento' => $documentOrder,
            'revision' => $revision,
            'request_id' => 'guard-check-' . bin2hex(random_bytes(16)),
            'content_hash' => str_repeat('a', 64),
            'usuario' => $userId,
        ]);
    }

    expectPurchaseRevisionConflict(
        $pdo,
        'UPDATE documentos SET campo_info_1 = campo_info_1 WHERE orden = :documento',
        ['documento' => $documentOrder]
    );
    expectPurchaseRevisionConflict(
        $pdo,
        'UPDATE documentos_listado_productos SET presioVenta = presioVenta WHERE orden = :documento',
        ['documento' => $documentOrder]
    );
    expectPurchaseRevisionConflict(
        $pdo,
        'DELETE FROM documentos_listado_productos WHERE orden = :documento LIMIT 1',
        ['documento' => $documentOrder]
    );

    fwrite(STDOUT, "PASS: applied purchase header and line update/delete guards rejected mutations.\n");
} catch (Throwable $e) {
    $failure = $e;
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

if ($failure !== null) {
    fwrite(STDERR, "FAIL: {$failure->getMessage()}\n");
    exit(1);
}
