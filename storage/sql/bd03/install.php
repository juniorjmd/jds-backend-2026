<?php
declare(strict_types=1);
// Installation engine candidate. Current compiler never emits an approved manifest.
// No credentials in arguments, no account creation, no GRANT, no automatic recovery.
if (PHP_SAPI !== 'cli') { exit(2); }
function demand(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function readJson(string $file): array { return json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR); }
function journal($handle,array $event): void {
    $line=json_encode($event,JSON_THROW_ON_ERROR).PHP_EOL;
    demand(fwrite($handle,$line)===strlen($line) && fflush($handle),'Journal write failed');
    if (function_exists('fsync')) demand(fsync($handle),'Journal sync failed');
}
function validateTarget(array $target): array {
    demand(isset($target['host'],$target['database'],$target['tenant'],$target['port'],$target['version']),'Incomplete authorized target');
    demand(!array_diff(array_keys($target),['host','database','tenant','port','version']),'Unexpected target fields');
    demand(is_string($target['host']) && in_array($target['host'],['localhost','127.0.0.1'],true),'Unauthorized target host');
    demand(is_string($target['database']) && preg_match('/^[A-Za-z0-9_]+$/D',$target['database'])===1,'Invalid target database');
    demand(is_string($target['tenant']) && preg_match('/^[A-Za-z0-9_-]+$/D',$target['tenant'])===1,'Invalid target tenant');
    demand(is_int($target['port']) && $target['port']>=1 && $target['port']<=65535,'Invalid target port');
    demand(is_string($target['version']) && preg_match('/^11\.5\.2$/D',$target['version'])===1,'Unauthorized MariaDB version');
    return ['host'=>$target['host'],'database'=>$target['database'],'tenant'=>$target['tenant'],'port'=>$target['port'],'version'=>$target['version']];
}
function expectedMariaDbVersion(array $target): string {
    return validateTarget($target)['version'].'-MariaDB';
}
function validateIdentity(array $identity,string $role): void {
    demand(($identity['role']??null)===$role,'Invalid '.$role.' identity role');
    demand(is_string($identity['user']??null) && preg_match('/^[A-Za-z0-9_]+$/D',$identity['user'])===1 && strtolower($identity['user'])!=='root','Invalid '.$role.' identity user');
    demand(is_string($identity['host']??null) && in_array($identity['host'],['localhost','127.0.0.1'],true),'Invalid '.$role.' identity host');
}
function validateIdentitySeparation(array $installer,array $definer,array $runtime): void {
    validateIdentity($installer,'installer');
    validateIdentity($definer,'definer');
    validateIdentity($runtime,'runtime');
    $identities=[strtolower($installer['user'].'@'.$installer['host']),strtolower($definer['user'].'@'.$definer['host']),strtolower($runtime['user'].'@'.$runtime['host'])];
    demand(count($identities)===count(array_unique($identities)),'Installer, definer and runtime identities must differ');
}
function canonicalTargetLockKey(array $target): string {
    $target = validateTarget($target);
    // Both approved spellings are explicitly connected over IPv4 TCP.
    return '127.0.0.1:'.$target['port'].':'.strtolower($target['database']);
}

function assertWindowsManagedPath(string $path, bool $container): void {
    demand(preg_match('/\AC:\\\\ProgramData\\\\JDS\\\\BD03\\\\(?:locks|nonces|journals)(?:\\\\[a-f0-9.-]+)?\z/D', $path) === 1, 'Invalid managed Windows path');
    $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$current = [System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$admins = 'S-1-5-32-544'
$system = 'S-1-5-18'
$windowsPath = '__CHECK_PATH__'
$item = Get-Item -LiteralPath $windowsPath -Force
if ($item.PSIsContainer -ne __CHECK_CONTAINER__) { exit 1 }
while ($null -ne $item) {
    if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { exit 1 }
    $acl = Get-Acl -LiteralPath $item.FullName
    $owner = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
    $anchor = $item.FullName -ieq 'C:\' -or $item.FullName -ieq 'C:\ProgramData'
    if ($anchor) {
        if ($owner -notin @($admins,$system,'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')) { exit 1 }
    } elseif ($owner -notin @($admins,$system) -and ($item.PSIsContainer -or $owner -ne $current)) { exit 1 }
    $raw = New-Object System.Security.AccessControl.RawSecurityDescriptor -ArgumentList $acl.Sddl
    if ($null -eq $raw.DiscretionaryAcl) { exit 1 }
    $rights = if ($anchor) { 0x500D0040 } else { 0x500D0156 }
    $writers = @($admins,$system,$current)
    foreach ($rule in $acl.GetAccessRules($true,$true,[System.Security.Principal.SecurityIdentifier])) {
        if ($anchor -and ($rule.PropagationFlags -band [System.Security.AccessControl.PropagationFlags]::InheritOnly)) { continue }
        if ($rule.AccessControlType -eq 'Allow' -and ([long]$rule.FileSystemRights -band $rights) -and $rule.IdentityReference.Value -notin $writers) { exit 1 }
    }
    $item = if ($item.PSIsContainer) { $item.Parent } else { $item.Directory }
}
exit 0
POWERSHELL;
    $script = str_replace(['__CHECK_PATH__', '__CHECK_CONTAINER__'], [$path, $container ? '$true' : '$false'], $script);
    $encoded = base64_encode(iconv('UTF-8', 'UTF-16LE', $script));
    $powershell = 'C:\\Windows\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    $process = proc_open([$powershell, '-NoProfile', '-NonInteractive', '-EncodedCommand', $encoded], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, null, null, ['bypass_shell' => true]);
    demand(is_resource($process), 'Unable to inspect Windows ACL');
    foreach ($pipes as $pipe) fclose($pipe);
    demand(proc_close($process) === 0, 'Managed Windows namespace ACL or link verification failed');
}

function managedNamespace(string $name): string {
    demand(in_array($name, ['locks', 'nonces', 'journals'], true), 'Unknown managed namespace');
    if (PHP_OS_FAMILY === 'Windows') {
        $path = 'C:\\ProgramData\\JDS\\BD03\\'.$name;
        assertWindowsManagedPath($path, true);
        return $path;
    }
    demand(function_exists('posix_geteuid'), 'Unable to verify POSIX namespace identity');
    $path = '/var/lock/JDS/BD03/'.$name;
    for ($parent = $path; ; $parent = dirname($parent)) {
        clearstatcache(true, $parent);
        $stat = @lstat($parent);
        demand(is_array($stat) && ($stat['mode'] & 0170000) === 0040000, 'Managed POSIX namespace is missing or linked');
        demand(($stat['mode'] & 0022) === 0 && ($stat['uid'] === 0 || ($parent === $path && $stat['uid'] === posix_geteuid())), 'Unsafe POSIX namespace ownership or permissions');
        if ($parent === '/') break;
    }
    return $path;
}

function acquireTargetLock(array $target) {
    $root = managedNamespace('locks');
    $path = $root.DIRECTORY_SEPARATOR.hash('sha256', canonicalTargetLockKey($target)).'.lock';
    clearstatcache(true, $path);
    $stat = @lstat($path);
    if ($stat !== false) {
        demand(($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] === 1, 'Unsafe target lock file');
        if (PHP_OS_FAMILY === 'Windows') assertWindowsManagedPath($path, false);
        else demand($stat['uid'] === posix_geteuid() && ($stat['mode'] & 0077) === 0, 'Unsafe target lock file permissions');
    }
    $mask = umask(0077);
    try {
        $handle = @fopen($path, $stat === false ? 'x+b' : 'r+b');
    } finally {
        umask($mask);
    }
    demand(is_resource($handle), 'Target lock unavailable or being created concurrently');
    try {
        $opened = fstat($handle);
        demand(is_array($opened) && ($opened['mode'] & 0170000) === 0100000 && $opened['nlink'] === 1, 'Unsafe opened target lock');
        demand($stat === false || ($stat['dev'] === $opened['dev'] && $stat['ino'] === $opened['ino']), 'Target lock identity changed');
        if (PHP_OS_FAMILY === 'Windows') assertWindowsManagedPath($path, false);
        demand(flock($handle, LOCK_EX | LOCK_NB), 'Target is already locked');
        return $handle;
    } catch (Throwable $error) {
        fclose($handle);
        throw $error;
    }
}
function releaseTargetLock($handle): void {
    if (is_resource($handle)) { flock($handle,LOCK_UN); fclose($handle); }
}
function main(array $argv): void {
    if (($argv[1] ?? null) === '--inspect-journal') {
        $prefix = null;
        $digest = null;
        if (count($argv) === 9 && $argv[6] === '--signed-prefix') {
            $payload = file_get_contents($argv[7]);
            $signature = file_get_contents($argv[8]);
            demand(is_string($payload) && is_string($signature), 'Signed checkpoint receipt unavailable');
            $prefix = verifyJournalCheckpointReceipt($payload, $signature, readEvidenceTrustKey());
        } else {
            demand(in_array(count($argv), [6, 7], true), 'Expected journal path, manifest SHA-256, candidate SHA-256, run ID and either final SHA-256 or --signed-prefix receipt signature');
            $digest = $argv[6] ?? null;
        }
        emitStatus(inspectJournal($argv[2], $argv[3], $argv[4], $argv[5], $digest, $prefix));
        return;
    }
    demand(in_array(count($argv),[4,5],true),'Expected manifest directory, SHA256, approval bundle and optional --execute');
    demand(count($argv)===4 || $argv[4]==='--execute','Unknown execution mode');
    $dir=$argv[1]; $raw=file_get_contents($dir.'/manifest.json');
    demand($raw!==false && hash('sha256',$raw)===$argv[2],'Manifest mismatch');
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $target=validateTarget($m['target']);
    $tables=readJson($dir.'/tables.json');
    $objects=readJson($dir.'/object-templates.json');
    demand(array_map(fn($v)=>hash('sha256',$v),$tables)===$m['table_sha256'],'Table integrity mismatch');
    demand(hash('sha256',json_encode($objects,JSON_THROW_ON_ERROR))===$m['object_metadata_sha256'],'Object metadata mismatch');
    // Verify signed bundle offline before considering any connection.
    // The signed review must resolve the compiler blockers; never self-promote.
    $bundle=realpath($argv[3]);
    demand($bundle!==false && is_dir($bundle),'Missing approval bundle');
    // Trust anchor is deployment-owned, not selected by the bundle or CLI.
    $trustPath=__DIR__.'/../../../../config/bd03-trust/public.pem';
    demand(is_file($trustPath),'Independent trust anchor not provisioned');
    $key=file_get_contents($trustPath);
    $evidenceKey = readEvidenceTrustKey();
    $payload=file_get_contents($bundle.'/approval.json');
    $signature=file_get_contents($bundle.'/approval.sig');
    demand(is_string($key) && is_string($payload) && is_string($signature),'Missing approval material');
    $manifestHash = $argv[2];
    $candidateHash = hash_file('sha256', __FILE__);
    demand(is_string($candidateHash), 'Unable to identify running installer');
    $approval = verifyApproval($payload, $signature, $key, $evidenceKey, $manifestHash, $candidateHash, $target);
    $files=[];
    foreach (['seed','context','plan','grants','owner','installer','runtime','exclusions'] as $name) {
        $files[$name]=file_get_contents($bundle.'/'.$name.'.json');
    }
    $files['evidence']=file_get_contents($bundle.'/evidence.json');
    $files['evidence_signature']=file_get_contents($bundle.'/evidence.sig');
    $files['evidence_public_key']=$evidenceKey;
    verifyInstallationBundle($approval,$files);
    $m=promoteManifest($m,$objects,$approval,$files);
    $prepared=prepareInstallation($m,$tables,$objects,$files,$target);
    [$installer, $owner, $runtime] = $identities = array_map(
        static fn(string $name): array => json_decode($files[$name], true, 512, JSON_THROW_ON_ERROR),
        ['installer', 'owner', 'runtime']
    );
    $excluded = json_decode($files['exclusions'], true, 512, JSON_THROW_ON_ERROR);
    $plan = json_decode($files['plan'], true, 512, JSON_THROW_ON_ERROR);
    $matrix = json_decode($files['grants'], true, 512, JSON_THROW_ON_ERROR);
    $seed = json_decode($files['seed'], true, 512, JSON_THROW_ON_ERROR);
    $required = requiredPrivileges($objects, $excluded, $plan['execution_identities'] ?? []);
    $partitions = partitionCreationSteps($prepared, $installer, $owner);
    $preinstall = verifyIndependentEvidence($files['evidence'], $files['evidence_signature'], $evidenceKey, $manifestHash, $candidateHash, $target, $identities, 'BD03_QA_PREINSTALL');
    verifyEffectivePrivileges($preinstall, $target, $required, $matrix, $installer, $owner, $runtime);
    verifyDbaCreationEvidence($preinstall, $prepared, $owner);
    $dbaActor = $approval['dba_actor'] ?? [];
    if ($partitions['dba'] !== []) {
        validateIdentity($dbaActor, 'dba');
        foreach ($identities as $identity) {
            demand(strcasecmp($dbaActor['user'], $identity['user']) !== 0, 'DBA actor must be independent of application identities');
        }
        demand(($preinstall['dba_creation']['actor'] ?? null) === $dbaActor, 'Preinstall approval does not cover the DBA actor');
    }
    $routineVerifier = $approval['routine_verifier'] ?? [];
    validateRoutineVerifier($routineVerifier, $identities, $dbaActor);
    verifyRoutineInventory($preinstall, $routineVerifier, $target, [], $owner);
    if (count($argv) === 4) {
        emitStatus(['status' => 'VERIFIED_OFFLINE', 'target' => $target, 'steps' => count($prepared)]);
        return;
    }
    demand(getenv('BD03_EXECUTION_RELEASE') === '1', 'Execution release is not enabled');
    demand(($approval['execution_authorized'] ?? false) === true, 'Independent execution approval required');
    $password = getenv('BD03_INSTALLER_PASSWORD');
    demand(is_string($password) && $password !== '', 'Installer password must be supplied by environment');
    $evidenceRoot = getenv('BD03_PHASE_EVIDENCE_DIR');
    demand(is_string($evidenceRoot) && is_dir($evidenceRoot), 'Independent phase evidence directory required');
    $journalDirectory = managedNamespace('journals');
    managedNamespace('nonces');
    $lock = acquireTargetLock($target);
    try {
        $db = connectInstaller($target, $installer['user'], $password);
        verifyInstallerIdentity($db, $installer);
        preflight($db, $target);
        demand($preinstall['expires_at'] > time() && $approval['expires_at'] > time(), 'Execution approval or preinstall evidence expired');
        consumeEvidenceNonce($preinstall['nonce'], $target);
        $runId = bin2hex(random_bytes(32));
        $journalPath = $journalDirectory.DIRECTORY_SEPARATOR.$runId.'.jsonl';
        $mask = umask(0077);
        try {
            $handle = @fopen($journalPath, 'x+b');
        } finally {
            umask($mask);
        }
        demand(is_resource($handle), 'Unable to reserve a new execution journal');
        try {
            $deadline = min($approval['expires_at'], time() + 600);
            $execution = Bd03Journal::start($handle, $runId, $manifestHash, $candidateHash, $target, $files['evidence'], $partitions);
            emitStatus(['status' => 'INSTALLER_STARTED', 'execution_id' => $runId, 'journal_sha256' => $execution->digest()]);
            installSteps($db, $partitions['installer'], $handle, $execution);
            if ($partitions['dba'] !== []) {
                $checkpoint = $execution->checkpoint('INSTALLER_COMPLETE');
                emitStatus(['status' => 'AWAITING_DBA', 'execution' => $checkpoint, 'actor' => $dbaActor, 'steps' => $partitions['dba']]);
                [$receipt, $signature] = awaitPhaseEvidence($evidenceRoot, $runId.'.dba', $deadline);
                $dba = verifyIndependentEvidence($receipt, $signature, $evidenceKey, $manifestHash, $candidateHash, $target, $identities, 'BD03_QA_DBA_COMPLETED', $checkpoint);
                verifyDbaCompletion($dba, $dbaActor, $partitions['dba'], $owner);
                verifyCurrentCheckpoint($journalPath, $checkpoint);
                consumeEvidenceNonce($dba['nonce'], $target);
                $execution->recordReceipt($handle, 'DBA_COMPLETED', $checkpoint, $receipt);
            }
            $checkpoint = $execution->checkpoint('CREATION_COMPLETE');
            emitStatus(['status' => 'AWAITING_POSTFLIGHT', 'execution' => $checkpoint]);
            [$receipt, $signature] = awaitPhaseEvidence($evidenceRoot, $runId.'.postflight', $deadline);
            $verified = verifyIndependentEvidence($receipt, $signature, $evidenceKey, $manifestHash, $candidateHash, $target, $identities, 'BD03_QA_POSTFLIGHT', $checkpoint);
            verifyCurrentCheckpoint($journalPath, $checkpoint);
            consumeEvidenceNonce($verified['nonce'], $target);
            postflight($db, $target, $m['expected_counts'] ?? [], $objects, $excluded, $installer, $owner, $runtime, $required, $matrix, $prepared, $seed, $m['missing_templates'] ?? [], $verified, $routineVerifier);
            verifyCurrentCheckpoint($journalPath, $checkpoint);
            $execution->recordReceipt($handle, 'POSTFLIGHT_VERIFIED', $checkpoint, $receipt);
            $inspection = inspectJournal($journalPath, $manifestHash, $candidateHash, $runId);
            demand($inspection['recorded_status'] === 'POSTFLIGHT_VERIFIED' && hash_equals($execution->digest(), $inspection['journal_sha256']), 'Incomplete execution journal');
        } catch (Throwable $error) {
            if (isset($execution)) {
                try {
                    verifyCurrentCheckpoint($journalPath, ['journal_sha256' => $execution->digest()]);
                    $execution->recordFailure($handle);
                } catch (Throwable) {
                    // Preserve a truncated or incomplete prefix for manual inspection.
                }
            }
            $message = $error instanceof PDOException ? 'Database verification failed; isolate target' : $error->getMessage();
            throw new RuntimeException('RECOVERY_REQUIRED: '.$message, 0, $error);
        } finally {
            fclose($handle);
        }
    } finally {
        releaseTargetLock($lock);
    }
    emitStatus([
        'status' => 'INSTALLED', 'target' => $target, 'steps' => count($prepared),
        'execution_id' => $runId, 'journal_sha256' => $inspection['journal_sha256'],
    ]);
}

function emitStatus(array $status): void {
    fwrite(STDOUT, json_encode($status, JSON_THROW_ON_ERROR).PHP_EOL);
    fflush(STDOUT);
}

function verifyCurrentCheckpoint(string $journalPath, array $checkpoint): void {
    demand(hash_file('sha256', $journalPath) === $checkpoint['journal_sha256'], 'Execution journal changed after checkpoint');
}

function awaitPhaseEvidence(string $directory, string $name, int $deadline): array {
    $path = $directory.DIRECTORY_SEPARATOR.$name;
    while (time() < $deadline) {
        clearstatcache();
        // The independent verifier publishes the raw signature first and the JSON atomically last.
        if (is_file($path.'.sig') && is_file($path.'.json')) {
            $payload = file_get_contents($path.'.json');
            $signature = file_get_contents($path.'.sig');
            demand(is_string($payload) && is_string($signature), 'Unable to read independent phase evidence');
            return [$payload, $signature];
        }
        usleep(250000);
    }
    throw new RuntimeException('Timed out waiting for independent phase evidence');
}

function verifyDbaCompletion(array $evidence, array $actor, array $steps, array $owner): void {
    verifyDbaCreationEvidence($evidence, $steps, $owner);
    $completion = $evidence['dba_creation'];
    demand(($completion['completed'] ?? null) === true && ($completion['actor'] ?? null) === $actor, 'DBA execution actor or completion is not attested');
}

function installSteps(PDO $db, array $steps, $handle, Bd03Journal $execution): void {
    foreach ($steps as $step) {
        demand(is_string($step['sql']) && stepHash($step) === $step['sha256'], 'Step integrity mismatch');
        $execution->recordStep($handle, 'STEP_STARTED', $step);
        if (isset($step['context'])) applyCreationContext($db, $step['context']);
        if (isset($step['params'])) {
            $statement = $db->prepare($step['sql']);
            $statement->execute($step['params']);
        } else {
            $db->exec($step['sql']);
        }
        $execution->recordStep($handle, 'STEP_COMPLETED', $step);
    }
    $execution->append($handle, 'INSTALLER_COMPLETED');
}
function inspectTarget(PDO $db,array $target): array {
    $identity=$db->query('SELECT DATABASE() AS db, @@port AS port, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
    demand($identity['db']===$target['database'] && (int)$identity['port']===$target['port'] && $identity['version']===expectedMariaDbVersion($target),'MariaDB server identity mismatch');
    $counts=[];
    foreach (['tables'=>"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'",'views'=>"SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()", 'triggers'=>"SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()"] as $key=>$sql) {
        $counts[$key]=(int)$db->query($sql)->fetchColumn();
    }
    return $counts;
}
function preflight(PDO $db, array $target): void {
    demand(array_sum(inspectTarget($db, $target)) === 0, 'RECOVERY_REQUIRED: target not empty');
    // Supplement the signed empty inventory with the routines this account can see now.
    $visible = $db->query('SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()')->fetchColumn();
    demand($visible !== false && (int) $visible === 0, 'RECOVERY_REQUIRED: routine visible in preflight');
}
function postflight(PDO $db,array $target,array $expected,array $objects,array $excluded,array $installer,array $owner,array $runtime,array $required,array $matrix,array $prepared,array $seed,array $allowedMissing,array $evidence,array $routineVerifier): void {
    $installed=postflightObjectKeys($objects,$excluded,$allowedMissing);
    $expected=postflightExpectedCounts($expected,$excluded);
    validatePostflightInputs($expected,$installed,$target,$installer,$owner,$runtime);
    $definitions = preparedDefinitions($prepared, $excluded);
    $routines = array_filter($definitions, static fn(array $definition): bool => isRoutineKey($definition['id']));
    verifyRoutineInventory($evidence, $routineVerifier, $target, $routines, $owner);
    $counts = inspectTarget($db, $target) + ['routines' => count($routines)];
    ksort($counts);
    ksort($expected);
    demand($counts === $expected, 'Postflight count mismatch; isolate target');
    demand((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")->fetchColumn()===0,'Non-InnoDB table');
    validateIdentitySeparation($installer,$owner,$runtime);
    verifyTableInventory($db, $target, $definitions);
    $visibleObjects = array_values(array_filter($installed, static fn(string $id): bool => !isRoutineKey($id)));
    verifyObjectInventory($db, $target, $visibleObjects, $owner, $definitions);
    verifyTechnicalTables($db,$target,['estado_registro','perfiles','perfil_usuario','perfil_recurso']);
    verifySeedState($db,$target,$seed);
    verifyRelationships($db,$target,$seed);
    verifyEffectivePrivileges($evidence,$target,$required,$matrix,$installer,$owner,$runtime);
}
function postflightExpectedCounts(array $expected,array $excluded): array {
    foreach ($excluded as $key) {
        $type=strtoupper((string)strstr($key,':',true));
        $field=in_array($type,['PROCEDURE','FUNCTION'],true)?'routines':strtolower($type).'s';
        if (array_key_exists($field,$expected)) {
            demand($expected[$field]>0,'Excluded object count underflow');
            --$expected[$field];
        }
    }
    return $expected;
}
function postflightObjectKeys(array $objects,array $excluded,array $allowedMissing=[]): array {
    demand(array_is_list($excluded) && count($excluded)===count(array_unique($excluded)),'Invalid excluded objects');
    demand(!array_diff($excluded,array_merge(array_keys($objects),$allowedMissing)),'Unknown excluded object');
    return array_values(array_diff(array_keys($objects),$excluded));
}
function validatePostflightInputs(array $expected,array $objects,array $target,array $installer,array $owner,array $runtime): void {
    demand($expected!==[],'Postflight counts are required');
    demand($objects!==[],'Postflight object inventory is required');
    validateIdentitySeparation($installer,$owner,$runtime);
    demand(validateTarget($target)['database']!=='','Postflight target is required');
}
function verifyCreateDefinition(PDO $db, string $type, string $name, array $definition): void {
    $context = $definition['context'];
    applyCreationContext($db, $context);
    $row = $db->query('SHOW CREATE '.$type.' `'.str_replace('`', '``', $name).'`')->fetch(PDO::FETCH_ASSOC);
    demand(is_array($row), 'SHOW CREATE unavailable for '.$type.':'.$name);
    verifyCreationRecord($type, $definition, array_change_key_case($row, CASE_LOWER));
}

function verifyCreationRecord(string $type, array $definition, array $row): void {
    $context = $definition['context'];
    $field = $type === 'TRIGGER' ? 'sql original statement' : 'create '.strtolower($type);
    // An unreviewed difference is not equivalent; keep literals and comments byte-exact.
    demand(($row[$field] ?? null) === $definition['sql'], 'Postflight creation definition mismatch for '.$definition['id']);
    if (in_array($type, ['PROCEDURE', 'FUNCTION', 'TRIGGER'], true)) {
        demand(($row['sql_mode'] ?? null) === $context['sql_mode'], 'Persisted SQL mode mismatch');
        demand(($row['database collation'] ?? null) === $context['database_collation'], 'Persisted database collation mismatch');
    }
    if ($type !== 'TABLE') {
        foreach (['character_set_client', 'collation_connection'] as $key) {
            demand(($row[$key] ?? null) === $context[$key], 'Persisted creation context mismatch');
        }
    }
}

function verifyTableInventory(PDO $db, array $target, array $definitions): void {
    $schema = validateTarget($target)['database'];
    foreach ($definitions as $key => $definition) {
        if (!str_starts_with($key, 'TABLE:')) continue;
        $name = substr($key, 6);
        $statement = $db->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND TABLE_TYPE='BASE TABLE'");
        $statement->execute([$schema, $name]);
        demand($statement->fetchColumn() === 'InnoDB', 'Table is not InnoDB: '.$name);
        verifyCreateDefinition($db, 'TABLE', $name, $definition);
    }
}

function verifyObjectInventory(PDO $db, array $target, array $expected, array $definer, array $definitions): void {
    $schema = validateTarget($target)['database'];
    $actual = [];
    foreach ([
        'VIEW' => "SELECT TABLE_NAME AS object_name, DEFINER, SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ?",
        'TRIGGER' => "SELECT TRIGGER_NAME AS object_name, DEFINER, 'DEFINER' AS SECURITY_TYPE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?",
    ] as $type => $sql) {
        $statement = $db->prepare($sql);
        $statement->execute([$schema]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            demand($row['DEFINER'] === $definer['user'].'@'.$definer['host'], 'Unexpected object definer');
            $key = $type.':'.$row['object_name'];
            demand(isset($definitions[$key]) && $row['SECURITY_TYPE'] === $definitions[$key]['security_mode'], 'Unexpected object security mode');
            $actual[] = $key;
            verifyCreateDefinition($db, $type, (string) $row['object_name'], $definitions[$key]);
        }
    }
    sort($actual);
    sort($expected);
    demand($actual === $expected, 'Postflight object inventory mismatch');
}

function isRoutineKey(string $key): bool {
    return str_starts_with($key, 'PROCEDURE:') || str_starts_with($key, 'FUNCTION:');
}

function validateRoutineVerifier(array $verifier, array $identities, array $dbaActor): void {
    validateIdentity($verifier, 'verifier');
    demand(count($verifier) === 3, 'Unexpected routine verifier identity fields');
    foreach ($identities as $identity) {
        demand(strcasecmp($verifier['user'], $identity['user']) !== 0, 'Routine verifier must be independent of application identities');
    }
    if ($dbaActor !== []) {
        demand(strcasecmp($verifier['user'], $dbaActor['user']) !== 0, 'Routine verifier must be independent of DBA creation');
    }
}

/** Use the signed independent inventory because installer visibility is not authoritative. */
function verifyRoutineInventory(array $evidence, array $verifier, array $target, array $routines, array $owner): void {
    $observed = $evidence['routine_inventory'] ?? [];
    demand(is_array($observed) && ($observed['complete'] ?? null) === true, 'Complete independent routine inventory required');
    $actor = $observed['verifier'] ?? null;
    demand(is_array($actor) && count($actor) === 3 && ($actor['role'] ?? null) === $verifier['role']
        && ($actor['user'] ?? null) === $verifier['user'] && ($actor['host'] ?? null) === $verifier['host'], 'Unexpected routine verifier');
    demand(($observed['schema'] ?? null) === $target['database'], 'Routine inventory schema mismatch');
    demand(count($observed) === 5, 'Unexpected or legacy routine inventory fields');
    verifyRoutineVerifierPrivileges($observed['effective_privileges'] ?? [], $verifier, $target);
    $entries = $observed['entries'] ?? null;
    demand(is_array($entries) && count($entries) === count($routines) && !array_diff_key($routines, $entries), 'Routine inventory coverage mismatch');
    foreach ($routines as $id => $definition) {
        $entry = $entries[$id];
        demand(is_array($entry) && ($entry['definition_sha256'] ?? null) === hash('sha256', $definition['sql']), 'Routine definition mismatch: '.$id);
        demand(($entry['definer'] ?? null) === $owner['user'].'@'.$owner['host']
            && ($entry['security_mode'] ?? null) === $definition['security_mode'], 'Routine execution metadata mismatch: '.$id);
        $context = $entry['creation_context'] ?? null;
        demand(is_array($context) && count($context) === 4, 'Incomplete routine creation context: '.$id);
        foreach (['sql_mode', 'database_collation', 'character_set_client', 'collation_connection'] as $field) {
            demand(is_string($context[$field] ?? null) && $context[$field] === $definition['context'][$field], 'Routine creation context mismatch: '.$id);
        }
    }
}

function verifyRoutineVerifierPrivileges(array $inventory, array $verifier, array $target): void {
    $coverage = $inventory['coverage'] ?? null;
    $scopes = ['global', 'schema', 'table', 'column', 'routine', 'roles', 'grant_option'];
    demand(count($inventory) === 3 && is_array($coverage) && count($coverage) === count($scopes), 'Incomplete effective privilege inventory for routine verifier');
    foreach ($scopes as $scope) {
        demand(($coverage[$scope] ?? null) === true, 'Unverified routine verifier privilege scope: '.$scope);
    }
    $roles = $inventory['roles'] ?? null;
    demand(is_array($roles) && count($roles) === 5 && ($roles['public_included'] ?? null) === true, 'Incomplete effective role inventory for routine verifier');
    foreach (['direct', 'default', 'active', 'inherited'] as $scope) {
        demand(($roles[$scope] ?? null) === [], 'Unexpected routine verifier role assignment: '.$scope);
    }
    $expected = [
        'role' => 'verifier', 'phase' => 'verification', 'user' => $verifier['user'], 'host' => $verifier['host'],
        'schema' => $target['database'], 'grantable' => 'NO',
    ] + privilegeDescriptor('SHOW CREATE ROUTINE');
    $tuples = $inventory['tuples'] ?? null;
    demand(is_array($tuples) && array_is_list($tuples) && count($tuples) === 1 && is_array($tuples[0])
        && privilegeTupleKey($tuples[0]) === privilegeTupleKey($expected), 'Routine verifier effective privileges differ from the approved minimum');
}

function preparedDefinitions(array $prepared, array $excluded): array {
    $definitions = [];
    foreach ($prepared as $step) {
        $id = $step['id'];
        if (!str_starts_with($id, 'SEED:') && !in_array($id, $excluded, true)) $definitions[$id] = $step;
    }
    return $definitions;
}

function verifyTechnicalTables(PDO $db,array $target,array $tables): void {
    $schema=validateTarget($target)['database'];
    foreach ($tables as $table) {
        $statement=$db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND TABLE_TYPE=\'BASE TABLE\' AND ENGINE=\'InnoDB\'');
        $statement->execute([$schema,$table]);
        demand((int)$statement->fetchColumn()===1,'Missing technical table '.$table);
    }
    foreach (['estado_registro','perfiles'] as $table) {
        $statement=$db->prepare('SELECT COUNT(*) FROM `'.$schema.'`.`'.$table.'`');
        $statement->execute();
        demand((int)$statement->fetchColumn()>0,'Missing technical rows in '.$table);
    }
}
function technicalAdmin(array $seed): array {
    $admin = $seed['technical_admin'] ?? [];
    demand(is_array($admin) && ($admin['profile'] ?? null) === 'technical_admin', 'Missing technical administrator');
    foreach (['user_id', 'profile_id'] as $key) {
        demand(is_int($admin[$key] ?? null) && $admin[$key] > 0, 'Invalid technical administrator ID');
    }
    demand(($admin['operational_privileges'] ?? null) === [], 'Technical administrator cannot receive operational privileges');
    demand(!array_diff(array_keys($admin), ['user_id', 'profile_id', 'profile', 'operational_privileges']), 'Unexpected technical administrator fields');
    return $admin;
}

function verifySeedState(PDO $db, array $target, array $seed): void {
    demand(($seed['status'] ?? null) === 'approved', 'Postflight seed is not approved');
    $admin = technicalAdmin($seed);
    $schema = validateTarget($target)['database'];
    $user = $db->prepare('SELECT COUNT(*) FROM `'.$schema.'`.`usuarios` WHERE `ID` = ?');
    $user->execute([$admin['user_id']]);
    demand((int) $user->fetchColumn() === 1, 'Postflight technical user must be unique');
    $profile = $db->prepare('SELECT `Perf_Nombre` FROM `'.$schema.'`.`perfiles` WHERE `id` = ?');
    $profile->execute([$admin['profile_id']]);
    demand($profile->fetchAll(PDO::FETCH_COLUMN) === [$admin['profile']], 'Postflight technical profile mismatch');
}

function verifyRelationships(PDO $db, array $target, array $seed): void {
    $admin = technicalAdmin($seed);
    $schema = validateTarget($target)['database'];
    $assignments = $db->prepare('SELECT `id_perfil` FROM `'.$schema.'`.`perfil_usuario` WHERE `id_usuario` = ?');
    $assignments->execute([$admin['user_id']]);
    $profiles = $assignments->fetchAll(PDO::FETCH_COLUMN);
    demand(count($profiles) === 1 && (string) $profiles[0] === (string) $admin['profile_id'], 'Postflight technical user must have exactly one approved profile');
    $resources = $db->prepare('SELECT COUNT(*) FROM `'.$schema.'`.`perfil_recurso` WHERE `id_perfil` = ?');
    $resources->execute([$admin['profile_id']]);
    demand((int) $resources->fetchColumn() === 0, 'Postflight technical profile has assigned resources');
}

/** Candidate integration primitives; CLI remains disabled until trusted approval is provisioned. */
function signerFingerprint(string $key): string {
    $public = openssl_pkey_get_public($key);
    demand($public !== false, 'Invalid provisioned public key');
    $details = openssl_pkey_get_details($public);
    demand(is_array($details) && isset($details['key']), 'Unable to identify provisioned public key');
    return hash('sha256', $details['key']);
}

function readEvidenceTrustKey(): string {
    $path = __DIR__.'/../../../../config/bd03-trust/evidence-public.pem';
    demand(is_file($path), 'Independent evidence trust anchor not provisioned');
    $key = file_get_contents($path);
    demand(is_string($key), 'Unable to read independent evidence trust anchor');
    return $key;
}

function verifyDocumentSignature(string $payload, string $signature, string $key): array {
    demand(openssl_verify($payload, $signature, $key, OPENSSL_ALGO_SHA256) === 1, 'Invalid independent signature');
    $document = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
    demand(is_array($document) && ($document['issuer_key_sha256'] ?? null) === signerFingerprint($key), 'Document issuer is not the provisioned signer');
    return $document;
}

function verifySignedDocument(string $payload, string $signature, string $key, int $maxLifetime): array {
    $document = verifyDocumentSignature($payload, $signature, $key);
    $now = time();
    $issued = $document['issued_at'] ?? null;
    $expires = $document['expires_at'] ?? null;
    demand(is_int($issued) && is_int($expires) && $issued <= $now && $expires > $now && $issued >= $now - $maxLifetime && $expires <= $issued + $maxLifetime, 'Signed document is outside its validity window');
    return $document;
}

function verifyApproval(string $payload, string $signature, string $key, string $evidenceKey, string $manifestHash, string $candidateHash, array $target): array {
    demand(signerFingerprint($key) !== signerFingerprint($evidenceKey), 'Approval and evidence signers must be independent');
    $approval = verifySignedDocument($payload, $signature, $key, 86400);
    verifyCandidateBinding($approval, $manifestHash, $candidateHash, $target);
    demand(($approval['purpose'] ?? null) === 'BD03_QA_INSTALL', 'Approval purpose mismatch');
    return $approval;
}

function verifyCandidateBinding(array $document, string $manifestHash, string $candidateHash, array $target): void {
    demand(preg_match('/^[a-f0-9]{64}$/D', $candidateHash) === 1 && $candidateHash !== $manifestHash, 'Missing independent candidate digest');
    demand(($document['manifest_sha256'] ?? null) === $manifestHash && ($document['candidate_sha256'] ?? null) === $candidateHash && validateTarget($document['target'] ?? []) === $target, 'Signed candidate, manifest or target mismatch');
}

function renderObject(array $object,array $approved,string $owner,string $host): string {
    demand(preg_match('/^[A-Za-z0-9_]+$/D',$owner)===1 && strtolower($owner)!=='root' && in_array($host,['localhost','127.0.0.1'],true),'Invalid dedicated owner identity');
    $sql=$object['template'];
    demand(substr_count($sql,'{{TENANT_DEFINER}}')===1,'Invalid owner marker');
    $sql=str_replace('{{TENANT_DEFINER}}',"`".$owner."`@`".$host."`",$sql);
    demand(!str_contains($sql,'{{ID_EMPLEADO_FALLBACK_SIN_RELACION}}'),'D04 requires a reviewed employee relation, not a fallback ID');
    foreach (['ID_TIPO_DOCUMENTO_FILTER','ID_DOCUMENTO_APERTURA_CAJA'] as $marker) {
        if (str_contains($sql,'{{'.$marker.'}}')) {
            demand(isset($approved[$marker]) && is_int($approved[$marker]) && $approved[$marker]>0,'Unresolved approved identifier');
            $sql=str_replace('{{'.$marker.'}}',(string)$approved[$marker],$sql);
        }
    }
    demand(!str_contains($sql,'{{'),'Unresolved marker');
    return $sql;
}
function connectInstaller(array $target,string $user,string $password): PDO {
    demand($user!=='' && strtolower($user)!=='root' && $password!=='','Dedicated installer required');
    $target=validateTarget($target);
    return new PDO('mysql:host=127.0.0.1;port='.$target['port'].';dbname='.$target['database'].';charset=utf8mb4',$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
}
function validateCreationContext(array $context): void {
    foreach (['character_set_client','collation_connection','database_collation'] as $key) {
        demand(isset($context[$key]) && is_string($context[$key]) && preg_match('/^[A-Za-z0-9_]+$/D',$context[$key])===1,'Unapproved creation context');
    }
    demand(isset($context['sql_mode']) && is_string($context['sql_mode']) && preg_match('/^(?:[A-Z][A-Z0-9_]*(?:,[A-Z][A-Z0-9_]*)*)?$/D',$context['sql_mode'])===1,'Unapproved SQL mode');
}

function applyCreationContext(PDO $db, array $context): void {
    validateCreationContext($context);
    demand($db->query('SELECT @@collation_database')->fetchColumn()===$context['database_collation'],'Database collation mismatch');
    $db->exec('SET SESSION sql_mode='.$db->quote($context['sql_mode']));
    $db->exec('SET SESSION character_set_client='.$db->quote($context['character_set_client']));
    $db->exec('SET SESSION collation_connection='.$db->quote($context['collation_connection']));
}

/** Offline verification of all independently signed installation inputs.
 * The caller must obtain the trusted key outside the artifact directory.
 * No database access is performed by this function.
 */
function verifyInstallationBundle(array $approval,array $files): void {
    $required=['seed','context','plan','grants','owner','installer','runtime','exclusions','evidence','evidence_signature','evidence_public_key'];
    demand(isset($approval['artifact_sha256']) && is_array($approval['artifact_sha256']),'Missing signed artifact hashes');
    foreach ($required as $key) {
        demand(isset($files[$key],$approval['artifact_sha256'][$key]) && is_string($files[$key]) && is_string($approval['artifact_sha256'][$key]),'Missing signed artifact');
        demand(hash_equals($approval['artifact_sha256'][$key],hash('sha256',$files[$key])),'Signed artifact mismatch');
    }
    demand(count($approval['artifact_sha256'])===count($required),'Unexpected signed artifact');
}

function prepareInstallation(array $m,array $tables,array $objects,array $files,array $target): array {
    $data=[];
    foreach (['seed','context','plan','grants','owner','installer','runtime','exclusions'] as $name) {
        $data[$name]=json_decode($files[$name],true,512,JSON_THROW_ON_ERROR);
    }
    $owner=$data['owner'];
    $excluded=$data['exclusions'];
    demand(is_array($excluded) && array_is_list($excluded),'Invalid exclusions');
    $order=$data['plan']['object_order'];
    demand(is_array($order) && array_is_list($order) && count($order)===count(array_unique($order)),'Invalid object order');
    demand(!array_intersect($order,$excluded),'Excluded object in plan');
    demand(!array_diff(array_keys($objects),array_merge($order,$excluded)) && !array_diff($order,array_keys($objects)),'Incomplete object plan');
    demand(count($m['table_order'])===count($tables) && count(array_unique($m['table_order']))===count($tables) && !array_diff(array_keys($tables),$m['table_order']),'Incomplete table plan');
    $steps=[];
    foreach ($m['table_order'] as $name) {
        $key = 'TABLE:'.$name;
        $context = $data['context'][$key] ?? [];
        validateCreationContext($context);
        $step = ['id' => $key, 'sql' => $tables[$name], 'context' => $context, 'phase' => 'installer'];
        $steps[] = $step + ['sha256' => stepHash($step)];
    }
    $seen=[];
    foreach ($order as $key) {
        $object=$objects[$key];
        demand(!array_diff($object['object_dependencies'],$seen),'Unresolved object dependency');
        demand(!array_diff($object['table_dependencies'],array_keys($tables)),'Unresolved table dependency');
        demand(($m['object_states'][$key]['approved']??false)===true,'Object not approved');
        demand(isset($data['context'][$key]),'Missing approved context');
        $sql=renderObject($object,$data['plan']['identifiers']??[],$owner['user'],$owner['host']);
        $context = $data['context'][$key];
        validateCreationContext($context);
        $securityMode = $object['security_mode'] ?? null;
        demand(in_array($securityMode, ['DEFINER', 'INVOKER'], true), 'Explicit SQL SECURITY review required');
        $step = ['id' => $key, 'sql' => $sql, 'context' => $context, 'phase' => 'dba', 'security_mode' => $securityMode];
        demand(creationPhase($step, $owner) === 'dba', 'DBA creation phase required');
        demand(($object['creation_phase'] ?? 'dba') === 'dba', 'Forbidden object creation phase');
        $steps[] = $step + ['sha256' => stepHash($step)];
        $seen[]=$key;
    }
    demand(($data['seed']['status']??null)==='approved','Seed not approved');
    demand(($data['grants']['status']??null)==='approved','Privileges not approved');
    $installer=$data['installer']; $runtime=$data['runtime'];
    validateIdentitySeparation($installer,$owner,$runtime);
    validatePrivilegeMatrix($data['grants'],$owner,$target,$installer,$runtime);
    requiredPrivileges($objects, $excluded, $data['plan']['execution_identities'] ?? []);
    return array_merge($steps,prepareSeed($data['seed'],$tables));
}

function requiredPrivileges(array $objects, array $excluded, array $roles): array {
    $required=[];
    foreach ($objects as $key=>$object) {
        if (in_array($key,$excluded,true)) continue;
        $review = $object['security_review'] ?? [];
        $privileges = $review['required_privileges'] ?? null;
        demand(is_array($privileges) && array_is_list($privileges), 'Explicit object privilege requirements required');
        foreach ($privileges as $privilege) {
            demand(is_string($privilege), 'Invalid object privilege');
            privilegeDescriptor($privilege);
        }
        $mode = $object['security_mode'] ?? null;
        demand(in_array($mode, ['DEFINER', 'INVOKER'], true), 'Explicit SQL SECURITY review required');
        $role = $roles[$key] ?? null;
        demand($role === ($mode === 'DEFINER' ? 'definer' : 'runtime'), 'Execution identity does not match SQL SECURITY');
        if ($mode === 'INVOKER') {
            foreach ($objects as $callerKey => $caller) {
                if (in_array($callerKey, $excluded, true)) continue;
                if (in_array($key, $caller['object_dependencies'] ?? [], true)) {
                    demand(($roles[$callerKey] ?? null) === 'runtime', 'Invoker privilege context is ambiguous across object calls');
                }
            }
        }
        $required[$key] = ['role' => $role, 'phase' => 'execution', 'privileges' => $privileges];
    }
    demand(!array_diff(array_keys($roles), array_keys($required)), 'Unexpected execution privilege identity');
    return $required;
}

function assertEffectivePrivileges(array $required,array $effective): void {
    foreach ($required as $object=>$privileges) {
        foreach ($privileges as $privilege) {
            $key=normalizePrivilegeKey($privilege);
            demand(isset($effective[$key]),'Missing effective privilege for '.$object.': '.$privilege);
        }
    }
}
function normalizePrivilegeKey(string $privilege): string {
    $parts=explode(':',$privilege,2);
    return strtoupper(trim($parts[0])).(isset($parts[1])?':'.trim($parts[1]):'');
}

function verifyInstallerIdentity(PDO $db,array $installer): void {
    $current=strtolower((string)$db->query('SELECT CURRENT_USER()')->fetchColumn());
    demand($current===strtolower($installer['user'].'@'.$installer['host']),'Installer identity mismatch');
}
function privilegeDescriptor(string $privilege): array {
    $parts=explode(':',$privilege);
    $action=strtoupper(trim((string)array_shift($parts)));
    demand($action!=='','Invalid privilege action');
    if ($action==='EXECUTE' && count($parts)>=2 && in_array(strtoupper($parts[0]),['PROCEDURE','FUNCTION'],true)) {
        demand(count($parts)===2,'Invalid routine privilege');
        return ['type'=>'ROUTINE','object'=>$parts[1],'column'=>'','privilege'=>$action,'routine_type'=>strtoupper($parts[0])];
    }
    if (count($parts)===0) return ['type'=>'SCHEMA','object'=>'','column'=>'','privilege'=>$action,'routine_type'=>''];
    if (count($parts)===1) return ['type'=>'TABLE','object'=>$parts[0],'column'=>'','privilege'=>$action,'routine_type'=>''];
    demand(count($parts)===2,'Invalid column privilege');
    return ['type'=>'COLUMN','object'=>$parts[0],'column'=>$parts[1],'privilege'=>$action,'routine_type'=>''];
}
function privilegeTupleKey(array $tuple): string {
    $fields = ['role', 'phase', 'user', 'host', 'schema', 'type', 'object', 'column', 'privilege', 'grantable', 'routine_type'];
    demand(count($tuple) === count($fields), 'Independent privilege tuple has unexpected fields');
    $values = [];
    foreach ($fields as $field) {
        demand(is_string($tuple[$field] ?? null), 'Incomplete independent privilege tuple');
        $values[] = $tuple[$field];
    }
    return json_encode($values, JSON_THROW_ON_ERROR);
}
function expectedPrivilegeTuples(array $matrix,array $target,array $installer,array $definer,array $runtime): array {
    $schema=validateTarget($target)['database'];
    $identities=['installer'=>$installer,'definer'=>$definer,'runtime'=>$runtime];
    $tuples=[];
    foreach ($identities as $role=>$identity) {
        foreach (($matrix['roles'][$role]['privileges']??[]) as $privilege) {
            $descriptor=privilegeDescriptor($privilege);
            $tuples[]=array_merge(['role'=>$role,'phase'=>$matrix['roles'][$role]['phase'],'user'=>$identity['user'],'host'=>$identity['host'],'schema'=>$schema,'grantable'=>'NO'],$descriptor);
        }
    }
    return $tuples;
}
function verifyEffectivePrivileges(array $evidence,array $target,array $required,array $matrix,array $installer,array $definer,array $runtime): void {
    validateIdentitySeparation($installer,$definer,$runtime);
    demand(($evidence['privileges']['status']??null)==='verified','Independent privilege evidence is not verified');
    $scope = $evidence['privileges']['complete_scope'] ?? null;
    demand(is_array($scope) && count($scope) === 3, 'Independent privilege scope is incomplete');
    foreach (['installer', 'definer', 'runtime'] as $role) {
        $entry = $scope[$role] ?? [];
        demand(($entry['global_privileges'] ?? null) === [] && ($entry['inherited_roles'] ?? null) === [] && ($entry['other_schemas'] ?? null) === [], 'Independent evidence does not confirm isolated role scope');
    }
    $expected=expectedPrivilegeTuples($matrix,$target,$installer,$definer,$runtime);
    $requiredKeys=[];
    foreach ($required as $object=>$requirement) {
        $role = $requirement['role'] ?? null;
        $privileges = $requirement['privileges'] ?? null;
        demand(($requirement['phase'] ?? null) === 'execution' && in_array($role, ['definer', 'runtime'], true) && is_array($privileges) && array_is_list($privileges), 'Explicit execution privilege requirement required');
        foreach ($privileges as $privilege) {
        $descriptor=privilegeDescriptor($privilege);
        $identity=['installer'=>$installer,'definer'=>$definer,'runtime'=>$runtime][$role];
            $requiredKeys[]=privilegeTupleKey(array_merge(['role'=>$role,'phase'=>'execution','user'=>$identity['user'],'host'=>$identity['host'],'schema'=>validateTarget($target)['database'],'grantable'=>'NO'],$descriptor));
        }
    }
    $actual=$evidence['privileges']['tuples']??null;
    demand(is_array($actual),'Independent privilege tuples missing');
    $actualKeys=array_map('privilegeTupleKey',$actual);
    $expectedKeys=array_map('privilegeTupleKey',$expected);
    sort($actualKeys); sort($expectedKeys);
    demand($actualKeys===$expectedKeys,'Independent privilege evidence differs from approved matrix');
    demand(!array_diff($requiredKeys,$actualKeys),'Required execution privilege missing from independent evidence');
}
function verifyIndependentEvidence(string $payload, string $signature, string $key, string $manifestHash, string $candidateHash, array $target, array $identities, string $phase, ?array $execution = null): array {
    $evidence = verifySignedDocument($payload, $signature, $key, 900);
    verifyCandidateBinding($evidence, $manifestHash, $candidateHash, $target);
    demand(is_string($evidence['nonce'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $evidence['nonce']) === 1, 'Independent evidence nonce missing');
    demand(($evidence['phase'] ?? null) === $phase, 'Invalid independent evidence phase');
    demand(count($identities) === 3, 'Independent evidence requires all account identities');
    validateIdentitySeparation(...$identities);
    $accounts = array_map(static fn(array $identity): string => $identity['role'].'='.$identity['user'].'@'.$identity['host'], $identities);
    demand(($evidence['accounts'] ?? null) === $accounts, 'Independent evidence account coverage mismatch');
    if ($phase === 'BD03_QA_PREINSTALL') {
        demand($execution === null && !isset($evidence['execution']), 'Unexpected preinstall execution binding');
    } else {
        demand(in_array($phase, ['BD03_QA_DBA_COMPLETED', 'BD03_QA_POSTFLIGHT'], true) && $execution !== null, 'Execution binding required');
        demand(($evidence['execution'] ?? null) === $execution && $evidence['issued_at'] >= $execution['checkpoint_at'], 'Evidence does not match the current execution checkpoint');
    }
    return $evidence;
}

function reserveEvidenceNonce(string $root, string $nonce, array $target): void {
    demand(preg_match('/^[a-f0-9]{64}$/D', $nonce) === 1, 'Invalid evidence nonce');
    $path = $root.DIRECTORY_SEPARATOR.hash('sha256', canonicalTargetLockKey($target).'|'.$nonce).'.used';
    $handle = @fopen($path, 'x+b');
    demand(is_resource($handle), 'Evidence nonce already consumed or namespace unavailable');
    try {
        journal($handle, ['consumed_at' => time()]);
    } finally {
        fclose($handle);
    }
}

function consumeEvidenceNonce(string $nonce, array $target): void {
    reserveEvidenceNonce(managedNamespace('nonces'), $nonce, $target);
}

function verifyDbaCreationEvidence(array $evidence, array $prepared, array $owner): void {
    $dba = $evidence['dba_creation'] ?? null;
    demand(is_array($dba) && ($dba['status'] ?? null) === 'approved' && ($dba['set_user_permanent'] ?? null) === false, 'DBA definer creation evidence is missing or unsafe');
    demand(($dba['definer'] ?? null) === $owner['user'].'@'.$owner['host'], 'DBA definer mismatch');
    $expected = [];
    foreach ($prepared as $step) {
        if (creationPhase($step, $owner) === 'dba') $expected[$step['id']] = $step['sha256'];
    }
    demand(($dba['objects'] ?? null) === $expected, 'DBA evidence does not cover the exact definer objects');
}

function creationPhase(array $step, array $owner): string {
    [$type, $name] = array_pad(explode(':', $step['id'], 2), 2, '');
    if ($type === 'SEED') {
        demand(isset($step['params']) && str_starts_with($step['sql'], 'INSERT INTO '), 'Invalid seed creation step');
        return 'installer';
    }
    $object = '(?:`'.preg_quote($name, '/').'`|'.preg_quote($name, '/').')(?=[\x09-\x0d (]|$)';
    if ($type === 'TABLE') {
        demand(preg_match('/\ACREATE\s+TABLE\s+'.$object.'/i', $step['sql']) === 1, 'Ambiguous table creation header');
        return 'installer';
    }
    demand(in_array($type, ['VIEW', 'PROCEDURE', 'FUNCTION', 'TRIGGER'], true), 'Unsupported object type');
    validateIdentity($owner, 'definer');
    $definer = '`'.preg_quote($owner['user'], '/').'`\s*@\s*`'.preg_quote($owner['host'], '/').'`';
    $header = '/\ACREATE\s+(?:ALGORITHM\s*=\s*(?:UNDEFINED|MERGE|TEMPTABLE)\s+)?DEFINER\s*=\s*'.$definer
        .'\s+(?:SQL\s+SECURITY\s+(DEFINER|INVOKER)\s+)?'.$type.'\s+'.$object.'/i';
    demand(preg_match($header, $step['sql'], $match) === 1, 'Ambiguous object creation header or definer mismatch');
    $mode = $step['security_mode'] ?? null;
    demand(in_array($mode, ['DEFINER', 'INVOKER'], true), 'Missing reviewed SQL SECURITY');
    if ($type === 'VIEW' || $type === 'TRIGGER') {
        demand(strtoupper(($match[1] ?? '') ?: 'DEFINER') === $mode, 'SQL SECURITY does not match reviewed mode');
    } else {
        demand(($match[1] ?? '') === '', 'Ambiguous routine security header');
    }
    return 'dba';
}

function partitionCreationSteps(array $steps, array $installer, array $owner): array {
    validateIdentity($installer, 'installer');
    validateIdentity($owner, 'definer');
    $partitions = ['installer' => [], 'dba' => []];
    foreach ($steps as $step) {
        $phase = creationPhase($step, $owner);
        demand(($step['phase'] ?? null) === $phase, 'Creation phase does not match structured step');
        $partitions[$phase][] = $step;
    }
    return $partitions;
}

function promoteManifest(array $m,array $objects,array $approval,array $files): array {
    $plan=json_decode($files['plan'],true,512,JSON_THROW_ON_ERROR);
    $excluded=json_decode($files['exclusions'],true,512,JSON_THROW_ON_ERROR);
    demand(is_array($excluded) && array_is_list($excluded) && count($excluded)===count(array_unique($excluded)),'Invalid exclusions');
    $review=$approval['reviewed_objects']??null;
    demand(is_array($review) && !array_is_list($review),'Missing independent object review');
    $expected=array_values(array_diff(array_unique(array_merge(array_keys($objects),$m['pending_objects']??[])),$excluded));
    demand(!array_diff($expected,array_keys($review)) && !array_diff(array_keys($review),$expected),'Review coverage mismatch');
    demand(!array_diff($expected,array_keys($objects)),'Missing object body');
    foreach ($review as $key=>$hash) {
        demand(is_string($hash) && hash_equals(hash('sha256',$objects[$key]['template']),$hash),'Reviewed body mismatch');
        $m['object_states'][$key]['reviewed']=true;
        $m['object_states'][$key]['approved']=true;
    }
    // Compiler blockers remain authoritative until explicitly resolved in a new compiled candidate.
    demand(empty($m['blockers']),'Unresolved compiler blockers');
    demand(empty($m['missing_templates']) || !array_diff($m['missing_templates'],$excluded),'Missing templates not excluded');
    demand(($plan['object_order']??null)!==null,'Missing approved order');
    $m['pending_objects']=[];
    $m['status']='APPROVED_FOR_INSTALLATION';
    return $m;
}
/** Compile approved technical rows to parameterized statements; never execute here. */
function prepareSeed(array $seed,array $tables): array {
    $allowed=['estado_registro','recurso_tipo','recurso','recurso_direcciones','mst_per_clientes_tipos_id','tipos_de_documentos','sucursales','mst_per_clientes','documentos_clientes','usuarios','perfiles','perfil_usuario','perfil_recurso','inv_stock_init_lock'];
    demand(($seed['status']??null)==='approved' && isset($seed['rows']) && is_array($seed['rows']) && $seed['rows']!==[],'Invalid seed');
    $admin = technicalAdmin($seed);
    $steps=[]; $seen=[];
    foreach ($seed['rows'] as $entry) {
        $table=$entry['table']??'';
        demand(in_array($table,$allowed,true) && isset($tables[$table]),'Forbidden seed table');
        $row=$entry['values']??null;
        demand(is_array($row) && $row!==[] && !array_is_list($row),'Invalid seed row');
        foreach ($row as $column=>$value) {
            demand(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$column)===1 && preg_match('/^\\s*`'.preg_quote($column,'/').'`\\s+/mi',$tables[$table])===1,'Unknown seed column');
            demand(is_string($value)||is_int($value)||is_null($value),'Invalid seed scalar');
            demand(!in_array(strtolower($column),['clavedb','usuariodb','host'],true)||$value===null,'Connection secret forbidden');
        }
        ksort($row);
        $fingerprint=hash('sha256',json_encode([$table,$row],JSON_THROW_ON_ERROR));
        demand(!isset($seen[$fingerprint]),'Duplicate seed row'); $seen[$fingerprint]=true;
        $sql='INSERT INTO `'.$table.'` (`'.implode('`,`',array_keys($row)).'`) VALUES ('.implode(',',array_fill(0,count($row),'?')).')';
        $step = ['id' => 'SEED:'.$table.':'.count($steps), 'sql' => $sql, 'params' => array_values($row), 'phase' => 'installer'];
        $steps[] = $step + ['sha256' => stepHash($step)];
    }
    validateTechnicalAdminRelations($seed['rows'], $admin, $tables);
    return $steps;
}

function validateTechnicalAdminRelations(array $rows, array $admin, array $tables): void {
    $model = [
        'usuarios' => ['ID'],
        'perfiles' => ['id', 'Perf_Nombre'],
        'perfil_usuario' => ['id_usuario', 'id_perfil'],
        'perfil_recurso' => ['id_perfil'],
    ];
    foreach ($model as $table => $columns) {
        foreach ($columns as $column) {
            demand(isset($tables[$table]) && preg_match('/^\s*`'.preg_quote($column, '/').'`\s+/m', $tables[$table]) === 1, 'Missing technical administrator model column');
        }
    }
    $users = [];
    $names = [];
    $assignments = [];
    foreach ($rows as $entry) {
        $table = $entry['table'];
        $row = $entry['values'];
        foreach ($model[$table] ?? [] as $column) {
            // Never infer a generated ID or default for an authorization relation.
            demand(isset($row[$column]), 'Incomplete technical administrator model row');
            if ($column !== 'Perf_Nombre') {
                demand(is_int($row[$column]) && $row[$column] > 0, 'Invalid technical administrator model ID');
            }
        }
        if ($table === 'usuarios' && $row['ID'] === $admin['user_id']) $users[] = $row['ID'];
        if ($table === 'perfiles' && $row['id'] === $admin['profile_id']) $names[] = $row['Perf_Nombre'];
        if ($table === 'perfil_usuario' && $row['id_usuario'] === $admin['user_id']) $assignments[] = $row['id_perfil'];
        if ($table === 'perfil_recurso') demand($row['id_perfil'] !== $admin['profile_id'], 'Technical profile has assigned resources');
    }
    demand($users === [$admin['user_id']] && $names === [$admin['profile']], 'Technical administrator references must be unique');
    demand($assignments === [$admin['profile_id']], 'Technical user must have exactly one approved profile');
}

function stepHash(array $step): string {
    if (!isset($step['params']) && !isset($step['context'])) return hash('sha256', $step['sql']);
    return hash('sha256', json_encode([$step['id'] ?? null, $step['sql'], $step['params'] ?? null, $step['context'] ?? null, $step['phase'] ?? null, $step['security_mode'] ?? null], JSON_THROW_ON_ERROR));
}
function validatePrivilegeMatrix(array $matrix,array $owner,array $target,array $installer,array $runtime): void {
    demand(($matrix['status']??null)==='approved','Privilege matrix not approved');
    $allowed=['installer'=>['CREATE','ALTER','INDEX','REFERENCES','SHOW VIEW','SELECT','INSERT'],'definer'=>['SELECT','INSERT','UPDATE','DELETE','EXECUTE','TRIGGER'],'runtime'=>['SELECT','INSERT','UPDATE','DELETE','EXECUTE']];
    validateIdentitySeparation($installer,$owner,$runtime);
    $schema=validateTarget($target)['database'];
    demand(!array_diff(array_keys($allowed),array_keys($matrix['roles']??[])) && !array_diff(array_keys($matrix['roles']??[]),array_keys($allowed)),'Privilege roles must be exact');
    $identities=[];
    foreach ($allowed as $role=>$privileges) {
        $entry=$matrix['roles'][$role]??[];
        demand(($entry['phase'] ?? null) === ($role === 'installer' ? 'installation' : 'execution'), 'Privilege role phase mismatch');
        $identity=$role==='installer'?$installer:($role==='definer'?$owner:$runtime);
        $user=$entry['user']??''; $host=$entry['host']??null;
        demand($user===($identity['user']??null) && $host===($identity['host']??null),'Privilege identity mismatch');
        demand(!in_array(strtolower($user),$identities,true),'Role identity reused');
        $identities[]=strtolower($user);
        demand(($entry['schema']??null)===$schema && ($entry['grant_option']??null)===false,'Invalid privilege scope');
        demand(is_array($entry['privileges']??null) && count($entry['privileges'])===count(array_unique(array_map('normalizePrivilegeKey',$entry['privileges']))) ,'Invalid privilege list');
        foreach ($entry['privileges'] as $privilege) {
            demand(is_string($privilege),'Invalid privilege');
            $parts=explode(':',$privilege);
            demand(count($parts)<=3 && in_array(strtoupper($parts[0]),$privileges,true),'Forbidden privilege');
            foreach (array_slice($parts,1) as $object) demand($object!=='' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$object)===1,'Invalid privilege object');
        }
        demand(($entry['global_privileges']??null)===[] && ($entry['inherited_roles']??null)===[],'Unreviewed global privileges or inherited roles');
        demand(($entry['other_schemas']??null)===[],'Privilege references another schema');
        demand(!array_diff(array_keys($entry),['phase','user','host','schema','privileges','grant_option','global_privileges','inherited_roles','other_schemas']),'Unexpected privilege fields');
    }
}

function validDigest(mixed $value): bool {
    return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
}

/** Writer and recovery reader share the same versioned state machine. */
final class Bd03Journal {
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $previous = self::GENESIS;
    private string $phase = 'EMPTY';
    private array $run = [];
    private int $completed = 0;
    private bool $stepStarted = false;
    private ?string $failedPhase = null;
    private bool $writable = true;
    private int $length = 0;
    private HashContext $bytes;

    private function __construct() {
        $this->bytes = hash_init('sha256');
    }

    public static function start($handle, string $run, string $manifest, string $candidate, array $target, string $preinstallPayload, array $partitions): self {
        demand(ftell($handle) === 0 && fstat($handle)['size'] === 0, 'Existing journal requires manual recovery');
        $journal = new self();
        $stepMetadata = static fn(array $step): array => ['id' => $step['id'], 'sha256' => $step['sha256']];
        $journal->append($handle, 'RUN_STARTED', [
            'version' => 1, 'run_id' => $run, 'manifest_sha256' => $manifest, 'candidate_sha256' => $candidate,
            'target' => $target, 'preinstall_sha256' => hash('sha256', $preinstallPayload),
            'installer' => array_map($stepMetadata, $partitions['installer']),
            'dba' => array_map($stepMetadata, $partitions['dba']),
        ]);
        return $journal;
    }

    public function append($handle, string $event, array $data = []): void {
        demand($this->writable && ftell($handle) === $this->length && fstat($handle)['size'] === $this->length, 'Journal write interrupted; manual inspection required');
        $record = ['event' => $event, 'prev' => $this->previous, 'data' => $data];
        $record['hash'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        $line = json_encode($record, JSON_THROW_ON_ERROR)."\n";
        $this->accept($record, $line);
        $this->writable = false;
        demand(fwrite($handle, $line) === strlen($line) && fflush($handle), 'Execution journal write failed');
        if (function_exists('fsync')) demand(fsync($handle), 'Execution journal sync failed');
        $this->writable = true;
    }

    public function recordStep($handle, string $event, array $step): void {
        $this->append($handle, $event, ['id' => $step['id'], 'sha256' => $step['sha256']]);
    }

    public function recordReceipt($handle, string $event, array $checkpoint, string $payload): void {
        $stage = match ($event) {
            'DBA_COMPLETED' => 'INSTALLER_COMPLETE',
            'POSTFLIGHT_VERIFIED' => 'CREATION_COMPLETE',
            default => throw new RuntimeException('Unexpected receipt event'),
        };
        demand(($checkpoint['id'] ?? null) === $this->run['run_id'] && ($checkpoint['stage'] ?? null) === $stage, 'Receipt checkpoint phase or run mismatch');
        $this->append($handle, $event, ['checkpoint_sha256' => $checkpoint['journal_sha256'], 'receipt_sha256' => hash('sha256', $payload)]);
    }

    public function recordFailure($handle): void {
        if (in_array($this->phase, ['INSTALLER', 'DBA', 'POSTFLIGHT'], true)) {
            $this->append($handle, 'RUN_FAILED', ['phase' => $this->phase]);
        }
    }

    public function checkpoint(string $stage): array {
        $phase = match ($stage) {
            'INSTALLER_COMPLETE' => 'DBA',
            'CREATION_COMPLETE' => 'POSTFLIGHT',
            default => throw new RuntimeException('Unexpected checkpoint stage'),
        };
        demand($this->phase === $phase, 'Checkpoint phase out of order');
        return ['id' => $this->run['run_id'], 'journal_sha256' => $this->digest(), 'stage' => $stage, 'checkpoint_at' => time()];
    }

    public function digest(): string {
        return hash_final(hash_copy($this->bytes));
    }

    public static function inspect($handle, string $manifest, string $candidate, string $runId, ?string $expectedDigest, ?array $prefix): array {
        demand($expectedDigest === null || $prefix === null, 'Select one journal anchor type');
        $journal = new self();
        $coverage = null;
        while (($line = fgets($handle)) !== false) {
            demand(str_ends_with($line, "\n"), 'Truncated journal record; manual recovery required');
            $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            demand(is_array($record) && json_encode($record, JSON_THROW_ON_ERROR)."\n" === $line, 'Noncanonical journal record');
            $journal->accept($record, $line);
            if ($prefix !== null && $coverage === null && hash_equals($prefix['execution']['journal_sha256'], $journal->digest())) {
                $stage = $prefix['execution']['stage'];
                $expectedPhase = $stage === 'INSTALLER_COMPLETE' ? 'DBA' : 'POSTFLIGHT';
                demand($journal->phase === $expectedPhase, 'Signed prefix ends at the wrong lifecycle phase');
                $coverage = ['bytes' => $journal->length, 'stage' => $stage];
            }
        }
        demand(feof($handle) && $journal->phase !== 'EMPTY', 'Unreadable or empty execution journal');
        $run = $journal->run;
        demand($run['manifest_sha256'] === $manifest && $run['candidate_sha256'] === $candidate && $run['run_id'] === $runId, 'Execution journal belongs to another run or artifact');
        $digest = $journal->digest();
        demand($expectedDigest === null || (validDigest($expectedDigest) && hash_equals($expectedDigest, $digest)), 'Execution journal digest mismatch');
        if ($prefix !== null) {
            verifyCandidateBinding($prefix, $manifest, $candidate, $run['target']);
            demand($coverage !== null && $prefix['execution']['id'] === $runId, 'Signed prefix is absent or belongs to another execution');
        }
        $terminal = $journal->phase === 'POSTFLIGHT_VERIFIED';
        $finalMatched = $expectedDigest !== null;
        $verified = $terminal && $finalMatched;
        return [
            'status' => $terminal && !$verified ? 'POSTFLIGHT_UNCONFIRMED' : $journal->phase,
            'recorded_status' => $journal->phase, 'completed' => $journal->completed, 'step_interrupted' => $journal->stepStarted,
            'incomplete' => !$verified, 'failed_phase' => $journal->failedPhase, 'recovery_required' => !$verified, 'automatic_resume' => false,
            'journal_sha256' => $digest, 'supplied_digest_matched' => $finalMatched,
            'anchor' => [
                'kind' => $finalMatched ? 'EXTERNAL_FINAL_SHA256' : ($coverage === null ? 'NONE' : 'SIGNED_PREFIX'),
                'covered_bytes' => $finalMatched ? $journal->length : ($coverage['bytes'] ?? 0),
                'covered_stage' => $finalMatched ? $journal->phase : ($coverage['stage'] ?? null),
                'journal_bytes' => $journal->length,
            ],
        ];
    }

    private function accept(array $record, string $line): void {
        demand(array_keys($record) === ['event', 'prev', 'data', 'hash'] && is_string($record['event']) && is_array($record['data']), 'Malformed journal record');
        demand($record['prev'] === $this->previous && validDigest($record['hash']), 'Journal chain binding mismatch');
        $hash = $record['hash'];
        unset($record['hash']);
        demand(hash_equals(hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)), $hash), 'Journal record hash mismatch');
        $this->transition($record['event'], $record['data']);
        $this->previous = $hash;
        hash_update($this->bytes, $line);
        $this->length += strlen($line);
    }

    private function transition(string $event, array $data): void {
        if ($event === 'RUN_STARTED') {
            demand($this->phase === 'EMPTY', 'Duplicate journal header');
            $this->validateHeader($data);
            $this->run = $data;
            $this->phase = 'INSTALLER';
            return;
        }
        if ($event === 'STEP_STARTED' || $event === 'STEP_COMPLETED') {
            $expected = $this->run['installer'][$this->completed] ?? null;
            demand($this->phase === 'INSTALLER' && $data === $expected && $this->stepStarted === ($event === 'STEP_COMPLETED'), 'Installer step out of order');
            $this->stepStarted = $event === 'STEP_STARTED';
            if (!$this->stepStarted) ++$this->completed;
            return;
        }
        if ($event === 'INSTALLER_COMPLETED') {
            demand($this->phase === 'INSTALLER' && $data === [] && !$this->stepStarted && $this->completed === count($this->run['installer']), 'Incomplete or duplicate installer phase');
            $this->phase = $this->run['dba'] === [] ? 'POSTFLIGHT' : 'DBA';
            return;
        }
        if ($event === 'RUN_FAILED') {
            demand(in_array($this->phase, ['INSTALLER', 'DBA', 'POSTFLIGHT'], true) && $data === ['phase' => $this->phase], 'Failure event out of order');
            $this->failedPhase = $this->phase;
            $this->phase = 'FAILED';
            return;
        }
        $next = match ([$this->phase, $event]) {
            ['DBA', 'DBA_COMPLETED'] => 'POSTFLIGHT',
            ['POSTFLIGHT', 'POSTFLIGHT_VERIFIED'] => 'POSTFLIGHT_VERIFIED',
            default => throw new RuntimeException('Journal phase event out of order'),
        };
        demand(array_keys($data) === ['checkpoint_sha256', 'receipt_sha256'] && $data['checkpoint_sha256'] === $this->digest() && validDigest($data['receipt_sha256']), 'Invalid phase receipt binding');
        $this->phase = $next;
    }

    private function validateHeader(array $data): void {
        demand(array_keys($data) === ['version', 'run_id', 'manifest_sha256', 'candidate_sha256', 'target', 'preinstall_sha256', 'installer', 'dba'] && $data['version'] === 1, 'Unsupported journal header');
        foreach (['run_id', 'manifest_sha256', 'candidate_sha256', 'preinstall_sha256'] as $key) {
            demand(validDigest($data[$key]), 'Invalid journal execution binding');
        }
        demand(is_array($data['target']) && validateTarget($data['target']) === $data['target'], 'Invalid journal target');
        $seen = [];
        foreach (['installer', 'dba'] as $key) {
            demand(is_array($data[$key]) && array_is_list($data[$key]), 'Invalid journal plan');
            foreach ($data[$key] as $step) {
                demand(is_array($step) && array_keys($step) === ['id', 'sha256'] && is_string($step['id']) && $step['id'] !== '' && validDigest($step['sha256']), 'Malformed journal plan step');
                demand(!isset($seen[$step['id']]), 'Duplicate journal plan step');
                $seen[$step['id']] = true;
            }
        }
    }
}

/** An expired receipt can witness historical bytes, but grants no execution authority. */
function verifyJournalCheckpointReceipt(string $payload, string $signature, string $key): array {
    $receipt = verifyDocumentSignature($payload, $signature, $key);
    $checkpoint = $receipt['execution'] ?? [];
    $stage = match ($receipt['phase'] ?? null) {
        'BD03_QA_DBA_COMPLETED' => 'INSTALLER_COMPLETE',
        'BD03_QA_POSTFLIGHT' => 'CREATION_COMPLETE',
        default => throw new RuntimeException('Receipt is not a signed execution checkpoint'),
    };
    demand(is_array($checkpoint) && count($checkpoint) === 4 && ($checkpoint['stage'] ?? null) === $stage
        && validDigest($checkpoint['journal_sha256'] ?? null) && validDigest($checkpoint['id'] ?? null)
        && validDigest($receipt['manifest_sha256'] ?? null) && validDigest($receipt['candidate_sha256'] ?? null)
        && validDigest($receipt['nonce'] ?? null), 'Invalid signed journal checkpoint binding');
    $started = $checkpoint['checkpoint_at'] ?? null;
    $issued = $receipt['issued_at'] ?? null;
    $expires = $receipt['expires_at'] ?? null;
    demand(is_int($started) && is_int($issued) && is_int($expires) && $started > 0 && $started <= $issued
        && $issued <= time() && $expires > $issued && $expires <= $issued + 900, 'Invalid signed checkpoint validity window');
    return $receipt;
}

/** Inspection reads only, including when a run failed or stopped between events. */
function inspectJournal(string $path, string $manifest, string $candidate, string $runId, ?string $expectedDigest = null, ?array $prefix = null): array {
    demand(is_file($path), 'Execution journal is not a readable file');
    $handle = fopen($path, 'rb');
    demand(is_resource($handle), 'Execution journal unavailable');
    try {
        return Bd03Journal::inspect($handle, $manifest, $candidate, $runId, $expectedDigest, $prefix);
    } finally {
        fclose($handle);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    try { main($argv); }
    catch (Throwable $e) { fwrite(STDERR,"BD-03: ".$e->getMessage().PHP_EOL); exit(4); }
}
