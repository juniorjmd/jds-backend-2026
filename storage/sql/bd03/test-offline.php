<?php
declare(strict_types=1);
require __DIR__.'/install.php';
$n=0;
function test(bool $ok): void { global $n; demand($ok,'Test failed'); ++$n; }
function rejects(callable $f): void { try {$f();} catch (RuntimeException $e) {test(true);return;} throw new RuntimeException('Expected rejection'); }
$tables=['estado_registro'=>"CREATE TABLE `estado_registro` (\n `id` int NOT NULL,\n `estado` char(1)\n) ENGINE=InnoDB"];
$row=['table'=>'estado_registro','values'=>['id'=>1,'estado'=>'A']];
$seed=['status'=>'approved','technical_admin'=>['user_id'=>'qa-admin','profile'=>'technical_admin','operational_privileges'=>[]],'rows'=>[$row]];
$s=prepareSeed($seed,$tables);
test(count($s)===1 && $s[0]['params']===['A',1]);
test(str_contains($s[0]['sql'],'(`estado`,`id`) VALUES (?,?)'));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[$row,$row]],$tables));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[['table'=>'session','values'=>['id'=>1]]]],$tables));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[['table'=>'estado_registro','values'=>['unknown'=>1]]]],$tables));
rejects(fn()=>prepareSeed(['status'=>'pending','rows'=>[$row]],$tables));
rejects(fn()=>renderObject(['template'=>'{{TENANT_DEFINER}}'],[],'root','localhost'));
rejects(fn()=>renderObject(['template'=>'{{TENANT_DEFINER}} {{ID_EMPLEADO_FALLBACK_SIN_RELACION}}'],[],'owner_qa','localhost'));
$target=['host'=>'127.0.0.1','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307,'version'=>'11.5.2'];
test(validateTarget($target)===$target);
rejects(fn()=>validateTarget(['host'=>'127.0.0.1','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307,'extra'=>'rejected']));
rejects(fn()=>validateTarget(['host'=>'remote.example','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307]));
rejects(fn()=>validateTarget(['host'=>'127.0.0.1','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307,'version'=>'11.4.0']));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[$row]],$tables));
rejects(fn()=>prepareSeed(['status'=>'approved','technical_admin'=>['user_id'=>'qa-admin','profile'=>'technical_admin','operational_privileges'=>['SELECT']],'rows'=>[$row]],$tables));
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
validatePostflightInputs(['tables'=>1,'views'=>1,'routines'=>1,'triggers'=>0],['PROCEDURE:sp_login'],$target,$installer,$definer,$runtime);
rejects(fn()=>validatePostflightInputs([],['PROCEDURE:sp_login'],$target,$installer,$definer,$runtime));
rejects(fn()=>validatePostflightInputs(['tables'=>1],[],$target,$installer,$definer,$runtime));
rejects(fn()=>validateIdentitySeparation($installer,$installer,$runtime));
$badMatrix=$matrix; $badMatrix['roles']['runtime']['schema']='other_schema'; rejects(fn()=>validatePrivilegeMatrix($badMatrix,$definer,$target,$installer,$runtime));
$badMatrix=$matrix; $badMatrix['roles']['runtime']['global_privileges']=['SELECT']; rejects(fn()=>validatePrivilegeMatrix($badMatrix,$definer,$target,$installer,$runtime));
$badMatrix=$matrix; $badMatrix['roles']['runtime']['inherited_roles']=['role_x']; rejects(fn()=>validatePrivilegeMatrix($badMatrix,$definer,$target,$installer,$runtime));
$badMatrix=$matrix; $badMatrix['roles']['runtime']['other_schemas']=['other_schema']; rejects(fn()=>validatePrivilegeMatrix($badMatrix,$definer,$target,$installer,$runtime));
$lock=acquireTargetLock($target);
try { rejects(fn()=>acquireTargetLock($target)); } finally { releaseTargetLock($lock); }
$lock=acquireTargetLock($target); releaseTargetLock($lock); test(true);
assertEffectivePrivileges(['PROCEDURE:sp_login'=>['SELECT:usuarios','EXECUTE:sp_login']],['SELECT:usuarios'=>true,'EXECUTE:sp_login'=>true]);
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
echo "PASS $n offline assertions\n";
