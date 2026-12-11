<?php
declare(strict_types=1);
require __DIR__.'/install.php';
$n=0;
function test(bool $ok): void { global $n; demand($ok,'Test failed'); ++$n; }
function rejects(callable $f): void { try {$f();} catch (RuntimeException $e) {test(true);return;} throw new RuntimeException('Expected rejection'); }
$tables=[
 'estado_registro'=>"CREATE TABLE `estado_registro` (\n `id` int NOT NULL,\n `estado` char(1)\n) ENGINE=InnoDB",
 'usuarios'=>"CREATE TABLE `usuarios` (\n `ID` int NOT NULL\n) ENGINE=InnoDB",
 'perfiles'=>"CREATE TABLE `perfiles` (\n `id` int NOT NULL,\n `Perf_Nombre` varchar(150) NOT NULL\n) ENGINE=InnoDB",
 'perfil_usuario'=>"CREATE TABLE `perfil_usuario` (\n `id_usuario` int NOT NULL,\n `id_perfil` int NOT NULL\n) ENGINE=InnoDB",
 'perfil_recurso'=>"CREATE TABLE `perfil_recurso` (\n `id_perfil` int NOT NULL,\n `id_recurso` int NOT NULL\n) ENGINE=InnoDB",
];
$row=['table'=>'estado_registro','values'=>['id'=>1,'estado'=>'A']];
$adminRows=[
 ['table'=>'usuarios','values'=>['ID'=>1]],
 ['table'=>'perfiles','values'=>['id'=>2,'Perf_Nombre'=>'technical_admin']],
 ['table'=>'perfil_usuario','values'=>['id_usuario'=>1,'id_perfil'=>2]],
];
$seed=['status'=>'approved','technical_admin'=>[
 'user_id'=>1,'profile_id'=>2,'profile'=>'technical_admin','operational_privileges'=>[],
],'rows'=>array_merge([$row],$adminRows)];
$s=prepareSeed($seed,$tables);
test(count($s)===4 && $s[0]['params']===['A',1]);
test(str_contains($s[0]['sql'],'(`estado`,`id`) VALUES (?,?)'));
rejects(fn()=>prepareSeed(array_replace($seed,['rows'=>array_merge($seed['rows'],[$row])]),$tables));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[['table'=>'session','values'=>['id'=>1]]]],$tables));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[['table'=>'estado_registro','values'=>['unknown'=>1]]]],$tables));
rejects(fn()=>prepareSeed(['status'=>'pending','rows'=>[$row]],$tables));
rejects(fn()=>renderObject(['template'=>'{{TENANT_DEFINER}}'],[],'root','localhost'));
rejects(fn()=>renderObject(['template'=>'{{TENANT_DEFINER}} {{ID_EMPLEADO_FALLBACK_SIN_RELACION}}'],[],'owner_qa','localhost'));
$target=['host'=>'127.0.0.1','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307,'version'=>'11.5.2'];
test(validateTarget($target)===$target);
test(preg_replace('/-MariaDB$/','','11.5.2-MariaDB')==='11.5.2');
test(expectedMariaDbVersion($target)==='11.5.2-MariaDB');
rejects(fn()=>validateTarget(['host'=>'127.0.0.1','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307,'extra'=>'rejected']));
rejects(fn()=>validateTarget(['host'=>'remote.example','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307]));
rejects(fn()=>validateTarget(['host'=>'127.0.0.1','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307,'version'=>'11.4.0']));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[$row]],$tables));
rejects(fn()=>prepareSeed(['status'=>'approved','technical_admin'=>['user_id'=>'qa-admin','profile'=>'technical_admin','operational_privileges'=>['SELECT']],'rows'=>[$row]],$tables));
$missingUser = $seed;
unset($missingUser['rows'][1]);
rejects(fn() => prepareSeed($missingUser, $tables));
$wrongModel = $tables;
$wrongModel['perfil_usuario'] = str_replace('id_usuario', 'user_id', $wrongModel['perfil_usuario']);
rejects(fn() => prepareSeed($seed, $wrongModel));
$nullReference = $seed;
$nullReference['rows'][3]['values']['id_perfil'] = null;
rejects(fn() => prepareSeed($nullReference, $tables));
$withExtraProfile = $seed;
$withExtraProfile['rows'][] = ['table' => 'perfil_usuario', 'values' => ['id_usuario' => 1, 'id_perfil' => 3]];
rejects(fn() => prepareSeed($withExtraProfile, $tables));
$withResource = $seed;
$withResource['rows'][] = ['table' => 'perfil_recurso', 'values' => ['id_perfil' => 2, 'id_recurso' => 4]];
rejects(fn() => prepareSeed($withResource, $tables));
$installer=['role'=>'installer','user'=>'bd03_installer','host'=>'localhost'];
$definer=['role'=>'definer','user'=>'bd03_definer','host'=>'localhost'];
$runtime=['role'=>'runtime','user'=>'bd03_runtime','host'=>'localhost'];
$matrix=['status'=>'approved','roles'=>[
 'installer'=>['phase'=>'installation','user'=>'bd03_installer','host'=>'localhost','schema'=>'jds_carwash_qa','privileges'=>['CREATE'],'grant_option'=>false,'global_privileges'=>[],'inherited_roles'=>[],'other_schemas'=>[]],
 'definer'=>['phase'=>'execution','user'=>'bd03_definer','host'=>'localhost','schema'=>'jds_carwash_qa','privileges'=>['SELECT:usuarios'],'grant_option'=>false,'global_privileges'=>[],'inherited_roles'=>[],'other_schemas'=>[]],
 'runtime'=>['phase'=>'execution','user'=>'bd03_runtime','host'=>'localhost','schema'=>'jds_carwash_qa','privileges'=>['SELECT'],'grant_option'=>false,'global_privileges'=>[],'inherited_roles'=>[],'other_schemas'=>[]],
]];
validateIdentitySeparation($installer,$definer,$runtime);
validatePrivilegeMatrix($matrix,$definer,$target,$installer,$runtime);
$view = ['id' => 'VIEW:x', 'sql' => "CREATE DEFINER = `bd03_definer`@`localhost` VIEW `x` AS SELECT 'DEFINER'", 'security_mode' => 'DEFINER', 'phase' => 'dba'];
$view['sha256'] = stepHash($view);
$review = ['security_mode' => 'DEFINER', 'security_review' => ['required_privileges' => ['SELECT:usuarios']]];
test(requiredPrivileges(['VIEW:x' => $review], [], ['VIEW:x' => 'definer'])['VIEW:x']['role'] === 'definer');
rejects(fn() => requiredPrivileges(['VIEW:x' => $review], [], []));
rejects(fn() => requiredPrivileges(['VIEW:x' => $review], [], ['VIEW:x' => 'installer']));
test(count(partitionCreationSteps([$view], $installer, $definer)['dba']) === 1);
rejects(fn() => partitionCreationSteps([array_replace($view, ['phase' => 'installer'])], $installer, $definer));
rejects(fn() => partitionCreationSteps([array_replace($view, ['sql' => "CREATE VIEW `x` AS SELECT 'DEFINER'"])], $installer, $definer));
test(creationPhase(['id' => 'TABLE:t', 'sql' => "CREATE TABLE `t` (`v` VARCHAR(12) DEFAULT 'DEFINER')"], $definer) === 'installer');
rejects(fn()=>verifyInstallationBundle(['artifact_sha256'=>array_fill_keys(['seed','context','plan','grants','owner','installer','runtime','exclusions','evidence','evidence_signature','evidence_public_key'],'')],[]));
$bundleFiles=array_fill_keys(['seed','context','plan','grants','owner','installer','runtime','exclusions','evidence','evidence_signature','evidence_public_key'],'signed');
$bundleApproval=['artifact_sha256'=>array_fill_keys(array_keys($bundleFiles),hash('sha256','signed'))];
verifyInstallationBundle($bundleApproval,$bundleFiles);
$missingInstaller=$bundleApproval; unset($missingInstaller['artifact_sha256']['installer']); rejects(fn()=>verifyInstallationBundle($missingInstaller,$bundleFiles));
$missingRuntime=$bundleApproval; unset($missingRuntime['artifact_sha256']['runtime']); rejects(fn()=>verifyInstallationBundle($missingRuntime,$bundleFiles));
test(postflightObjectKeys(['VIEW:a'=>[],'VIEW:excluded'=>[]],['VIEW:excluded'])===['VIEW:a']);
test(postflightObjectKeys(['VIEW:a'=>[]],['VIEW:missing'],['VIEW:missing'])===['VIEW:a']);
rejects(fn()=>postflightObjectKeys(['VIEW:a'=>[]],['VIEW:missing']));
test(requiredPrivileges(['VIEW:excluded' => []], ['VIEW:excluded'], []) === []);
rejects(fn() => validateCreationContext(['sql_mode' => 'invalid mode']));
test(privilegeDescriptor('EXECUTE:PROCEDURE:sp_login')['type']==='ROUTINE');
test(postflightExpectedCounts(['tables'=>1,'views'=>2,'routines'=>3,'triggers'=>1],['VIEW:excluded','FUNCTION:excluded'])===['tables'=>1,'views'=>1,'routines'=>2,'triggers'=>1]);
rejects(fn()=>postflightExpectedCounts(['views'=>0],['VIEW:excluded']));
validatePostflightInputs(['tables'=>1,'views'=>1,'routines'=>1,'triggers'=>0],['PROCEDURE:sp_login'],$target,$installer,$definer,$runtime);
rejects(fn()=>validatePostflightInputs([],['PROCEDURE:sp_login'],$target,$installer,$definer,$runtime));
rejects(fn()=>validatePostflightInputs(['tables'=>1],[],$target,$installer,$definer,$runtime));
rejects(fn()=>validateIdentitySeparation($installer,$installer,$runtime));
$badMatrix=$matrix; $badMatrix['roles']['runtime']['schema']='other_schema'; rejects(fn()=>validatePrivilegeMatrix($badMatrix,$definer,$target,$installer,$runtime));
$badMatrix=$matrix; $badMatrix['roles']['runtime']['global_privileges']=['SELECT']; rejects(fn()=>validatePrivilegeMatrix($badMatrix,$definer,$target,$installer,$runtime));
$badMatrix=$matrix; $badMatrix['roles']['runtime']['inherited_roles']=['role_x']; rejects(fn()=>validatePrivilegeMatrix($badMatrix,$definer,$target,$installer,$runtime));
$badMatrix=$matrix; $badMatrix['roles']['runtime']['other_schemas']=['other_schema']; rejects(fn()=>validatePrivilegeMatrix($badMatrix,$definer,$target,$installer,$runtime));
$aliasTarget = array_replace($target, ['host' => 'localhost', 'tenant' => 'other-tenant']);
test(canonicalTargetLockKey($target) === canonicalTargetLockKey($aliasTarget));
rejects(fn() => managedNamespace('invalid-namespace'));
if (PHP_OS_FAMILY === 'Windows') {
    rejects(fn() => assertWindowsManagedPath(sys_get_temp_dir(), true));
}
assertEffectivePrivileges(['PROCEDURE:sp_login'=>['SELECT:usuarios','EXECUTE:sp_login']],['SELECT:usuarios'=>true,'EXECUTE:sp_login'=>true]);
assertEffectivePrivileges(['PROCEDURE:sp_login'=>['SELECT']],['SELECT'=>true]);
rejects(fn()=>assertEffectivePrivileges(['PROCEDURE:sp_login'=>['UPDATE:usuarios']],['SELECT:usuarios'=>true]));
$manifest = str_repeat('b', 64);
function signOffline(array $document, OpenSSLAsymmetricKey $key): array {
    $bytes = json_encode($document, JSON_THROW_ON_ERROR);
    demand(openssl_sign($bytes, $signature, $key, OPENSSL_ALGO_SHA256), 'Unable to sign synthetic evidence');
    return [$bytes, $signature];
}

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$approvalKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
demand($key instanceof OpenSSLAsymmetricKey && $approvalKey instanceof OpenSSLAsymmetricKey, 'OpenSSL test key generation failed');
$public = openssl_pkey_get_details($key)['key'];
$approvalPublic = openssl_pkey_get_details($approvalKey)['key'];
$candidate = hash_file('sha256', __DIR__.'/install.php');
$installerBytes = file_get_contents(__DIR__.'/install.php');
$lfInstaller = str_replace("\r\n", "\n", $installerBytes);
$otherBytes = $lfInstaller === $installerBytes ? str_replace("\n", "\r\n", $lfInstaller) : $lfInstaller;
test($candidate === hash('sha256', $installerBytes) && $candidate !== hash('sha256', $otherBytes));
$identities = [$installer, $definer, $runtime];
$actor = ['role' => 'dba', 'user' => 'dba_qa', 'host' => 'localhost'];
$routineVerifier = ['role' => 'verifier', 'user' => 'bd03_verifier', 'host' => 'localhost'];
validateRoutineVerifier($routineVerifier, $identities, $actor);
rejects(fn() => validateRoutineVerifier(array_replace($routineVerifier, ['user' => $installer['user']]), $identities, $actor));
rejects(fn() => validateRoutineVerifier(array_replace($routineVerifier, ['user' => $actor['user']]), $identities, $actor));
$now = time();
$binding = ['manifest_sha256' => $manifest, 'candidate_sha256' => $candidate, 'target' => $target, 'issued_at' => $now, 'expires_at' => $now + 300];
$approval = $binding + ['issuer_key_sha256' => signerFingerprint($approvalPublic), 'purpose' => 'BD03_QA_INSTALL', 'dba_actor' => $actor, 'routine_verifier' => $routineVerifier];
[$approvalPayload, $approvalSignature] = signOffline($approval, $approvalKey);
test(verifyApproval($approvalPayload, $approvalSignature, $approvalPublic, $public, $manifest, $candidate, $target) === $approval);
rejects(fn() => verifyApproval($approvalPayload, $approvalSignature, $approvalPublic, $public, $manifest, hash('sha256', $otherBytes), $target));
rejects(fn() => verifyApproval($approvalPayload, $approvalSignature, $approvalPublic, $approvalPublic, $manifest, $candidate, $target));

$context = ['sql_mode' => 'NO_BACKSLASH_ESCAPES', 'character_set_client' => 'utf8mb4', 'collation_connection' => 'utf8mb4_general_ci', 'database_collation' => 'utf8mb4_general_ci'];
$object = $review + ['template' => "CREATE DEFINER = {{TENANT_DEFINER}} VIEW `x` AS SELECT 'DEFINER'", 'object_dependencies' => [], 'table_dependencies' => []];
$procedure = array_replace($object, ['template' => "CREATE DEFINER = {{TENANT_DEFINER}} PROCEDURE audit_sample() SELECT 'sample'"]);
$objects = ['VIEW:x' => $object, 'PROCEDURE:audit_sample' => $procedure];
$manifestData = ['table_order' => array_keys($tables), 'object_states' => array_fill_keys(array_keys($objects), ['approved' => true])];
$contexts = array_fill_keys(array_map(static fn(string $name): string => 'TABLE:'.$name, array_keys($tables)), $context)
    + array_fill_keys(array_keys($objects), $context);
$contents = [
    'seed' => $seed, 'context' => $contexts, 'plan' => ['object_order' => array_keys($objects), 'execution_identities' => array_fill_keys(array_keys($objects), 'definer')],
    'grants' => $matrix, 'owner' => $definer, 'installer' => $installer, 'runtime' => $runtime, 'exclusions' => [],
];
$files = array_map(static fn(array $item): string => json_encode($item, JSON_THROW_ON_ERROR), $contents);
$prepared = prepareInstallation($manifestData, $tables, $objects, $files, $target);
$parts = partitionCreationSteps($prepared, $installer, $definer);
test(count($parts['installer']) === 9 && count($parts['dba']) === 2);
$alteredContext = $parts['dba'][0];
$alteredContext['context']['sql_mode'] = 'ANSI_QUOTES';
test(stepHash($alteredContext) !== $parts['dba'][0]['sha256']);
$creation = ['id' => 'PROCEDURE:p', 'sql' => "CREATE PROCEDURE p() SELECT 'a  b'", 'context' => $context];
$record = ['create procedure' => $creation['sql'], 'sql_mode' => $context['sql_mode'], 'database collation' => $context['database_collation']] + $context;
verifyCreationRecord('PROCEDURE', $creation, $record);
test(true);
rejects(fn() => verifyCreationRecord('PROCEDURE', $creation, array_replace($record, ['sql_mode' => 'ANSI_QUOTES'])));
rejects(fn() => verifyCreationRecord('PROCEDURE', $creation, array_replace($record, ['create procedure' => "CREATE PROCEDURE p() SELECT 'a b'"])));
$completeScope = array_fill_keys(['installer', 'definer', 'runtime'], ['global_privileges' => [], 'inherited_roles' => [], 'other_schemas' => []]);
$routineScope = [
    'coverage' => array_fill_keys(['global', 'schema', 'table', 'column', 'routine', 'roles', 'grant_option'], true),
    'roles' => ['direct' => [], 'default' => [], 'active' => [], 'inherited' => [], 'public_included' => true],
    'tuples' => [[
        'role' => 'verifier', 'phase' => 'verification', 'user' => $routineVerifier['user'], 'host' => $routineVerifier['host'],
        'schema' => $target['database'], 'type' => 'SCHEMA', 'object' => '', 'column' => '',
        'privilege' => 'SHOW CREATE ROUTINE', 'grantable' => 'NO', 'routine_type' => '',
    ]],
];
$routineInventory = [
    'complete' => true, 'verifier' => $routineVerifier, 'schema' => $target['database'],
    'effective_privileges' => $routineScope, 'entries' => [],
];
$evidence = $binding + [
    'routine_inventory' => $routineInventory,
    'nonce' => str_repeat('c', 64), 'phase' => 'BD03_QA_PREINSTALL', 'issuer_key_sha256' => signerFingerprint($public),
    'accounts' => ['installer=bd03_installer@localhost','definer=bd03_definer@localhost','runtime=bd03_runtime@localhost'],
    'privileges' => ['status' => 'verified', 'complete_scope' => $completeScope, 'tuples' => expectedPrivilegeTuples($matrix, $target, $installer, $definer, $runtime)],
    'dba_creation' => ['status' => 'approved', 'set_user_permanent' => false, 'definer' => $definer['user'].'@'.$definer['host'], 'actor' => $actor, 'objects' => array_column($parts['dba'], 'sha256', 'id')],
];
[$payload, $signature] = signOffline($evidence, $key);
$files += ['evidence' => $payload, 'evidence_signature' => $signature, 'evidence_public_key' => $public];
$approval['artifact_sha256'] = array_map(static fn(string $bytes): string => hash('sha256', $bytes), $files);
[$approvalPayload, $approvalSignature] = signOffline($approval, $approvalKey);
verifyInstallationBundle(verifyApproval($approvalPayload, $approvalSignature, $approvalPublic, $public, $manifest, $candidate, $target), $files);
test(prepareInstallation($manifestData, $tables, $objects, $files, $target) === $prepared);
$verified = verifyIndependentEvidence($payload, $signature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_PREINSTALL');
verifyDbaCreationEvidence($verified, $prepared, $definer);
verifyEffectivePrivileges($verified, $target, requiredPrivileges(['VIEW:x' => $review], [], ['VIEW:x' => 'definer']), $matrix, $installer, $definer, $runtime);
test($verified === $evidence);
rejects(fn() => verifyIndependentEvidence($payload, 'invalid', $public, $manifest, $candidate, $target, $identities, 'BD03_QA_PREINSTALL'));
rejects(fn() => verifyIndependentEvidence($payload, $signature, $public, $manifest, str_repeat('e', 64), $target, $identities, 'BD03_QA_PREINSTALL'));
rejects(fn() => verifyIndependentEvidence($payload, $signature, $public, $manifest, $candidate, $target, [], 'BD03_QA_PREINSTALL'));
[$longPayload, $longSignature] = signOffline(array_replace($evidence, ['expires_at' => $now + 901]), $key);
rejects(fn() => verifyIndependentEvidence($longPayload, $longSignature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_PREINSTALL'));
rejects(fn() => verifyEffectivePrivileges($verified, $target, ['VIEW:x' => ['privileges' => ['SELECT']]], $matrix, $installer, $definer, $runtime));

function verifyOfflineCli(array $tables, array $objects, array $manifest, array $files, array $evidence, array $approval, OpenSSLAsymmetricKey $evidenceKey, OpenSSLAsymmetricKey $approvalKey, string $approvalPublic, array $inspection): void {
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bd03-cli-'.bin2hex(random_bytes(12));
    $directories = ['.', 'repo', 'repo/storage', 'repo/storage/sql', 'repo/storage/sql/bd03', 'config', 'config/bd03-trust', 'manifest', 'bundle'];
    $createdDirectories = [];
    $createdFiles = [];
    try {
        foreach ($directories as $directory) {
            $absolute = $directory === '.' ? $root : $root.'/'.$directory;
            demand(mkdir($absolute, 0700), 'Unable to create CLI fixture directory');
            $createdDirectories[] = $absolute;
        }
        $manifest['target'] = $evidence['target'];
        $manifest['table_sha256'] = array_map(static fn(string $sql): string => hash('sha256', $sql), $tables);
        $manifest['object_metadata_sha256'] = hash('sha256', json_encode($objects, JSON_THROW_ON_ERROR));
        $manifestBytes = json_encode($manifest, JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $manifestBytes);
        $evidence['manifest_sha256'] = $digest;
        [$files['evidence'], $files['evidence_signature']] = signOffline($evidence, $evidenceKey);
        $approval['manifest_sha256'] = $digest;
        $approval['artifact_sha256'] = array_map(static fn(string $bytes): string => hash('sha256', $bytes), $files);
        $approval['reviewed_objects'] = array_map(static fn(array $object): string => hash('sha256', $object['template']), $objects);
        [$approvalJson, $approvalSignature] = signOffline($approval, $approvalKey);
        $entry = 'repo/storage/sql/bd03/install.php';
        $artifacts = [
            $entry => file_get_contents(__DIR__.'/install.php'),
            'config/bd03-trust/public.pem' => $approvalPublic,
            'config/bd03-trust/evidence-public.pem' => $files['evidence_public_key'],
            'manifest/manifest.json' => $manifestBytes,
            'manifest/tables.json' => json_encode($tables, JSON_THROW_ON_ERROR),
            'manifest/object-templates.json' => json_encode($objects, JSON_THROW_ON_ERROR),
            'bundle/approval.json' => $approvalJson,
            'bundle/approval.sig' => $approvalSignature,
            'bundle/evidence.sig' => $files['evidence_signature'],
            'bundle/checkpoint.json' => $inspection['payload'],
            'bundle/checkpoint.sig' => $inspection['signature'],
        ];
        foreach (['seed', 'context', 'plan', 'grants', 'owner', 'installer', 'runtime', 'exclusions', 'evidence'] as $name) $artifacts['bundle/'.$name.'.json'] = $files[$name];
        foreach ($artifacts as $name => $bytes) {
            $absolute = $root.'/'.$name;
            $createdFiles[] = $absolute;
            demand(file_put_contents($absolute, $bytes) === strlen($bytes), 'Unable to write synthetic CLI fixture');
        }
        $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $root.'/'.$entry, $root.'/manifest', $digest, $root.'/bundle'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        demand(is_resource($process), 'Unable to run offline CLI');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        demand(proc_close($process) === 0, 'Offline CLI rejected synthetic bundle: '.$stderr);
        test((json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['status'] ?? null) === 'VERIFIED_OFFLINE');

        $args = [PHP_BINARY, '-d', 'xdebug.mode=off', $root.'/'.$entry, '--inspect-journal', $inspection['journal'],
            $inspection['manifest'], $inspection['candidate'], $inspection['run'], '--signed-prefix',
            $root.'/bundle/checkpoint.json', $root.'/bundle/checkpoint.sig'];
        $process = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        demand(is_resource($process), 'Unable to run signed-prefix inspection CLI');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        demand(proc_close($process) === 0, 'Inspection CLI rejected signed prefix: '.$stderr);
        $report = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        test($report['status'] === 'POSTFLIGHT_UNCONFIRMED' && $report['recovery_required'] && $report['anchor']['kind'] === 'SIGNED_PREFIX');
        test($report['anchor']['covered_bytes'] < $report['anchor']['journal_bytes']);
    } finally {
        foreach (array_reverse($createdFiles) as $file) {
            if (is_file($file)) unlink($file);
        }
        foreach (array_reverse($createdDirectories) as $directory) rmdir($directory);
    }
}

$testDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bd03-offline-'.bin2hex(random_bytes(12));
demand(mkdir($testDir, 0700), 'Unable to create synthetic journal directory');
$journalPath = $testDir.DIRECTORY_SEPARATOR.'simulated.jsonl';
$handle = fopen($journalPath, 'x+b');
try {
    reserveEvidenceNonce($testDir, $verified['nonce'], $target);
    $run = str_repeat('7', 64);
    $ledger = Bd03Journal::start($handle, $run, $manifest, $candidate, $target, $payload, $parts);
    $initial = inspectJournal($journalPath, $manifest, $candidate, $run);
    test($initial['status'] === 'INSTALLER' && $initial['recovery_required'] && !$initial['automatic_resume']);
    rejects(fn() => $ledger->append($handle, 'INSTALLER_COMPLETED'));
    rejects(fn() => $ledger->recordStep($handle, 'STEP_COMPLETED', $parts['installer'][0]));
    foreach ($parts['installer'] as $index => $step) {
        $ledger->recordStep($handle, 'STEP_STARTED', $step);
        if ($index === 0) {
            $interrupted = inspectJournal($journalPath, $manifest, $candidate, $run);
            test($interrupted['step_interrupted'] && $interrupted['completed'] === 0);
            rejects(fn() => $ledger->recordStep($handle, 'STEP_STARTED', $step));
        }
        $ledger->recordStep($handle, 'STEP_COMPLETED', $step);
    }
    $ledger->append($handle, 'INSTALLER_COMPLETED');
    $checkpoint = $ledger->checkpoint('INSTALLER_COMPLETE');
    $waitingDba = inspectJournal($journalPath, $manifest, $candidate, $run, $checkpoint['journal_sha256']);
    test($waitingDba['status'] === 'DBA' && $waitingDba['completed'] === 9 && $waitingDba['incomplete']);
    rejects(fn() => $ledger->checkpoint('CREATION_COMPLETE'));
    $dba = array_replace($evidence, ['phase' => 'BD03_QA_DBA_COMPLETED', 'execution' => $checkpoint, 'nonce' => str_repeat('d', 64), 'issued_at' => $checkpoint['checkpoint_at']]);
    $dba['dba_creation']['completed'] = true;
    [$dbaPayload, $dbaSignature] = signOffline($dba, $key);
    $receipt = verifyIndependentEvidence($dbaPayload, $dbaSignature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_DBA_COMPLETED', $checkpoint);
    verifyDbaCompletion($receipt, $actor, $parts['dba'], $definer);
    verifyCurrentCheckpoint($journalPath, $checkpoint);
    reserveEvidenceNonce($testDir, $receipt['nonce'], $target);
    $ledger->recordReceipt($handle, 'DBA_COMPLETED', $checkpoint, $dbaPayload);
    rejects(fn() => $ledger->recordReceipt($handle, 'DBA_COMPLETED', $checkpoint, $dbaPayload));
    rejects(fn() => verifyCurrentCheckpoint($journalPath, $checkpoint));
    $final = $ledger->checkpoint('CREATION_COMPLETE');
    test(inspectJournal($journalPath, $manifest, $candidate, $run)['status'] === 'POSTFLIGHT');
    $definition = $parts['dba'][1];
    $expectedRoutines = [$definition['id'] => $definition];
    $postInventory = $routineInventory;
    $postInventory['entries'] = [$definition['id'] => [
        'definition_sha256' => hash('sha256', $definition['sql']),
        'definer' => $definer['user'].'@'.$definer['host'], 'security_mode' => 'DEFINER',
        'creation_context' => $context,
    ]];
    $post = array_replace($evidence, [
        'phase' => 'BD03_QA_POSTFLIGHT', 'execution' => $final, 'nonce' => str_repeat('f', 64),
        'issued_at' => $final['checkpoint_at'], 'routine_inventory' => $postInventory,
    ]);
    [$postPayload, $postSignature] = signOffline($post, $key);
    $receipt = verifyIndependentEvidence($postPayload, $postSignature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_POSTFLIGHT', $final);
    reserveEvidenceNonce($testDir, $receipt['nonce'], $target);
    verifyRoutineInventory($receipt, $routineVerifier, $target, $expectedRoutines, $definer);
    $ledger->recordReceipt($handle, 'POSTFLIGHT_VERIFIED', $final, $postPayload);
    $installed = inspectJournal($journalPath, $manifest, $candidate, $run, $ledger->digest());
    test($receipt === $post && $installed['status'] === 'POSTFLIGHT_VERIFIED' && !$installed['incomplete'] && !$installed['automatic_resume']);
    test($installed['anchor']['kind'] === 'EXTERNAL_FINAL_SHA256' && $installed['anchor']['covered_bytes'] === $installed['anchor']['journal_bytes']);
    $unconfirmed = inspectJournal($journalPath, $manifest, $candidate, $run);
    test($unconfirmed['status'] === 'POSTFLIGHT_UNCONFIRMED' && $unconfirmed['recorded_status'] === 'POSTFLIGHT_VERIFIED');
    test($unconfirmed['recovery_required'] && $unconfirmed['incomplete'] && $unconfirmed['anchor']['kind'] === 'NONE');
    $anchor = verifyJournalCheckpointReceipt($postPayload, $postSignature, $public);
    $inspection = inspectJournal($journalPath, $manifest, $candidate, $run, null, $anchor);
    test($inspection['status'] === 'POSTFLIGHT_UNCONFIRMED' && $inspection['recovery_required'] && !$inspection['supplied_digest_matched']);
    test($inspection['anchor']['covered_stage'] === 'CREATION_COMPLETE' && $inspection['anchor']['covered_bytes'] < $inspection['anchor']['journal_bytes']);
    $intact = file_get_contents($journalPath);
    test(hash('sha256', $intact) === $inspection['journal_sha256']);
    $cutPath = $testDir.DIRECTORY_SEPARATOR.'truncated-at-boundary.jsonl';
    file_put_contents($cutPath, substr($intact, 0, $inspection['anchor']['covered_bytes']));
    rejects(fn() => inspectJournal($cutPath, $manifest, $candidate, $run, $ledger->digest()));
    $partial = inspectJournal($cutPath, $manifest, $candidate, $run, null, $anchor);
    test($partial['status'] === 'POSTFLIGHT' && $partial['incomplete'] && $partial['recovery_required']);
    $dbaAnchor = verifyJournalCheckpointReceipt($dbaPayload, $dbaSignature, $public);
    $dbaInspection = inspectJournal($journalPath, $manifest, $candidate, $run, null, $dbaAnchor);
    test($dbaInspection['anchor']['covered_stage'] === 'INSTALLER_COMPLETE' && $dbaInspection['anchor']['covered_bytes'] < $inspection['anchor']['covered_bytes']);
    rejects(fn() => inspectJournal($journalPath, $manifest, $candidate, $run, $ledger->digest(), $anchor));
    rejects(fn() => verifyJournalCheckpointReceipt($postPayload, $postSignature, $approvalPublic));
    rejects(fn() => verifyJournalCheckpointReceipt($payload, $signature, $public));
    $unmatched = $post;
    $unmatched['execution']['journal_sha256'] = str_repeat('9', 64);
    [$unmatchedPayload, $unmatchedSignature] = signOffline($unmatched, $key);
    $unmatchedAnchor = verifyJournalCheckpointReceipt($unmatchedPayload, $unmatchedSignature, $public);
    rejects(fn() => inspectJournal($journalPath, $manifest, $candidate, $run, null, $unmatchedAnchor));
    $otherRun = $post;
    $otherRun['execution']['id'] = str_repeat('8', 64);
    [$otherRunPayload, $otherRunSignature] = signOffline($otherRun, $key);
    $otherRunAnchor = verifyJournalCheckpointReceipt($otherRunPayload, $otherRunSignature, $public);
    rejects(fn() => inspectJournal($journalPath, $manifest, $candidate, $run, null, $otherRunAnchor));
    $wrongStage = $post;
    $wrongStage['execution']['journal_sha256'] = $checkpoint['journal_sha256'];
    [$mismatchPayload, $mismatchSignature] = signOffline($wrongStage, $key);
    $mismatchAnchor = verifyJournalCheckpointReceipt($mismatchPayload, $mismatchSignature, $public);
    rejects(fn() => inspectJournal($journalPath, $manifest, $candidate, $run, null, $mismatchAnchor));
    $history = array_replace($post, ['issued_at' => $now - 1800, 'expires_at' => $now - 1700]);
    $history['execution']['checkpoint_at'] = $now - 1810;
    [$oldPayload, $oldSignature] = signOffline($history, $key);
    $historyAnchor = verifyJournalCheckpointReceipt($oldPayload, $oldSignature, $public);
    test(inspectJournal($journalPath, $manifest, $candidate, $run, null, $historyAnchor)['recovery_required']);
    rejects(fn() => verifyIndependentEvidence($oldPayload, $oldSignature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_POSTFLIGHT', $final));
    verifyOfflineCli($tables, $objects, $manifestData, $files, $evidence, $approval, $key, $approvalKey, $approvalPublic, [
        'journal' => $journalPath, 'manifest' => $manifest, 'candidate' => $candidate, 'run' => $run,
        'payload' => $postPayload, 'signature' => $postSignature,
    ]);
    rejects(fn() => $ledger->recordReceipt($handle, 'POSTFLIGHT_VERIFIED', $final, $postPayload));
    rejects(fn() => inspectJournal($journalPath, $manifest, $candidate, str_repeat('8', 64)));
    rejects(fn() => inspectJournal($journalPath, $manifest, $candidate, $run, $final['journal_sha256']));
    $badInventory = $postInventory;
    $badInventory['entries'][$definition['id']]['creation_context']['sql_mode'] = 'ANSI_QUOTES';
    rejects(fn() => verifyRoutineInventory(['routine_inventory' => $badInventory], $routineVerifier, $target, $expectedRoutines, $definer));
    $badInventory = $postInventory;
    $badInventory['entries'][$definition['id']]['definition_sha256'] = null;
    rejects(fn() => verifyRoutineInventory(['routine_inventory' => $badInventory], $routineVerifier, $target, $expectedRoutines, $definer));
    $badInventory = $postInventory;
    $badInventory['entries'][$definition['id']]['security_mode'] = 'INVOKER';
    rejects(fn() => verifyRoutineInventory(['routine_inventory' => $badInventory], $routineVerifier, $target, $expectedRoutines, $definer));
    rejects(fn() => verifyRoutineInventory($receipt, $routineVerifier, $target, [], $definer));
    rejects(fn() => verifyRoutineInventory($evidence, $routineVerifier, $target, $expectedRoutines, $definer));
    rejects(fn() => verifyRoutineInventory([], $routineVerifier, $target, [], $definer));
    foreach (array_keys($routineScope['coverage']) as $scope) {
        $badScope = $routineScope;
        unset($badScope['coverage'][$scope]);
        rejects(fn() => verifyRoutineInventory(['routine_inventory' => array_replace($routineInventory, ['effective_privileges' => $badScope])], $routineVerifier, $target, [], $definer));
    }
    $extra = [
        ['type' => 'GLOBAL', 'schema' => '', 'privilege' => 'SELECT'],
        ['type' => 'SCHEMA', 'schema' => 'other_qa'],
        ['type' => 'SCHEMA', 'privilege' => 'SELECT'],
        ['type' => 'TABLE', 'object' => 'sample', 'privilege' => 'SELECT'],
        ['type' => 'COLUMN', 'object' => 'sample', 'column' => 'id', 'privilege' => 'SELECT'],
        ['type' => 'ROUTINE', 'object' => 'sample', 'routine_type' => 'PROCEDURE', 'privilege' => 'EXECUTE'],
    ];
    foreach ($extra as $tuple) {
        $badScope = $routineScope;
        $badScope['tuples'][] = array_replace($routineScope['tuples'][0], $tuple);
        rejects(fn() => verifyRoutineInventory(['routine_inventory' => array_replace($routineInventory, ['effective_privileges' => $badScope])], $routineVerifier, $target, [], $definer));
    }
    $withGrantOption = $routineScope;
    $withGrantOption['tuples'][0]['grantable'] = 'YES';
    rejects(fn() => verifyRoutineVerifierPrivileges($withGrantOption, $routineVerifier, $target));
    $withInheritedRole = $routineScope;
    $withInheritedRole['roles']['inherited'] = ['role_example'];
    rejects(fn() => verifyRoutineVerifierPrivileges($withInheritedRole, $routineVerifier, $target));
    $withoutPublic = $routineScope;
    unset($withoutPublic['roles']['public_included']);
    rejects(fn() => verifyRoutineVerifierPrivileges($withoutPublic, $routineVerifier, $target));
    $legacyInventory = $routineInventory;
    unset($legacyInventory['effective_privileges']);
    rejects(fn() => verifyRoutineInventory(['routine_inventory' => $legacyInventory], $routineVerifier, $target, [], $definer));
    $foreignScope = array_replace($routineInventory, ['schema' => 'other_qa']);
    rejects(fn() => verifyRoutineInventory(['routine_inventory' => $foreignScope], $routineVerifier, $target, [], $definer));
    $invalidObserver = array_replace($routineInventory, ['verifier' => $installer]);
    rejects(fn() => verifyRoutineInventory(['routine_inventory' => $invalidObserver], $routineVerifier, $target, [], $definer));
    rejects(fn() => reserveEvidenceNonce($testDir, $receipt['nonce'], $aliasTarget));
    rejects(fn() => verifyIndependentEvidence($postPayload, $postSignature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_DBA_COMPLETED', $checkpoint));
    $differentRun = array_replace($final, ['id' => str_repeat('8', 64)]);
    rejects(fn() => verifyIndependentEvidence($postPayload, $postSignature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_POSTFLIGHT', $differentRun));
    $differentJournal = array_replace($final, ['journal_sha256' => str_repeat('9', 64)]);
    rejects(fn() => verifyIndependentEvidence($postPayload, $postSignature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_POSTFLIGHT', $differentJournal));
    [$stalePayload, $staleSignature] = signOffline(array_replace($post, ['issued_at' => $final['checkpoint_at'] - 1]), $key);
    rejects(fn() => verifyIndependentEvidence($stalePayload, $staleSignature, $public, $manifest, $candidate, $target, $identities, 'BD03_QA_POSTFLIGHT', $final));
} finally {
    fclose($handle);
    foreach (glob($testDir.DIRECTORY_SEPARATOR.'*') as $file) unlink($file);
    rmdir($testDir);
}
$probe = tempnam(sys_get_temp_dir(), 'bd03-journal-');
$handle = fopen($probe, 'r+b');
try {
    $oneStep = ['installer' => [$parts['installer'][0]], 'dba' => []];
    $ledger = Bd03Journal::start($handle, $run, $manifest, $candidate, $target, $payload, $oneStep);
    $ledger->recordStep($handle, 'STEP_STARTED', $oneStep['installer'][0]);
    $ledger->recordFailure($handle);
    $failed = inspectJournal($probe, $manifest, $candidate, $run);
    test($failed['status'] === 'FAILED' && $failed['failed_phase'] === 'INSTALLER' && $failed['step_interrupted']);
    rejects(fn() => $ledger->recordStep($handle, 'STEP_COMPLETED', $oneStep['installer'][0]));
    $original = file_get_contents($probe);
    $records = explode("\n", rtrim($original, "\n"));
    fseek($handle, 0);
    ftruncate($handle, 0);
    fwrite($handle, $original.$records[2]."\n");
    fflush($handle);
    rejects(fn() => inspectJournal($probe, $manifest, $candidate, $run));
    fseek($handle, 0);
    ftruncate($handle, 0);
    fwrite($handle, implode("\n", [$records[0], $records[2], $records[1]])."\n");
    fflush($handle);
    rejects(fn() => inspectJournal($probe, $manifest, $candidate, $run));
    fseek($handle, 0);
    ftruncate($handle, 0);
    fwrite($handle, str_replace('STEP_STARTED', 'STEP_COMPLETED', $original));
    fflush($handle);
    rejects(fn() => inspectJournal($probe, $manifest, $candidate, $run));
    fseek($handle, 0);
    ftruncate($handle, 0);
    fwrite($handle, substr($original, 0, -1));
    fflush($handle);
    rejects(fn() => inspectJournal($probe, $manifest, $candidate, $run));
    fseek($handle, 0);
    ftruncate($handle, 0);
    $ledger = Bd03Journal::start($handle, $run, $manifest, $candidate, $target, $payload, $oneStep);
    $ledger->recordStep($handle, 'STEP_STARTED', $oneStep['installer'][0]);
    $ledger->recordStep($handle, 'STEP_COMPLETED', $oneStep['installer'][0]);
    $ledger->append($handle, 'INSTALLER_COMPLETED');
    $checkpoint = $ledger->checkpoint('CREATION_COMPLETE');
    rejects(fn() => $ledger->recordReceipt($handle, 'DBA_COMPLETED', array_replace($checkpoint, ['stage' => 'INSTALLER_COMPLETE']), $dbaPayload));
    $ledger->recordReceipt($handle, 'POSTFLIGHT_VERIFIED', $checkpoint, $postPayload);
    test(inspectJournal($probe, $manifest, $candidate, $run)['status'] === 'POSTFLIGHT_UNCONFIRMED');
    $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', __DIR__.'/install.php', '--inspect-journal', $probe, $manifest, $candidate, $run, $ledger->digest()], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    demand(is_resource($process), 'Unable to run read-only journal inspection CLI');
    fclose($pipes[0]);
    $result = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    demand(proc_close($process) === 0, 'Read-only journal inspection failed: '.$error);
    $result = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
    test($result['automatic_resume'] === false && $result['supplied_digest_matched'] && $result['status'] === 'POSTFLIGHT_VERIFIED');
} finally {
    fclose($handle);
    unlink($probe);
}
echo "PASS $n offline assertions\n";
