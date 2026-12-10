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
    // The namespace is fixed and must be provisioned with restrictive ACLs by the DBA.
    $base=PHP_OS_FAMILY==='Windows'?'C:\\ProgramData':'/var/lock';
    $root=rtrim($base,"\\/").DIRECTORY_SEPARATOR.'JDS'.DIRECTORY_SEPARATOR.'BD03'.DIRECTORY_SEPARATOR.'locks';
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
    $evidenceKeyPath=__DIR__.'/../../../../config/bd03-trust/evidence-public.pem';
    demand(is_file($evidenceKeyPath),'Independent evidence trust anchor not provisioned');
    $evidenceKey=file_get_contents($evidenceKeyPath);
    $payload=file_get_contents($bundle.'/approval.json');
    $signature=file_get_contents($bundle.'/approval.sig');
    demand(is_string($key) && is_string($payload) && is_string($signature),'Missing approval material');
    $approval=verifyApproval($payload,$signature,$key,$argv[2],$target);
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
    $identities=[json_decode($files['installer'],true,512,JSON_THROW_ON_ERROR),json_decode($files['owner'],true,512,JSON_THROW_ON_ERROR),json_decode($files['runtime'],true,512,JSON_THROW_ON_ERROR)];
    $evidence=verifyIndependentEvidence($files['evidence'],$files['evidence_signature'],$evidenceKey,$argv[2],$target,$identities,'BD03_QA_PREINSTALL');
    verifyDbaCreationEvidence($evidence,$prepared,json_decode($files['owner'],true,512,JSON_THROW_ON_ERROR));
    if (count($argv)===4) {
        fwrite(STDOUT,json_encode(['status'=>'VERIFIED_OFFLINE','target'=>$target,'steps'=>count($prepared)],JSON_THROW_ON_ERROR).PHP_EOL);
        return;
    }
    demand(getenv('BD03_EXECUTION_RELEASE')==='1','Execution release is not enabled');
    demand(($approval['execution_authorized']??false)===true,'Independent execution approval required');
    consumeEvidenceNonce($evidence['nonce'],$target);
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
        verifyInstallerIdentity($db,$installer);
        verifyEffectivePrivileges($evidence,$target,$required,$matrix,$installer,$owner,$runtime);
        $journalPath=getenv('BD03_JOURNAL_PATH');
        demand(is_string($journalPath) && $journalPath!=='','Journal path must be supplied by environment');
        $handle=fopen($journalPath,'c+b');
        demand(is_resource($handle),'Unable to open journal');
        try {
            demand(fstat($handle)['size']===0,'Existing journal requires recovery review');
            $partitions=partitionCreationSteps($prepared,$installer,$owner);
            installSteps($db,$partitions['installer'],$handle,$argv[2]);
        } finally {
            fclose($handle);
        }
        $seed=json_decode($files['seed'],true,512,JSON_THROW_ON_ERROR);
        $postflightPath=getenv('BD03_POSTFLIGHT_EVIDENCE_PATH');
        demand(is_string($postflightPath) && $postflightPath!=='','Fresh postflight evidence path must be supplied');
        $postflightPayload=file_get_contents($postflightPath);
        $postflightSignature=file_get_contents($postflightPath.'.sig');
        demand(is_string($postflightPayload) && is_string($postflightSignature),'Fresh postflight evidence is missing');
        $postflightEvidence=verifyIndependentEvidence($postflightPayload,$postflightSignature,$evidenceKey,$argv[2],$target,$identities,'BD03_QA_POSTFLIGHT');
        postflight($db,$target,$m['expected_counts']??[],$objects,$excluded,$installer,$owner,$runtime,$required,$matrix,$prepared,$seed,$m['missing_templates']??[],$postflightEvidence);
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
function postflight(PDO $db,array $target,array $expected,array $objects,array $excluded,array $installer,array $owner,array $runtime,array $required,array $matrix,array $prepared,array $seed,array $allowedMissing=[],array $evidence=[]): void {
    $installed=postflightObjectKeys($objects,$excluded,$allowedMissing);
    $expected=postflightExpectedCounts($expected,$excluded);
    validatePostflightInputs($expected,$installed,$target,$installer,$owner,$runtime);
    demand(inspectTarget($db,$target)===$expected,'Postflight count mismatch; isolate target');
    demand((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")->fetchColumn()===0,'Non-InnoDB table');
    validateIdentitySeparation($installer,$owner,$runtime);
    $definitions=preparedDefinitions($prepared,$excluded);
    verifyTableInventory($db,$target,$definitions);
    verifyObjectInventory($db,$target,$installed,$owner,$definitions);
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
function showCreateDefinition(PDO $db,string $type,string $name): string {
    $quoted='`'.str_replace('`','``',$name).'`';
    $row=$db->query('SHOW CREATE '.$type.' '.$quoted)->fetch(PDO::FETCH_ASSOC);
    demand(is_array($row),'SHOW CREATE unavailable for '.$type.':'.$name);
    foreach ($row as $key=>$value) {
        if (stripos((string)$key,'create')!==false || stripos((string)$key,'original statement')!==false) return (string)$value;
    }
    throw new RuntimeException('SHOW CREATE definition missing for '.$type.':'.$name);
}
function verifyTableInventory(PDO $db,array $target,array $definitions): void {
    $schema=validateTarget($target)['database'];
    foreach ($definitions as $key=>$definition) {
        if (!str_starts_with($key,'TABLE:')) continue;
        $name=substr($key,6);
        $statement=$db->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND TABLE_TYPE='BASE TABLE'");
        $statement->execute([$schema,$name]);
        demand($statement->fetchColumn()==='InnoDB','Table is not InnoDB: '.$name);
        demand(normalizeSql(showCreateDefinition($db,'TABLE',$name))===normalizeSql($definition),'Postflight table definition mismatch for '.$name);
    }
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
            if (isset($definitions[$key])) demand(normalizeSql(showCreateDefinition($db,$type,(string)$row['object_name']))===normalizeSql($definitions[$key]),'Postflight definition mismatch for '.$key);
        }
    }
    sort($actual); $expected=array_keys(array_flip($expected)); sort($expected);
    demand($actual===$expected,'Postflight object inventory mismatch');
}
function preparedDefinitions(array $prepared,array $excluded): array {
    $definitions=[];
    foreach ($prepared as $step) {
        $id=(string)($step['id']??'');
        if ($id!=='' && !str_starts_with($id,'SEED:') && !in_array($id,$excluded,true)) {
            $definitions[$id]=$step['sql'];
        }
    }
    return $definitions;
}
function normalizeSql(string $sql): string {
    $result=''; $quoted=null; $comment=null; $pendingSpace=false; $length=strlen($sql);
    for ($i=0;$i<$length;$i++) {
        $char=$sql[$i];
        if ($comment==='line') {
            $result.=$char;
            if ($char==="\n") $comment=null;
            continue;
        }
        if ($comment==='block') {
            $result.=$char;
            if ($char==='*' && $i+1<$length && $sql[$i+1]==='/') {
                $result.=$sql[++$i]; $comment=null;
            }
            continue;
        }
        if ($quoted!==null) {
            $result.=$char;
            if ($char==='\\' && $i+1<$length) $result.=$sql[++$i];
            elseif ($char===$quoted && $i+1<$length && $sql[$i+1]===$quoted) $result.=$sql[++$i];
            elseif ($char===$quoted) $quoted=null;
            continue;
        }
        if ($char==='-' && $i+2<$length && $sql[$i+1]==='-' && ctype_space($sql[$i+2])) {
            if ($pendingSpace && $result!=='') $result.=' ';
            $pendingSpace=false; $result.='--'; $comment='line'; $i++; continue;
        }
        if ($char==='#') {
            if ($pendingSpace && $result!=='') $result.=' ';
            $pendingSpace=false; $result.='#'; $comment='line'; continue;
        }
        if ($char==='/' && $i+1<$length && $sql[$i+1]==='*') {
            if ($pendingSpace && $result!=='') $result.=' ';
            $pendingSpace=false; $result.='/*'; $comment='block'; $i++; continue;
        }
        if ($char==="'" || $char==='"' || $char==='`') {
            if ($pendingSpace && $result!=='') $result.=' ';
            $pendingSpace=false; $quoted=$char; $result.=$char; continue;
        }
        if (ctype_space($char)) { $pendingSpace=true; continue; }
        if ($pendingSpace && $result!=='') $result.=' ';
        $pendingSpace=false; $result.=$char;
    }
    return trim($result);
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
function verifySeedState(PDO $db,array $target,array $seed): void {
    demand(($seed['status']??null)==='approved','Postflight seed is not approved');
    $admin=$seed['technical_admin']??null;
    demand(is_array($admin) && ($admin['operational_privileges']??null)===[],'Postflight technical administrator has operational privileges');
    foreach ([$admin['user_reference']??null,$admin['profile_reference']??null] as $reference) {
        demand(is_array($reference),'Postflight seed reference missing');
        $schema=validateTarget($target)['database'];
        demand(is_string($reference['table']??null) && is_string($reference['column']??null) && array_key_exists('value',$reference) && $reference['value']!==null,'Postflight seed reference is incomplete');
        demand(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$reference['table'])===1 && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$reference['column'])===1,'Postflight seed identifier is invalid');
        $statement=$db->prepare('SELECT COUNT(*) FROM `'.$schema.'`.`'.$reference['table'].'` WHERE `'.$reference['column'].'` = ?');
        $statement->execute([$reference['value']]);
        demand((int)$statement->fetchColumn()>0,'Postflight seed reference missing');
    }
}
function verifyRelationships(PDO $db,array $target,array $seed): void {
    $admin=$seed['technical_admin']??[];
    foreach (($admin['relation_references']??[]) as $relation) {
        demand(is_array($relation) && is_string($relation['table']??null) && is_array($relation['columns']??null) && $relation['columns']!==[],'Postflight relation descriptor missing');
        demand(in_array($relation['table'],['perfil_usuario','perfil_recurso'],true),'Postflight relation table is outside the approved model');
        $schema=validateTarget($target)['database'];
        $where=[]; $params=[];
        foreach ($relation['columns'] as $column=>$value) {
            demand(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',(string)$column)===1 && $value!==null,'Postflight relation column is invalid');
            $where[]='`'.$column.'` = ?'; $params[]=$value;
        }
        $sql='SELECT COUNT(*) FROM `'.$schema.'`.`'.$relation['table'].'` WHERE '.implode(' AND ',$where);
        $statement=$db->prepare($sql); $statement->execute($params);
        $exists=(int)$statement->fetchColumn()>0;
        demand(($relation['expect_absent']??false) ? !$exists : $exists,'Postflight technical relation assertion failed');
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
        $phase=$object['creation_phase']??(preg_match('/\bDEFINER\s*=/i',$sql)===1?'dba':'installer');
        demand(in_array($phase,['installer','dba'],true),'Invalid object creation phase');
        $steps[]=['id'=>$key,'sql'=>$sql,'sha256'=>stepHash(['sql'=>$sql,'context'=>$data['context'][$key]]),'context'=>$data['context'][$key],'phase'=>$phase];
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
        $role=$object['security_review']['execution_role']??(preg_match('/\bDEFINER\s*=/i',(string)($object['template']??''))===1?'definer':'installer');
        demand(in_array($role,['installer','definer','runtime'],true),'Invalid privilege execution role');
        $required[$key]=['role'=>$role,'privileges'=>array_values(array_unique(array_filter($privileges,'is_string')))];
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
    return implode('|',[$tuple['role'],$tuple['user'],$tuple['host'],$tuple['schema'],$tuple['type'],$tuple['object'],$tuple['column'],$tuple['privilege'],$tuple['grantable'],$tuple['routine_type']??'']);
}
function expectedPrivilegeTuples(array $matrix,array $target,array $installer,array $definer,array $runtime): array {
    $schema=validateTarget($target)['database'];
    $identities=['installer'=>$installer,'definer'=>$definer,'runtime'=>$runtime];
    $tuples=[];
    foreach ($identities as $role=>$identity) {
        foreach (($matrix['roles'][$role]['privileges']??[]) as $privilege) {
            $descriptor=privilegeDescriptor($privilege);
            $tuples[]=array_merge(['role'=>$role,'user'=>$identity['user'],'host'=>$identity['host'],'schema'=>$schema,'grantable'=>'NO'],$descriptor);
        }
    }
    return $tuples;
}
function verifyEffectivePrivileges(array $evidence,array $target,array $required,array $matrix,array $installer,array $definer,array $runtime): void {
    validateIdentitySeparation($installer,$definer,$runtime);
    demand(($evidence['privileges']['status']??null)==='verified','Independent privilege evidence is not verified');
    $expected=expectedPrivilegeTuples($matrix,$target,$installer,$definer,$runtime);
    $requiredKeys=[];
    foreach ($required as $object=>$requirement) {
        $role=$requirement['role']??'installer';
        $privileges=$requirement['privileges']??$requirement;
        demand(in_array($role,['installer','definer','runtime'],true) && is_array($privileges),'Invalid phase privilege requirement');
        foreach ($privileges as $privilege) {
        $descriptor=privilegeDescriptor($privilege);
        $identity=['installer'=>$installer,'definer'=>$definer,'runtime'=>$runtime][$role];
        $requiredKeys[]=privilegeTupleKey(array_merge(['role'=>$role,'user'=>$identity['user'],'host'=>$identity['host'],'schema'=>validateTarget($target)['database'],'grantable'=>'NO'],$descriptor));
        }
    }
    $actual=$evidence['privileges']['tuples']??null;
    demand(is_array($actual),'Independent privilege tuples missing');
    $actualKeys=array_map('privilegeTupleKey',$actual);
    $expectedKeys=array_map('privilegeTupleKey',$expected);
    sort($actualKeys); sort($expectedKeys);
    demand($actualKeys===$expectedKeys,'Independent privilege evidence differs from approved matrix');
    demand(!array_diff($requiredKeys,$actualKeys),'Installer required privilege missing from independent evidence');
}
function verifyIndependentEvidence(string $payload,string $signature,string $trustedPublicKey,string $manifestHash,array $target,array $identities=[],string $phase='BD03_QA_PREINSTALL'): array {
    demand(openssl_verify($payload,$signature,$trustedPublicKey,OPENSSL_ALGO_SHA256)===1,'Invalid independent evidence signature');
    $evidence=json_decode($payload,true,512,JSON_THROW_ON_ERROR);
    demand(($evidence['manifest_sha256']??null)===$manifestHash && validateTarget($evidence['target']??[])===$target,'Independent evidence binding mismatch');
    demand(is_string($evidence['nonce']??null) && preg_match('/^[a-f0-9]{64}$/D',$evidence['nonce'])===1,'Independent evidence nonce missing');
    demand(is_int($evidence['expires_at']??null) && $evidence['expires_at']>time(),'Independent evidence expired');
    demand(($evidence['phase']??null)===$phase,'Invalid independent evidence phase');
    demand(is_string($evidence['issuer']??null) && $evidence['issuer']!=='','Independent evidence issuer missing');
    demand(is_int($evidence['issued_at']??null) && $evidence['issued_at']<=time(),'Independent evidence issue time invalid');
    demand(($evidence['candidate_sha256']??null)===$manifestHash,'Independent evidence candidate binding missing');
    if ($identities!==[]) {
        $expected=array_map(static fn(array $identity): string=>strtolower(($identity['role']??'').'='.$identity['user'].'@'.$identity['host']),$identities);
        $actual=$evidence['accounts']??null;
        demand(is_array($actual) && array_map('strtolower',$actual)===$expected,'Independent evidence account coverage mismatch');
    }
    return $evidence;
}
function consumeEvidenceNonce(string $nonce,array $target): void {
    demand(preg_match('/^[a-f0-9]{64}$/D',$nonce)===1,'Invalid evidence nonce');
    $base=PHP_OS_FAMILY==='Windows'?'C:\\ProgramData':'/var/lock';
    $root=rtrim($base,"\\/").DIRECTORY_SEPARATOR.'JDS'.DIRECTORY_SEPARATOR.'BD03'.DIRECTORY_SEPARATOR.'nonces';
    demand(is_dir($root) || mkdir($root,0700,true),'Evidence nonce directory unavailable');
    $path=$root.DIRECTORY_SEPARATOR.hash('sha256',canonicalTargetLockKey($target).'|'.$nonce).'.used';
    $handle=@fopen($path,'x');
    demand(is_resource($handle),'Evidence nonce was already consumed');
    fwrite($handle,(string)time()); fclose($handle);
}
function verifyDbaCreationEvidence(array $evidence,array $prepared,array $owner): void {
    $dba=$evidence['dba_creation']??null;
    demand(is_array($dba) && ($dba['status']??null)==='approved' && ($dba['set_user_permanent']??null)===false,'DBA definer creation evidence is missing or unsafe');
    demand(($dba['definer']??null)===$owner['user'].'@'.$owner['host'],'DBA definer mismatch');
    $expected=[];
    foreach ($prepared as $step) {
        if (preg_match('/^(VIEW|PROCEDURE|FUNCTION|TRIGGER):/',$step['id']??'')===1 && preg_match('/\bDEFINER\s*=/i',(string)$step['sql'])===1) $expected[$step['id']]=$step['sha256'];
    }
    $actual=$dba['objects']??null;
    demand(is_array($actual),'DBA object evidence missing');
    demand($actual===$expected,'DBA object evidence does not cover exact definer objects');
}
function partitionCreationSteps(array $steps,array $installer,array $owner): array {
    $installerSteps=[]; $dbaSteps=[];
    foreach ($steps as $step) {
        $hasDefiner=preg_match('/\bDEFINER\s*=/i',(string)$step['sql'])===1;
        $phase=$step['phase']??($hasDefiner?'dba':'installer');
        demand(in_array($phase,['installer','dba'],true),'Invalid creation phase');
        demand($hasDefiner===(($phase==='dba')),'Creation phase does not match DEFINER ownership');
        if ($phase==='dba') $dbaSteps[]=$step;
        else $installerSteps[]=$step;
    }
    return ['installer'=>$installerSteps,'dba'=>$dbaSteps];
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
    validateTechnicalAdminRelations($seed['rows'],$admin,$tables);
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
function validateTechnicalAdminRelations(array $rows,array $admin,array $tables): void {
    $assignmentFound=false; $absenceFound=false;
    foreach ($admin['relation_references'] as $relation) {
        demand(is_array($relation) && is_string($relation['table']??null) && is_array($relation['columns']??null) && $relation['columns']!==[],'Invalid technical administrator relation');
        demand(is_string($relation['user_column']??null) && is_string($relation['profile_column']??null),'Technical administrator relation must identify user and profile columns');
        demand(array_key_exists($relation['user_column'],$relation['columns']) && array_key_exists($relation['profile_column'],$relation['columns']),'Technical administrator relation columns are incomplete');
        demand($relation['columns'][$relation['profile_column']]===$admin['profile'],'Technical administrator relation does not bind the technical profile');
        demand(in_array($relation['table'],['perfil_usuario','perfil_recurso'],true) && isset($tables[$relation['table']]),'Technical administrator relation table is outside the approved model');
        if ($relation['table']==='perfil_usuario') {
            demand($relation['columns'][$relation['user_column']]===$admin['user_id'],'User-profile relation does not bind the technical user');
            demand($relation['user_column']==='usuario_id' && $relation['profile_column']==='perfil_id','User-profile relation columns do not match the model');
            $assignmentFound=true;
        } else {
            demand(($relation['expect_absent']??false)===true && $relation['user_column']==='perfil_id' && $relation['profile_column']==='perfil_id','Operational profile relation must be an absence assertion');
            $absenceFound=true;
        }
        foreach ($relation['columns'] as $column=>$value) demand(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',(string)$column)===1 && $value!==null,'Technical administrator relation contains an invalid value');
        $found=false;
        foreach ($rows as $entry) {
            if (($entry['table']??null)!==$relation['table'] || !is_array($entry['values']??null)) continue;
            $matches=true;
            foreach ($relation['columns'] as $column=>$value) {
                if (!array_key_exists($column,$entry['values']) || $entry['values'][$column]!==$value) {$matches=false; break;}
            }
            if ($matches) {$found=true; break;}
        }
        demand(($relation['expect_absent']??false) ? !$found : $found,'Technical administrator relation assertion failed');
    }
    demand($assignmentFound && $absenceFound,'Technical administrator model relations are incomplete');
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
