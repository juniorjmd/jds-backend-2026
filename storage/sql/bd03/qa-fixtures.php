<?php
declare(strict_types=1);

use App\Core\Database\ConnectionFactory;
use App\Core\Tenancy\TenantRegistry;
use Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$mode = $argv[1] ?? '--dry-run';
if (count($argv) > 2 || !in_array($mode, ['--dry-run', '--apply', '--cleanup'], true)) {
    fwrite(STDERR, "Uso: php qa-fixtures.php [--dry-run|--apply|--cleanup]\n");
    exit(2);
}

$db = null;
try {
    Dotenv::createImmutable(dirname(__DIR__, 3))->safeLoad();
    $qa = TenantRegistry::fromEnvironment()->find('empresa-ux');
    if ($qa === null || [$qa->databaseHost(), $qa->databasePort(), $qa->databaseName()]
        !== ['127.0.0.1', 3307, 'jds_carwash_ux']) {
        throw new RuntimeException('Destino QA inesperado.');
    }
    $db = (new ConnectionFactory())->connect($qa)->connection();
    $branch = $db->query(
        "SELECT id_suc FROM sucursales WHERE descripcion = SHA1('JDS_SUCURSAL_PRINCIPAL')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($branch) !== 1) {
        throw new RuntimeException('La sucursal principal QA debe ser única.');
    }

    $engines = $db->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME IN ('cajas', 'documentos') AND ENGINE = 'InnoDB'"
    )->fetchColumn();
    $triggerCount = $db->query(
        "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
         AND EVENT_OBJECT_TABLE = 'cajas'"
    )->fetchColumn();
    if ((int) $engines !== 2 || (int) $triggerCount !== 0) {
        throw new RuntimeException('No se pudo acreditar un escenario transaccional sin disparadores de caja.');
    }

    $lock = $db->query("SELECT GET_LOCK('jds_carwash_ux:orq4-codex-002:cajas', 0)")->fetchColumn();
    if ((int) $lock !== 1) {
        throw new RuntimeException('Hay otra ejecución de fixtures de caja.');
    }
    $db->beginTransaction();

    $marker = 'ORQ4-CODEX-002: fixture de caja cerrada';
    $find = $db->prepare(
        'SELECT id, descripcion, establecimiento, estadoCaja, usuarioEstadoCaja, usuarioEstadoGeneral
         FROM cajas WHERE nombre = ? FOR UPDATE'
    );
    $insert = $db->prepare(
        'INSERT INTO cajas (nombre, descripcion, establecimiento, estadoCaja) VALUES (?, ?, ?, 0)'
    );
    $references = [
        $db->prepare('SELECT caja FROM documentos WHERE caja = ? LIMIT 1 FOR UPDATE'),
        $db->prepare('SELECT idCaja FROM rel_usuario_cajas WHERE idCaja = ? LIMIT 1 FOR UPDATE'),
        $db->prepare('SELECT id_Caja FROM corte_de_caja WHERE id_Caja = ? LIMIT 1 FOR UPDATE'),
        $db->prepare('SELECT id_Caja FROM corte_de_caja_parcial WHERE id_Caja = ? LIMIT 1 FOR UPDATE'),
    ];
    $delete = $db->prepare('DELETE FROM cajas WHERE id = ? AND descripcion = ?');
    $ids = [];

    foreach (['QA-ORQ4-002-CAJA-A', 'QA-ORQ4-002-CAJA-B'] as $name) {
        $find->execute([$name]);
        $rows = $find->fetchAll();
        if (count($rows) > 1) {
            throw new RuntimeException('Marcador de caja duplicado.');
        }
        $row = $rows[0] ?? null;
        if ($row === null) {
            if ($mode !== '--cleanup') {
                $insert->execute([$name, $marker, (int) $branch[0]]);
                $ids[] = (int) $db->lastInsertId();
            }
            continue;
        }

        if ($row['descripcion'] !== $marker || (int) $row['establecimiento'] !== (int) $branch[0]
            || (int) $row['estadoCaja'] !== 0 || $row['usuarioEstadoCaja'] !== null
            || $row['usuarioEstadoGeneral'] !== null) {
            throw new RuntimeException('El marcador corresponde a una caja ajena o modificada.');
        }
        $id = (int) $row['id'];
        if ($mode === '--cleanup') {
            foreach ($references as $reference) {
                $reference->execute([$id]);
                if ($reference->fetchColumn() !== false) {
                    throw new RuntimeException('La caja ya tiene documentos, cortes o usuarios relacionados.');
                }
            }
            $delete->execute([$id, $marker]);
        }
        $ids[] = $id;
    }

    if ($mode === '--dry-run') {
        $db->rollBack();
    } else {
        $db->commit();
    }
    echo json_encode(['modo' => $mode, 'cajas' => $ids], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    if ($db !== null && $db->inTransaction()) {
        $db->rollBack();
    }
    $message = $error instanceof PDOException
        ? 'Operación SQL rechazada (SQLSTATE ' . $error->getCode() . ').'
        : $error->getMessage();
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
