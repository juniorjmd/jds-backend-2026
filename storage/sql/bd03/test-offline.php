<?php
declare(strict_types=1);
require __DIR__.'/install.php';
$n=0;
function test(bool $ok): void { global $n; demand($ok,'Test failed'); ++$n; }
function rejects(callable $f): void { try {$f();} catch (RuntimeException $e) {test(true);return;} throw new RuntimeException('Expected rejection'); }
$tables=['estado_registro'=>"CREATE TABLE `estado_registro` (\n `id` int NOT NULL,\n `estado` char(1)\n) ENGINE=InnoDB"];
$row=['table'=>'estado_registro','values'=>['id'=>1,'estado'=>'A']];
$seed=['status'=>'approved','rows'=>[$row]];
$s=prepareSeed($seed,$tables);
test(count($s)===1 && $s[0]['params']===['A',1]);
test(str_contains($s[0]['sql'],'(`estado`,`id`) VALUES (?,?)'));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[$row,$row]],$tables));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[['table'=>'session','values'=>['id'=>1]]]],$tables));
rejects(fn()=>prepareSeed(['status'=>'approved','rows'=>[['table'=>'estado_registro','values'=>['unknown'=>1]]]],$tables));
rejects(fn()=>prepareSeed(['status'=>'pending','rows'=>[$row]],$tables));
rejects(fn()=>renderObject(['template'=>'{{TENANT_DEFINER}}'],[],'root','localhost'));
rejects(fn()=>renderObject(['template'=>'{{TENANT_DEFINER}} {{ID_EMPLEADO_FALLBACK_SIN_RELACION}}'],[],'owner_qa','localhost'));
$target=['host'=>'127.0.0.1','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307];
test(validateTarget($target)===$target);
rejects(fn()=>validateTarget(['host'=>'127.0.0.1','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307,'extra'=>'rejected']));
rejects(fn()=>validateTarget(['host'=>'remote.example','database'=>'jds_carwash_qa','tenant'=>'empresa-qa','port'=>3307]));
assertEffectivePrivileges(['PROCEDURE:sp_login'=>['SELECT:usuarios','EXECUTE:sp_login']],['SELECT:usuarios'=>true,'EXECUTE:sp_login'=>true]);
rejects(fn()=>assertEffectivePrivileges(['PROCEDURE:sp_login'=>['UPDATE:usuarios']],['SELECT:usuarios'=>true]));
$p=tempnam(sys_get_temp_dir(),'bd03');
try {
 file_put_contents($p,json_encode(['event'=>'started','id'=>'TABLE:x','sha256'=>str_repeat('a',64)]).PHP_EOL);
 test(inspectJournal($p)['incomplete']===['TABLE:x']);
 file_put_contents($p,json_encode(['event'=>'completed','id'=>'TABLE:x','sha256'=>str_repeat('a',64)]).PHP_EOL,FILE_APPEND);
 test(inspectJournal($p)['incomplete']===[]);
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
