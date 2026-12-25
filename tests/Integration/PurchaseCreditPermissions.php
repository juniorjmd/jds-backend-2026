<?php
declare(strict_types=1);

use App\Core\Http\Request;
use App\Modules\Auth\AuthContext;
use App\Modules\Auth\Repositories\AuthRepository;
use App\Modules\Documentos\Repositories\DocumentosRepository;
use App\Modules\Documentos\Services\DocumentosService;
use App\Modules\Inventario\Repositories\InventarioRepository;
use App\Modules\LegacyCrud\LegacyCrudRepository;
use App\Modules\LegacyCrud\LegacyCrudService;
use App\Modules\Personas\Repositories\PersonasRepository;
use App\Modules\Ventas\Repositories\VentasRepository;
use App\Modules\Ventas\Services\VentasService;

$runtime = connectReplica('codex_credit_runtime');
$general = connectReplica('codex_general_runtime');
$generalContext = runtimeContext($general, $db, purchaseRuntime: false);
$purchaseContext = runtimeContext($runtime, $db);
$auth = new AuthRepository($generalContext);
$journal = new VentasRepository($purchaseContext);
$request = new Request('POST', [], ['key_registro' => 'fixture-purchase-operator'], [], []);
$authContext = new AuthContext($auth);
$service = new VentasService($request, $authContext->withWarehouseRepository(new AuthRepository($purchaseContext)), $journal);
$pdo->exec("INSERT INTO cajas (id,nombre,establecimiento) VALUES (905,'Fixture compras',1);
    INSERT INTO rel_usuario_cajas (idUsuario,idCaja) VALUES (1,905);
    INSERT INTO rel_usuario_bodegas (id_usuario,id_bodega) VALUES (1,5);
    INSERT INTO establecimiento_medios_de_pago (id,nombre,estado,cuentaContable,establecimiento)
    VALUES (2,'Tarjeta',1,4,1);");

expect(($auth->findSessionByToken('fixture-purchase-operator')['estado'] ?? '') === 'A',
    'General runtime lost authenticated session reads');
expect((int) ($auth->getUserSalesWarehouseScopes(1)[0]['idBodega'] ?? 0) === 5
    && (int) ($auth->getUserWarehouseScopes(1)[0]['idBodega'] ?? 0) === 5, 'General runtime lost assignment reads');
expect((int) ((new InventarioRepository($generalContext))->getProductExistenceRow('FIX', 5)['id'] ?? 0) === 1,
    'General runtime lost inventory access');
expect((new PersonasRepository($generalContext))->getClientParameters(['ID_CLIENTE_GENERICO']) !== [],
    'General runtime lost customer configuration access');
expect((new DocumentosRepository($generalContext))->getDocumentViewByCode(
    (string) $pdo->query('SELECT idDocumentoFinal FROM documentos WHERE orden=501')->fetchColumn()
) !== null, 'General runtime lost document reads');
$general->beginTransaction();
$general->exec("INSERT INTO parametros (cod_parametro,par_id,par_numerico) VALUES ('FIX_PERM_TEST',1,0)");
$general->exec("UPDATE parametros SET par_id=2 WHERE cod_parametro='FIX_PERM_TEST'");
expect((int) $general->query("SELECT par_id FROM parametros WHERE cod_parametro='FIX_PERM_TEST'")->fetchColumn() === 2,
    'General runtime lost authorized CRUD');
$general->exec("DELETE FROM parametros WHERE cod_parametro='FIX_PERM_TEST'");
$general->rollBack();
expect((int) $general->query("SELECT getEstado('A')")->fetchColumn() === 1, 'General runtime lost allowed routine execution');
foreach ([
    ['select', ['_tabla' => 'vw_session']],
    ['selectMany', ['_tablas' => ["$db.vw_session"]]],
    ['insertSelect', ['_tabla' => 'parametros', '_tablaSelect' => 'vw_session']],
    ['procedure', ['_procedure' => 'sp_login']],
] as [$action, $input]) {
    $legacyCrud = new LegacyCrudService(
        new Request('POST', [], $input + $request->body(), [], []), new LegacyCrudRepository($generalContext), $authContext
    );
    purchaseFailure(fn () => $legacyCrud->$action(), 403);
}
$legacyCrud = new LegacyCrudService(
    new Request('POST', [], ['_tabla' => 'parametros'] + $request->body(), [], []), new LegacyCrudRepository($generalContext), $authContext
);
expect(($legacyCrud->select()['count'] ?? 0) > 0, 'Authorized generic read lost compatibility');
echo "General login: session, scope, inventory, customer and document reads, allowed CRUD and routine execution passed\n";
echo "Authenticated generic CRUD kept allowed reads and refused protected session projections and login calls\n";

foreach ([$general, $runtime] as $connection) {
    purchaseFailure(fn () => $connection->query('CALL sp_registrar_compra_bloqueada(0,NULL,NULL,0,0,0,NULL,@r,@m)'), 1370);
    purchaseFailure(fn () => $connection->exec('DELETE FROM documentos_compra_ediciones'), 1142);
}
purchaseFailure(fn () => $general->query('SELECT request_key FROM documentos_compra_ediciones'), 1142);
purchaseFailure(fn () => $runtime->query('SELECT `key` FROM `session`'), 1142);
purchaseFailure(fn () => $general->exec("INSERT INTO `session` (nombre,usuario,`key`,fecha_hora_ini) VALUES ('fake',1,'invalid',NOW())"), 1142);

seedPurchase($pdo, 701, 7);
seedPurchase($pdo, 702, 7);
function profileJournalRows(PDO $admin): array
{
    return $admin->query('SELECT request_key,fingerprint,response_json,receipt_for,legacy_format
        FROM documentos_compra_ediciones ORDER BY request_key')->fetchAll();
}
function attemptUntrustedPurchase(PDO $connection, int $actor): void
{
    $connection->beginTransaction();
    try {
        $connection->exec("SET @jds_purchase_document=702,@jds_purchase_user=$actor,
            @jds_purchase_revision=1,@jds_purchase_request_id='denied-context',@jds_purchase_content_hash=REPEAT('a',64),
            @jds_purchase_session_token='fixture-purchase-operator'");
        purchaseFailure(fn () => $connection->exec('UPDATE documentos SET tipoDocumentoFinal=5 WHERE orden=702'), 30023);
    } finally {
        $connection->rollBack();
    }
}

$before = snapshotPurchases($pdo);
attemptUntrustedPurchase($general, 1);
attemptUntrustedPurchase($runtime, 2);
expect(snapshotPurchases($pdo) === $before && profileJournalRows($pdo) === [], 'Forged context created purchase effects');
echo "General forging and purchase login with a mismatched session user failed without effects\n";

$legacyKey = hash('sha256', 'fixture-legacy-receipt');
$legacyFingerprint = hash('sha256', 'fixture-legacy-content');
$insert = $pdo->prepare('INSERT INTO documentos_compra_ediciones (request_key,fingerprint,response_json,legacy_format) VALUES (?,?,?,TRUE)');
$insert->execute([$legacyKey, $legacyFingerprint, '{"legacy":true}']);
$journal->beginTransaction();
expect($journal->claimPurchaseCreditRequest($legacyKey, $legacyFingerprint) === ['legacy' => true], 'Legacy journal receipt stopped replaying');
$journal->commitTransaction();

$created = closePurchase($service, 701, 'profile-approved');
assertPurchaseBooks($pdo, 701, 3.75, [[1, 2.25], [4, 1.50]]);
assertPurchaseCredit($pdo, creditFor($pdo, 701), 3.75, 0.0, 25.25, 2);
$runtime->beginTransaction();
$documentRepository = new DocumentosRepository($purchaseContext);
$documentRepository->closeDocumentPayments(701);
$documentRepository->updateBonosBalance(701);
$runtime->rollBack();
$before = snapshotPurchases($pdo);
$rows = profileJournalRows($pdo);
$confirmed = array_values(array_filter($rows, static fn (array $row): bool => $row['receipt_for'] !== null));
expect(count($rows) === 3 && count($confirmed) === 1, 'Expected one legacy receipt and one new reservation and receipt');
$receiptKey = $confirmed[0]['request_key'];
$reservationKey = $confirmed[0]['receipt_for'];
$receiptFingerprint = $confirmed[0]['fingerprint'];
$spoof = $runtime->prepare('INSERT INTO documentos_compra_ediciones (request_key,fingerprint,response_json) VALUES (?,?,?)');
purchaseFailure(fn () => $spoof->execute([hash('sha256', 'forged-legacy-response'), $receiptFingerprint, '{}']), 4025);
foreach (['request_key', 'fingerprint', 'response_json'] as $column) {
    purchaseFailure(fn () => $runtime->exec("UPDATE documentos_compra_ediciones SET $column=$column WHERE request_key='$receiptKey'"), 1142);
}
$duplicate = $runtime->prepare('INSERT INTO documentos_compra_ediciones (request_key,fingerprint,receipt_for,response_json)
    VALUES (?,?,?,?)');
purchaseFailure(fn () => $duplicate->execute([hash('sha256', 'second-confirmation'), $receiptFingerprint, $reservationKey, '{}']), 1062);
$journal->beginTransaction();
$unlinked = hash('sha256', 'unlinked-reservation');
expect($journal->claimPurchaseCreditRequest($unlinked, $receiptFingerprint) === null, 'Expected a new reservation');
purchaseFailure(fn () => $duplicate->execute([hash('sha256', 'wrong-link'), str_repeat('0', 64), $unlinked, '{}']), 1452);
$journal->rollBackTransaction();
$receipt = closePurchase($service, 701, 'profile-approved');
expect(($receipt['data']['documentoFinal']['resumen']['idempotente'] ?? false) === true
    && $receipt['data']['documentoFinal']['orden'] === $created['data']['documentoFinal']['orden'], 'Confirmed purchase did not replay');
expect(profileJournalRows($pdo) === $rows && snapshotPurchases($pdo) === $before,
    'Journal attack or replay changed persisted rows or checksums');
echo "Authorized purchase and old/new receipt replay passed; confirmed journal rows and checksums were unchanged\n";

seedLegacyPurchase($pdo, $runtime, 801);
$edit = editPurchase($service, 801, 'profile-edit');
expect(editPurchase($service, 801, 'profile-edit') === $edit, 'Restricted edit replay changed its receipt');
assertPurchaseBooks($pdo, 801, 6.75, [[1, 4.50], [4, 2.25]]);
assertPurchaseCredit($pdo, creditFor($pdo, 801), 6.75, 5.0, 17.25, 3);
$refundService = new DocumentosService(
    $request, $authContext->withWarehouseRepository(new AuthRepository($purchaseContext)), $documentRepository
);
$purchaseBefore = $pdo->query('SELECT * FROM documentos WHERE orden=701')->fetch();
$physicalLine = (int) $pdo->query("SELECT id FROM documentos_listado_productos WHERE orden=701 AND idProducto='FIX'")->fetchColumn();
$refundPayload = ['idDocF' => $purchaseBefore['idDocumentoFinal'], 'pdrReturn' => [['id' => $physicalLine, 'cnt' => 1]],
    'payReturn' => [], 'exedente' => 0];
$refund = $refundService->createNotaDebitoDocument($refundPayload, 'profile-refund');
expect($refundService->createNotaDebitoDocument($refundPayload, 'profile-refund') === $refund
    && $pdo->query('SELECT * FROM documentos WHERE orden=701')->fetch() === $purchaseBefore,
    'Restricted debit-note replay or source purchase changed');
assertWallet($pdo, creditFor($pdo, 701), 0, 12, 13.25);
$rows = profileJournalRows($pdo);
$before = snapshotPurchases($pdo);
echo "Restricted profile completed and replayed editing and debit notes; inventories and balances reconciled\n";

$pdo->exec('UPDATE rel_usuario_bodegas SET estado=0 WHERE id_usuario=1 AND id_bodega=5');
purchaseFailure(fn () => closePurchase($service, 701, 'profile-approved'), 403);
$pdo->exec('UPDATE rel_usuario_bodegas SET estado=1 WHERE id_usuario=1 AND id_bodega=5');
expect($auth->invalidateSessionByToken('fixture-purchase-operator')
    && ($auth->findSessionByToken('fixture-purchase-operator')['estado'] ?? '') === 'I', 'General runtime logout no longer works');
purchaseFailure(fn () => closePurchase($service, 701, 'profile-approved'), 401);
attemptUntrustedPurchase($runtime, 1);
expect(profileJournalRows($pdo) === $rows && snapshotPurchases($pdo) === $before,
    'Revoked authorization or session changed the commercial data');
echo "Revoked purchase scope and expired session were denied; general logout remained functional\n";

$unmigrated = 'jds_credit_unmigrated_offline';
$pdo->exec("CREATE DATABASE $unmigrated");
$old = connectReplica('root', $unmigrated);
try {
    $old->exec('CREATE TABLE documentos_compra_ediciones (
    request_key CHAR(64) PRIMARY KEY, fingerprint CHAR(64) NOT NULL, response_json JSON NULL
    ) ENGINE=InnoDB');
    $originalJournal = new VentasRepository(runtimeContext($old, $unmigrated, purchaseRuntime: false));
    $originalJournal->beginTransaction();
    expect($originalJournal->claimPurchaseCreditRequest($legacyKey, $legacyFingerprint) === null, 'Legacy layout claim failed');
    $originalJournal->savePurchaseCreditResponse($legacyKey, ['compatible' => true]);
    $originalJournal->commitTransaction();
    $originalJournal->beginTransaction();
    expect($originalJournal->claimPurchaseCreditRequest($legacyKey, $legacyFingerprint) === ['compatible' => true],
        'Unmigrated journal did not replay');
    $originalJournal->commitTransaction();
} finally {
    if ($old->inTransaction()) {
        $old->rollBack();
    }
    $pdo->exec("DROP DATABASE $unmigrated");
}
expect(profileJournalRows($pdo) === $rows, 'The legacy-layout fixture changed the installed journal');
echo "The original three-column journal remained usable without the dedicated profile\n";
