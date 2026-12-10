<?php
declare(strict_types=1);
require __DIR__.'/install.php';
$n=0;
function test(bool $ok): void { global $n; demand($ok,'Test failed'); ++$n; }
function rejects(callable $f): void { try {$f();} catch (RuntimeException $e) {test(true);return;} throw new RuntimeException('Expected rejection'); }
$tables=[
 'estado_registro'=>"CREATE TABLE `estado_registro` (\n `id` int NOT NULL,\n `estado` char(1)\n) ENGINE=InnoDB",
 'usuarios'=>"CREATE TABLE `usuarios` (\n `id` varchar(32) NOT NULL\n) ENGINE=InnoDB",
 'perfiles'=>"CREATE TABLE `perfiles` (\n `codigo` varchar(32) NOT NULL\n) ENGINE=InnoDB",
 'perfil_usuario'=>"CREATE TABLE `perfil_usuario` (\n `usuario_id` varchar(32) NOT NULL,\n `perfil_id` varchar(32) NOT NULL\n) ENGINE=InnoDB",
 'perfil_recurso'=>"CREATE TABLE `perfil_recurso` (\n `perfil_id` varchar(32) NOT NULL,\n `recurso_id` varchar(32) NOT NULL\n) ENGINE=InnoDB",
];
$row=['table'=>'estado_registro','values'=>['id'=>1,'estado'=>'A']];
$adminRows=[
 ['table'=>'usuarios','values'=>['id'=>'qa-admin']],
 ['table'=>'perfiles','values'=>['codigo'=>'technical_admin']],
 ['table'=>'perfil_usuario','values'=>['usuario_id'=>'qa-admin','perfil_id'=>'technical_admin']],
];
$seed=['status'=>'approved','technical_admin'=>[
 'user_id'=>'qa-admin','profile'=>'technical_admin','operational_privileges'=>[],
 'user_reference'=>['table'=>'usuarios','column'=>'id','value'=>'qa-admin'],
 'profile_reference'=>['table'=>'perfiles','column'=>'codigo','value'=>'technical_admin'],
 'relation_references'=>[
  ['table'=>'perfil_usuario','user_column'=>'usuario_id','profile_column'=>'perfil_id','columns'=>['usuario_id'=>'qa-admin','perfil_id'=>'technical_admin']],
  ['table'=>'perfil_recurso','user_column'=>'perfil_id','profile_column'=>'perfil_id','expect_absent'=>true,'columns'=>['perfil_id'=>'technical_admin']],
 ],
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
$missingReference=$seed; $missingReference['technical_admin']['relation_references']=[['table'=>'perfil_usuario','column'=>'usuario_id','value'=>'missing']]; rejects(fn()=>prepareSeed($missingReference,$tables));
$missingColumn=$seed; $missingColumn['technical_admin']['relation_references']=[['table'=>'perfil_usuario','user_column'=>'missing','profile_column'=>'perfil_id','columns'=>['missing'=>'qa-admin','perfil_id'=>'technical_admin']]]; rejects(fn()=>prepareSeed($missingColumn,$tables));
$nullReference=$seed; $nullReference['technical_admin']['relation_references']=[['table'=>'perfil_usuario','user_column'=>'usuario_id','profile_column'=>'perfil_id','columns'=>['usuario_id'=>'qa-admin','perfil_id'=>null]]]; rejects(fn()=>prepareSeed($nullReference,$tables));
$arbitraryRelation=$seed; $arbitraryRelation['technical_admin']['relation_references']=[['table'=>'estado_registro','user_column'=>'id','profile_column'=>'id','columns'=>['id'=>'technical_admin']]]; rejects(fn()=>prepareSeed($arbitraryRelation,$tables));
$installer=['role'=>'installer','user'=>'bd03_installer','host'=>'localhost'];
$definer=['role'=>'definer','user'=>'bd03_definer','host'=>'localhost'];
$runtime=['role'=>'runtime','user'=>'bd03_runtime','host'=>'localhost'];
$matrix=['status'=>'approved','roles'=>[
 'installer'=>['user'=>'bd03_installer','host'=>'localhost','schema'=>'jds_carwash_qa','privileges'=>['CREATE'],'grant_option'=>false,'global_privileges'=>[],'inherited_roles'=>[],'other_schemas'=>[]],
 'definer'=>['user'=>'bd03_definer','host'=>'localhost','schema'=>'jds_carwash_qa','privileges'=>['SELECT'],'grant_option'=>false,'global_privileges'=>[],'inherited_roles'=>[],'other_schemas'=>[]],
 'runtime'=>['user'=>'bd03_runtime','host'=>'localhost','schema'=>'jds_carwash_qa','privileges'=>['SELECT'],'grant_option'=>false,'global_privileges'=>[],'inherited_roles'=>[],'other_schemas'=>[]],
]];
validateIdentitySeparation($installer,$definer,$runtime);
validatePrivilegeMatrix($matrix,$definer,$target,$installer,$runtime);
test(requiredPrivileges(['VIEW:x'=>['template'=>'CREATE DEFINER = `owner` VIEW x AS SELECT 1','security_review'=>['required_privileges'=>['SELECT:usuarios']]]])['VIEW:x']['role']==='definer');
test(count(partitionCreationSteps([['id'=>'VIEW:x','sql'=>'CREATE DEFINER = `owner` VIEW x AS SELECT 1','sha256'=>'x','phase'=>'dba']],$installer,$definer)['dba'])===1);
rejects(fn()=>partitionCreationSteps([['id'=>'VIEW:x','sql'=>'CREATE DEFINER = `owner` VIEW x AS SELECT 1','sha256'=>'x','phase'=>'installer']],$installer,$definer));
rejects(fn()=>verifyInstallationBundle(['artifact_sha256'=>array_fill_keys(['seed','context','plan','grants','owner','installer','runtime','exclusions','evidence','evidence_signature','evidence_public_key'],'')],[]));
$bundleFiles=array_fill_keys(['seed','context','plan','grants','owner','installer','runtime','exclusions','evidence','evidence_signature','evidence_public_key'],'signed');
$bundleApproval=['artifact_sha256'=>array_fill_keys(array_keys($bundleFiles),hash('sha256','signed'))];
verifyInstallationBundle($bundleApproval,$bundleFiles);
$missingInstaller=$bundleApproval; unset($missingInstaller['artifact_sha256']['installer']); rejects(fn()=>verifyInstallationBundle($missingInstaller,$bundleFiles));
$missingRuntime=$bundleApproval; unset($missingRuntime['artifact_sha256']['runtime']); rejects(fn()=>verifyInstallationBundle($missingRuntime,$bundleFiles));
test(postflightObjectKeys(['VIEW:a'=>[],'VIEW:excluded'=>[]],['VIEW:excluded'])===['VIEW:a']);
test(postflightObjectKeys(['VIEW:a'=>[]],['VIEW:missing'],['VIEW:missing'])===['VIEW:a']);
rejects(fn()=>postflightObjectKeys(['VIEW:a'=>[]],['VIEW:missing']));
test(requiredPrivileges(['VIEW:excluded'=>['security_review'=>['required_privileges'=>['SELECT:usuarios']]]],['VIEW:excluded'])===[]);
test(normalizeSql("SELECT  'literal  with   spaces' AS `x`")!==normalizeSql("SELECT 'literal with spaces' AS `x`"));
test(normalizeSql("SELECT 1 -- comment\n + 2")!==normalizeSql("SELECT 1 -- comment + 2"));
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
$lock=acquireTargetLock($target);
$aliasTarget=$target; $aliasTarget['host']='localhost'; $aliasTarget['tenant']='other-tenant';
try { putenv('BD03_LOCK_DIR='.sys_get_temp_dir().DIRECTORY_SEPARATOR.'bypass'); rejects(fn()=>acquireTargetLock($aliasTarget)); } finally { releaseTargetLock($lock); }
$lock=acquireTargetLock($target); releaseTargetLock($lock); test(true);
assertEffectivePrivileges(['PROCEDURE:sp_login'=>['SELECT:usuarios','EXECUTE:sp_login']],['SELECT:usuarios'=>true,'EXECUTE:sp_login'=>true]);
assertEffectivePrivileges(['PROCEDURE:sp_login'=>['SELECT']],['SELECT'=>true]);
rejects(fn()=>assertEffectivePrivileges(['PROCEDURE:sp_login'=>['UPDATE:usuarios']],['SELECT:usuarios'=>true]));
$p=tempnam(sys_get_temp_dir(),'bd03');
try {
 file_put_contents($p,json_encode(['event'=>'started','id'=>'TABLE:x','sha256'=>str_repeat('a',64)]).PHP_EOL);
 rejects(fn()=>inspectJournal($p,$manifest??str_repeat('a',64),[]));
 file_put_contents($p,json_encode(['event'=>'completed','id'=>'TABLE:x','sha256'=>str_repeat('a',64)]).PHP_EOL,FILE_APPEND);
 rejects(fn()=>inspectJournal($p,str_repeat('a',64),[]));
} finally {unlink($p);}
$manifest=str_repeat('b',64);
$steps=[['id'=>'TABLE:estado_registro','sql'=>'CREATE TABLE `estado_registro` (`id` INT)','sha256'=>hash('sha256','CREATE TABLE `estado_registro` (`id` INT)')]];
$p=tempnam(sys_get_temp_dir(),'bd03-chain');
$handle=fopen($p,'c+b');
try {
 $prev=appendChainEvent($handle,$manifest,$manifest,$steps[0],'started');
 appendChainEvent($handle,$manifest,$prev,$steps[0],'completed');
 fflush($handle);
 test(inspectJournal($p,$manifest,$steps)['completed']===1);
 fseek($handle,0,SEEK_END);
 fwrite($handle,json_encode(['manifest'=>$manifest,'prev'=>'tampered','id'=>'TABLE:estado_registro','step_hash'=>$steps[0]['sha256'],'event'=>'started','hash'=>'bad']).PHP_EOL);
 fflush($handle);
 rejects(fn()=>inspectJournal($p,$manifest,$steps));
} finally {fclose($handle);unlink($p);}
$evidencePayload=json_encode([
 'manifest_sha256'=>str_repeat('a',64),'target'=>$target,'nonce'=>str_repeat('c',64),
 'expires_at'=>time()+300,'issued_at'=>time(),'phase'=>'BD03_QA_PREINSTALL','issuer'=>'seg-qa','candidate_sha256'=>str_repeat('a',64),
 'accounts'=>['installer=bd03_installer@localhost','definer=bd03_definer@localhost','runtime=bd03_runtime@localhost'],
 'privileges'=>['status'=>'verified','tuples'=>expectedPrivilegeTuples($matrix,$target,$installer,$definer,$runtime)],
 'dba_creation'=>['status'=>'approved','set_user_permanent'=>false,'definer'=>$definer['user'].'@'.$definer['host'],'objects'=>[]],
],JSON_THROW_ON_ERROR);
$keyPair=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
if ($keyPair===false) throw new RuntimeException('OpenSSL test key generation failed');
openssl_sign($evidencePayload,$evidenceSignature,$keyPair,OPENSSL_ALGO_SHA256);
$keyDetails=openssl_pkey_get_details($keyPair);
$verifiedEvidence=verifyIndependentEvidence($evidencePayload,$evidenceSignature,$keyDetails['key'],str_repeat('a',64),$target);
verifyEffectivePrivileges($verifiedEvidence,$target,[], $matrix,$installer,$definer,$runtime);
verifyDbaCreationEvidence($verifiedEvidence,[], $definer);
test(true);
rejects(fn()=>verifyIndependentEvidence($evidencePayload,'invalid',$keyDetails['key'],str_repeat('a',64),$target));
$legacyPayload=json_encode(['manifest_sha256'=>str_repeat('a',64),'target'=>$target,'nonce'=>str_repeat('d',64),'expires_at'=>time()+300,'phase'=>'BD03_QA_PREINSTALL'],JSON_THROW_ON_ERROR);
openssl_sign($legacyPayload,$legacySignature,$keyPair,OPENSSL_ALGO_SHA256);
rejects(fn()=>verifyIndependentEvidence($legacyPayload,$legacySignature,$keyDetails['key'],str_repeat('a',64),$target));
echo "PASS $n offline assertions\n";
