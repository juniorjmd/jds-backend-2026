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
    $target=validateTarget($target);
    $host=gethostbyname($target['host']);
    demand($host!=='',$target['host'].' cannot be resolved');
    return strtolower($host).':'.$target['port'].':'.strtolower($target['database']);
}
function acquireTargetLock(array $target) {
    // Every physical copy must use the same local lock namespace.
    $root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'jds-bd03-target-locks';
    if (!is_dir($root)) demand(mkdir($root,0700,true),'Target lock directory unavailable');
    $path=$root.DIRECTORY_SEPARATOR.'bd03-'.hash('sha256',canonicalTargetLockKey($target)).'.lock';
    $handle=fopen($path,'c+b');
    demand(is_resource($handle) && flock($handle,LOCK_EX|LOCK_NB),'Target is already locked');
    fwrite($handle,json_encode($target,JSON_THROW_ON_ERROR).PHP_EOL);
    fflush($handle);
    return $handle;
}
function releaseTargetLock($handle): void {
    if (is_resource($handle)) { flock($handle,LOCK_UN); fclose($handle); }
}
function main(array $argv): void {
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
    $payload=file_get_contents($bundle.'/approval.json');
    $signature=file_get_contents($bundle.'/approval.sig');
    demand(is_string($key) && is_string($payload) && is_string($signature),'Missing approval material');
    $approval=verifyApproval($payload,$signature,$key,$argv[2],$target);
    $files=[];
    foreach (['seed','context','plan','grants','owner','installer','runtime','exclusions'] as $name) {
        $files[$name]=file_get_contents($bundle.'/'.$name.'.json');
    }
    verifyInstallationBundle($approval,$files);
    $m=promoteManifest($m,$objects,$approval,$files);
    $prepared=prepareInstallation($m,$tables,$objects,$files,$target);
    if (count($argv)===4) {
        fwrite(STDOUT,json_encode(['status'=>'VERIFIED_OFFLINE','target'=>$target,'steps'=>count($prepared)],JSON_THROW_ON_ERROR).PHP_EOL);
        return;
    }
    demand(getenv('BD03_EXECUTION_RELEASE')==='1','Execution release is not enabled');
    demand(($approval['execution_authorized']??false)===true,'Independent execution approval required');
    $owner=json_decode($files['owner'],true,512,JSON_THROW_ON_ERROR);
    $installer=json_decode($files['installer'],true,512,JSON_THROW_ON_ERROR);
    $runtime=json_decode($files['runtime'],true,512,JSON_THROW_ON_ERROR);
    validateIdentitySeparation($installer,$owner,$runtime);
    $password=getenv('BD03_INSTALLER_PASSWORD');
    demand(is_string($password) && $password!=='','Installer password must be supplied by environment');
    $lock=acquireTargetLock($target);
    $db=null;
    try {
        $db=connectInstaller($target,$installer['user']??'',$password);
        preflight($db,$target);
        $excluded=json_decode($files['exclusions'],true,512,JSON_THROW_ON_ERROR);
        $required=requiredPrivileges($objects,$excluded);
        $matrix=json_decode($files['grants'],true,512,JSON_THROW_ON_ERROR);
        verifyEffectivePrivileges($db,$target,$required,$matrix,$installer,$owner,$runtime);
        $journalPath=getenv('BD03_JOURNAL_PATH');
        demand(is_string($journalPath) && $journalPath!=='','Journal path must be supplied by environment');
        $handle=fopen($journalPath,'c+b');
        demand(is_resource($handle),'Unable to open journal');
        try {
            demand(fstat($handle)['size']===0,'Existing journal requires recovery review');
            installSteps($db,$prepared,$handle,$argv[2]);
        } finally {
            fclose($handle);
        }
        $seed=json_decode($files['seed'],true,512,JSON_THROW_ON_ERROR);
        postflight($db,$target,$m['expected_counts']??[],$objects,$excluded,$installer,$owner,$runtime,$required,$matrix,$prepared,$seed,$m['missing_templates']??[]);
    } finally {
        releaseTargetLock($lock);
    }
    fwrite(STDOUT,json_encode(['status'=>'INSTALLED','target'=>$target,'steps'=>count($prepared)],JSON_THROW_ON_ERROR).PHP_EOL);
}

// Engine primitives for subsequent reviewed integration. Not invoked by this CLI.
function installSteps(PDO $db,array $steps,$log,string $manifest): void {
    demand(preg_match('/^[a-f0-9]{64}$/D',$manifest)===1,'Invalid manifest');
    demand(ftell($log)===0 && fstat($log)['size']===0,'Existing journal requires recovery review');
    $prev=$manifest;
    foreach ($steps as $step) {
        demand(is_string($step['sql']) && stepHash($step)===$step['sha256'],'Step integrity mismatch');
        $prev=appendChainEvent($log,$manifest,$prev,$step,'started');
        try {
            if (isset($step['context'])) applyCreationContext($db,$step['context']);
            if (isset($step['params'])) { $stmt=$db->prepare($step['sql']); $stmt->execute($step['params']); }
            else $db->exec($step['sql']);
            $prev=appendChainEvent($log,$manifest,$prev,$step,'completed');
        } catch (Throwable $e) {
            $prev=appendChainEvent($log,$manifest,$prev,$step,'failed');
            throw new RuntimeException('RECOVERY_REQUIRED: isolate target; no automatic rollback or resume');
        }
    }
    fflush($log);
    rewind($log);
    $events=[];
    while (($line=fgets($log))!==false) $events[]=json_decode($line,true,512,JSON_THROW_ON_ERROR);
    verifyJournalChain($events,$manifest,$steps);
    fseek($log,0,SEEK_END);
}
function inspectTarget(PDO $db,array $target): array {
    $identity=$db->query('SELECT DATABASE() AS db, @@port AS port, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
    demand($identity['db']===$target['database'] && (int)$identity['port']===$target['port'] && $identity['version']===expectedMariaDbVersion($target),'MariaDB server identity mismatch');
    $counts=[];
    foreach (['tables'=>"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'",'views'=>"SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()", 'routines'=>"SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()", 'triggers'=>"SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()"] as $key=>$sql) {
        $counts[$key]=(int)$db->query($sql)->fetchColumn();
    }
    return $counts;
}
function preflight(PDO $db,array $target): void { demand(array_sum(inspectTarget($db,$target))===0,'RECOVERY_REQUIRED: target not empty'); }
function postflight(PDO $db,array $target,array $expected,array $objects,array $excluded,array $installer,array $owner,array $runtime,array $required,array $matrix,array $prepared,array $seed,array $allowedMissing=[]): void {
    $installed=postflightObjectKeys($objects,$excluded,$allowedMissing);
    $expected=postflightExpectedCounts($expected,$excluded);
    validatePostflightInputs($expected,$installed,$target,$installer,$owner,$runtime);
    demand(inspectTarget($db,$target)===$expected,'Postflight count mismatch; isolate target');
    demand((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")->fetchColumn()===0,'Non-InnoDB table');
    validateIdentitySeparation($installer,$owner,$runtime);
    verifyObjectInventory($db,$target,$installed,$owner,preparedDefinitions($prepared,$excluded));
    verifyTechnicalTables($db,$target,['estado_registro','perfiles','perfil_usuario','perfil_recurso']);
    verifySeedState($db,$target,$seed);
    verifyEffectivePrivileges($db,$target,$required,$matrix,$installer,$owner,$runtime);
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
function verifyObjectInventory(PDO $db,array $target,array $expected,array $definer,array $definitions=[]): void {
    $schema=validateTarget($target)['database'];
    $actual=[];
    foreach ([
        'VIEW'=>"SELECT TABLE_NAME AS object_name, DEFINER FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ?",
        'PROCEDURE'=>"SELECT ROUTINE_NAME AS object_name, DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? AND ROUTINE_TYPE='PROCEDURE'",
        'FUNCTION'=>"SELECT ROUTINE_NAME AS object_name, DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? AND ROUTINE_TYPE='FUNCTION'",
        'TRIGGER'=>"SELECT TRIGGER_NAME AS object_name, DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?",
    ] as $type=>$sql) {
        $statement=$db->prepare($sql);
        $statement->execute([$schema]);
        while ($row=$statement->fetch(PDO::FETCH_ASSOC)) {
            demand($row['DEFINER']===$definer['user'].'@'.$definer['host'],'Unexpected object definer');
            $key=$type.':'.$row['object_name'];
            $actual[]=$key;
            if (isset($definitions[$key])) {
                $quoted='`'.str_replace('`','``',(string)$row['object_name']).'`';
                $show=$db->query('SHOW CREATE '.$type.' '.$quoted)->fetch(PDO::FETCH_NUM);
                demand(is_array($show) && isset($show[1]) && normalizeSql((string)$show[1])===normalizeSql($definitions[$key]),'Postflight definition mismatch for '.$key);
            }
        }
    }
    sort($actual); $expected=array_keys(array_flip($expected)); sort($expected);
    demand($actual===$expected,'Postflight object inventory mismatch');
}
function preparedDefinitions(array $prepared,array $excluded): array {
    $definitions=[];
    foreach ($prepared as $step) {
        $id=(string)($step['id']??'');
        if ($id!=='' && !str_starts_with($id,'TABLE:') && !str_starts_with($id,'SEED:') && !in_array($id,$excluded,true)) {
            $definitions[$id]=$step['sql'];
        }
    }
    return $definitions;
}
function normalizeSql(string $sql): string {
    return trim((string)preg_replace('/\s+/',' ',str_replace(["\r","\n"],' ',$sql)));
}
function verifyTechnicalTables(PDO $db,array $target,array $tables): void {
    $schema=validateTarget($target)['database'];
    foreach ($tables as $table) {
        $statement=$db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND TABLE_TYPE=\'BASE TABLE\' AND ENGINE=\'InnoDB\'');
        $statement->execute([$schema,$table]);
        demand((int)$statement->fetchColumn()===1,'Missing technical table '.$table);
    }
    function verifySeedState(PDO $db,array $target,array $seed): void {
        demand(($seed['status']??null)==='approved','Postflight seed is not approved');
        $admin=$seed['technical_admin']??null;
        demand(is_array($admin) && ($admin['operational_privileges']??null)===[],'Postflight technical administrator has operational privileges');
        $schema=validateTarget($target)['database'];
        foreach ([$admin['user_reference']??null,$admin['profile_reference']??null,...($admin['relation_references']??[])] as $reference) {
            demand(is_array($reference),'Postflight seed reference missing');
            demand(is_string($reference['table']??null) && is_string($reference['column']??null) && array_key_exists('value',$reference) && $reference['value']!==null,'Postflight seed reference is incomplete');
            demand(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$reference['table'])===1 && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$reference['column'])===1,'Postflight seed identifier is invalid');
            $table='`'.str_replace('`','``',$reference['table']).'`';
            $column='`'.str_replace('`','``',$reference['column']).'`';
            $statement=$db->prepare('SELECT COUNT(*) FROM `'.$schema.'`.'.$table.' WHERE '.$column.' = ?');
            $statement->execute([$reference['value']]);
            demand((int)$statement->fetchColumn()>0,'Postflight seed reference missing');
        }
    }
    foreach (['estado_registro','perfiles'] as $table) {
        $statement=$db->prepare('SELECT COUNT(*) FROM `'.$table.'`');
        $statement->execute();
        demand((int)$statement->fetchColumn()>0,'Missing technical rows in '.$table);
    }
}

/** Candidate integration primitives; CLI remains disabled until trusted approval is provisioned. */
function verifyApproval(string $payload,string $signature,string $trustedPublicKey,string $manifestHash,array $target): array {
    demand(openssl_verify($payload,$signature,$trustedPublicKey,OPENSSL_ALGO_SHA256)===1,'Invalid independent approval');
    $a=json_decode($payload,true,512,JSON_THROW_ON_ERROR);
    demand($a['manifest_sha256']===$manifestHash && validateTarget($a['target'])===$target,'Approval binding mismatch');
    demand($a['purpose']==='BD03_QA_INSTALL' && is_int($a['expires_at']) && $a['expires_at']>time(),'Approval expired or wrong purpose');
    return $a;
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
    return new PDO('mysql:host='.$target['host'].';port='.$target['port'].';dbname='.$target['database'].';charset=utf8mb4',$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
}
function applyCreationContext(PDO $db,array $context): void {
    foreach (['character_set_client','collation_connection','database_collation'] as $key) {
        demand(isset($context[$key]) && is_string($context[$key]) && preg_match('/^[A-Za-z0-9_]+$/D',$context[$key])===1,'Unapproved creation context');
    }
    demand(isset($context['sql_mode']) && is_string($context['sql_mode']) && preg_match('/^(?:[A-Z][A-Z0-9_]*(?:,[A-Z][A-Z0-9_]*)*)?$/D',$context['sql_mode'])===1,'Unapproved SQL mode');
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
    $required=['seed','context','plan','grants','owner','installer','runtime','exclusions'];
    demand(isset($approval['artifact_sha256']) && is_array($approval['artifact_sha256']),'Missing signed artifact hashes');
    foreach ($required as $key) {
        demand(isset($files[$key],$approval['artifact_sha256'][$key]) && is_string($files[$key]) && is_string($approval['artifact_sha256'][$key]),'Missing signed artifact');
        demand(hash_equals($approval['artifact_sha256'][$key],hash('sha256',$files[$key])),'Signed artifact mismatch');
    }
    demand(count($approval['artifact_sha256'])===count($required),'Unexpected signed artifact');
}

function prepareInstallation(array $m,array $tables,array $objects,array $files,array $target): array {
    $data=array_map(fn($v)=>json_decode($v,true,512,JSON_THROW_ON_ERROR),$files);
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
        $steps[]=['id'=>'TABLE:'.$name,'sql'=>$tables[$name],'sha256'=>hash('sha256',$tables[$name])];
    }
    $seen=[];
    foreach ($order as $key) {
        $object=$objects[$key];
        demand(!array_diff($object['object_dependencies'],$seen),'Unresolved object dependency');
        demand(!array_diff($object['table_dependencies'],array_keys($tables)),'Unresolved table dependency');
        demand(($m['object_states'][$key]['approved']??false)===true,'Object not approved');
        demand(isset($data['context'][$key]),'Missing approved context');
        $sql=renderObject($object,$data['plan']['identifiers']??[],$owner['user'],$owner['host']);
        $steps[]=['id'=>$key,'sql'=>$sql,'sha256'=>stepHash(['sql'=>$sql,'context'=>$data['context'][$key]]),'context'=>$data['context'][$key]];
        $seen[]=$key;
    }
    demand(($data['seed']['status']??null)==='approved','Seed not approved');
    demand(($data['grants']['status']??null)==='approved','Privileges not approved');
    $installer=$data['installer']; $runtime=$data['runtime'];
    validateIdentitySeparation($installer,$owner,$runtime);
    validatePrivilegeMatrix($data['grants'],$owner,$target,$installer,$runtime);
    return array_merge($steps,prepareSeed($data['seed'],$tables));
}

function requiredPrivileges(array $objects,array $excluded=[]): array {
    $required=[];
    foreach ($objects as $key=>$object) {
        if (in_array($key,$excluded,true)) continue;
        $privileges=$object['security_review']['required_privileges']??[];
        demand(is_array($privileges) && array_is_list($privileges),'Invalid object privilege requirements');
        $required[$key]=array_values(array_unique(array_filter($privileges,'is_string')));
    }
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

function verifyEffectivePrivileges(PDO $db,array $target,array $required,array $matrix,array $installer,array $definer,array $runtime): void {
    $schema=validateTarget($target)['database'];
    validateIdentitySeparation($installer,$definer,$runtime);
    $current=strtolower((string)$db->query('SELECT CURRENT_USER()')->fetchColumn());
    demand($current===strtolower($installer['user'].'@'.$installer['host']),'Installer identity mismatch');
    foreach (['installer'=>$installer,'definer'=>$definer,'runtime'=>$runtime] as $role=>$identity) {
        $entry=$matrix['roles'][$role]??[];
        $effective=inspectEffectivePrivileges($db,$schema,$identity,$entry['privileges']??[]);
        assertEffectivePrivileges([$role=>$entry['privileges']??[]],$effective);
        if ($role==='installer') assertEffectivePrivileges($required,$effective);
    }
}
function inspectEffectivePrivileges(PDO $db,string $schema,array $identity,array $allowed): array {
    $grantee="'".$identity['user']."'@'".$identity['host']."'";
    $allowed=array_fill_keys(array_map('normalizePrivilegeKey',$allowed),true);
    $effective=[];
    foreach ([
        'SELECT User,Host FROM mysql.user LIMIT 0',
        'SELECT Db,User,Host FROM mysql.db LIMIT 0',
        'SELECT Db,User,Host,Table_name FROM mysql.tables_priv LIMIT 0',
        'SELECT Db,User,Host,Table_name,Column_name FROM mysql.columns_priv LIMIT 0',
        'SELECT Db,User,Host,Routine_name FROM mysql.procs_priv LIMIT 0',
    ] as $visibilityQuery) $db->query($visibilityQuery);
    $statement=$db->prepare("SELECT PRIVILEGE_TYPE,IS_GRANTABLE FROM information_schema.USER_PRIVILEGES WHERE GRANTEE=? AND PRIVILEGE_TYPE <> 'USAGE'");
    $statement->execute([$grantee]);
    demand($statement->fetch(PDO::FETCH_ASSOC)===false,'Global privilege detected');
    $statement=$db->prepare('SELECT GRANTEE FROM information_schema.APPLICABLE_ROLES WHERE GRANTEE=?');
    $statement->execute([$grantee]);
    demand($statement->fetch(PDO::FETCH_ASSOC)===false,'Inherited role detected');
    $statement=$db->prepare('SELECT PRIVILEGE_TYPE,TABLE_SCHEMA,IS_GRANTABLE FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE=?');
    $statement->execute([$grantee]);
    while ($row=$statement->fetch(PDO::FETCH_ASSOC)) {
        demand($row['TABLE_SCHEMA']===$schema,'Privilege references another schema');
        demand($row['IS_GRANTABLE']==='NO','Grant option detected');
        $privilege=normalizePrivilegeKey((string)$row['PRIVILEGE_TYPE']);
        demand(isset($allowed[$privilege]),'Excess effective privilege detected');
        $effective[$privilege]=true;
    }
    $statement=$db->prepare('SELECT PRIVILEGE_TYPE,TABLE_SCHEMA,TABLE_NAME,IS_GRANTABLE FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE=?');
    $statement->execute([$grantee]);
    while ($row=$statement->fetch(PDO::FETCH_ASSOC)) {
        demand($row['TABLE_SCHEMA']===$schema,'Privilege references another schema');
        demand($row['IS_GRANTABLE']==='NO','Grant option detected');
        $privilege=normalizePrivilegeKey($row['PRIVILEGE_TYPE'].':'.$row['TABLE_NAME']);
        demand(isset($allowed[$privilege]),'Excess effective privilege detected');
        $effective[$privilege]=true;
    }
    $statement=$db->prepare('SELECT PRIVILEGE_TYPE,TABLE_SCHEMA,TABLE_NAME,COLUMN_NAME,IS_GRANTABLE FROM information_schema.COLUMN_PRIVILEGES WHERE GRANTEE=?');
    $statement->execute([$grantee]);
    while ($row=$statement->fetch(PDO::FETCH_ASSOC)) {
        demand($row['TABLE_SCHEMA']===$schema,'Privilege references another schema');
        demand($row['IS_GRANTABLE']==='NO','Grant option detected');
        $privilege=normalizePrivilegeKey($row['PRIVILEGE_TYPE'].':'.$row['TABLE_NAME'].':'.$row['COLUMN_NAME']);
        demand(isset($allowed[$privilege]),'Excess effective privilege detected');
        $effective[$privilege]=true;
    }
    $statement=$db->prepare('SELECT Db,Routine_name,Proc_priv FROM mysql.procs_priv WHERE User=? AND Host=?');
    $statement->execute([$identity['user'],$identity['host']]);
    while ($row=$statement->fetch(PDO::FETCH_ASSOC)) {
        demand($row['Db']===$schema,'Privilege references another schema');
        foreach (array_filter(array_map('trim',explode(',',(string)$row['Proc_priv']))) as $rawPrivilege) {
            demand(strtoupper($rawPrivilege)!=='GRANT','Grant option detected');
            $privilege=normalizePrivilegeKey($rawPrivilege.':'.$row['Routine_name']);
            demand(isset($allowed[$privilege]),'Excess effective privilege detected');
            $effective[$privilege]=true;
        }
    }
    return $effective;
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
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    try { main($argv); }
    catch (Throwable $e) { fwrite(STDERR,"BD-03: ".$e->getMessage().PHP_EOL); exit(4); }
}

/** Compile approved technical rows to parameterized statements; never execute here. */
function prepareSeed(array $seed,array $tables): array {
    $allowed=['estado_registro','recurso_tipo','recurso','recurso_direcciones','mst_per_clientes_tipos_id','tipos_de_documentos','sucursales','mst_per_clientes','documentos_clientes','usuarios','perfiles','perfil_usuario','perfil_recurso','inv_stock_init_lock'];
    demand(($seed['status']??null)==='approved' && isset($seed['rows']) && is_array($seed['rows']) && $seed['rows']!==[],'Invalid seed');
    $admin=$seed['technical_admin']??null;
    demand(is_array($admin) && is_string($admin['user_id']??null) && $admin['user_id']!=='' && ($admin['profile']??null)==='technical_admin','Missing technical administrator');
    demand(($admin['operational_privileges']??null)===[],'Technical administrator cannot receive operational privileges');
    demand(is_array($admin['user_reference']??null) && is_array($admin['profile_reference']??null) && is_array($admin['relation_references']??null) && $admin['relation_references']!==[],'Incomplete technical administrator references');
    demand(seedReferenceExists($seed['rows'],$admin['user_reference'],$admin['user_id']),'Technical administrator does not exist');
    demand(seedReferenceExists($seed['rows'],$admin['profile_reference'],$admin['profile']),'Technical administrator profile does not exist');
    foreach ($admin['relation_references'] as $reference) demand(seedReferenceExists($seed['rows'],$reference,null),'Missing technical administrator relation');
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
        $steps[]=['id'=>'SEED:'.$table.':'.count($steps),'sql'=>$sql,'params'=>array_values($row),'sha256'=>stepHash(['sql'=>$sql,'params'=>array_values($row)])];
    }
    return $steps;
}
function seedReferenceExists(array $rows,array $reference,?string $expectedValue): bool {
    demand(is_string($reference['table']??null) && is_string($reference['column']??null) && array_key_exists('value',$reference),'Invalid technical administrator reference');
    demand($reference['value']!==null,'Technical administrator reference cannot be null');
    if ($expectedValue!==null) demand($reference['value']===$expectedValue,'Technical administrator reference mismatch');
    foreach ($rows as $entry) {
        if (($entry['table']??null)===$reference['table'] && is_array($entry['values']??null) && array_key_exists($reference['column'],$entry['values']) && $entry['values'][$reference['column']] === $reference['value']) return true;
    }
    return false;
}

/** Recovery inspection is read-only; an interrupted run is never resumed automatically. */
function inspectJournal(string $path,string $manifest,array $steps): array {
    $lines=file($path,FILE_IGNORE_NEW_LINES);
    demand(is_array($lines),'Journal unavailable');
    $events=array_map(static fn(string $line): array=>json_decode($line,true,512,JSON_THROW_ON_ERROR),$lines);
    return verifyJournalChain($events,$manifest,$steps);
}

function stepHash(array $step): string {
    if (!isset($step['params']) && !isset($step['context'])) return hash('sha256',$step['sql']);
    return hash('sha256',json_encode([$step['sql'],$step['params']??null,$step['context']??null],JSON_THROW_ON_ERROR));
}
function validatePrivilegeMatrix(array $matrix,array $owner,array $target,array $installer,array $runtime): void {
    demand(($matrix['status']??null)==='approved','Privilege matrix not approved');
    $allowed=['installer'=>['CREATE','ALTER','INDEX','REFERENCES','CREATE VIEW','SHOW VIEW','CREATE ROUTINE','ALTER ROUTINE','TRIGGER','SELECT','INSERT','EXECUTE'],'definer'=>['SELECT','INSERT','UPDATE','DELETE','EXECUTE','TRIGGER'],'runtime'=>['SELECT','INSERT','UPDATE','DELETE','EXECUTE']];
    validateIdentitySeparation($installer,$owner,$runtime);
    $schema=validateTarget($target)['database'];
    demand(!array_diff(array_keys($allowed),array_keys($matrix['roles']??[])) && !array_diff(array_keys($matrix['roles']??[]),array_keys($allowed)),'Privilege roles must be exact');
    $identities=[];
    foreach ($allowed as $role=>$privileges) {
        $entry=$matrix['roles'][$role]??[];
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
        demand(!array_diff(array_keys($entry),['user','host','schema','privileges','grant_option','global_privileges','inherited_roles','other_schemas']),'Unexpected privilege fields');
    }
}

function verifyJournalChain(array $events, string $manifest, array $steps): array {
    if (!preg_match('/^[a-f0-9]{64}$/D',$manifest)) throw new RuntimeException('Invalid manifest');
    $prev=$manifest; $index=0; $started=false; $failed=false;
    foreach ($events as $event) {
        if ($failed || !isset($steps[$index]) || ($event['manifest']??null)!==$manifest || ($event['prev']??null)!==$prev || ($event['id']??null)!==$steps[$index]['id'] || ($event['step_hash']??null)!==$steps[$index]['sha256']) throw new RuntimeException('Journal binding mismatch');
        $hash=$event['hash']??''; unset($event['hash']);
        if (!hash_equals(hash('sha256',json_encode($event,JSON_THROW_ON_ERROR)), $hash)) throw new RuntimeException('Journal hash mismatch');
        $state=$event['event']??null;
        if (!$started && $state==='started') $started=true;
        elseif ($started && $state==='completed') {$started=false; ++$index;}
        elseif ($started && $state==='failed') $failed=true;
        else throw new RuntimeException('Invalid transition');
        $prev=$hash;
    }
    return ['completed'=>$index,'incomplete'=>$started||$index<count($steps),'automatic_resume'=>false];
}

function appendChainEvent($log,string $manifest,string $prev,array $step,string $state): string {
    $event=['manifest'=>$manifest,'prev'=>$prev,'id'=>$step['id'],'step_hash'=>$step['sha256'],'event'=>$state];
    $event['hash']=hash('sha256',json_encode($event,JSON_THROW_ON_ERROR));
    journal($log,$event);
    return $event['hash'];
}
