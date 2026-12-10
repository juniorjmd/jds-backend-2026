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
$p=tempnam(sys_get_temp_dir(),'bd03');
try {
 file_put_contents($p,json_encode(['event'=>'started','id'=>'TABLE:x','sha256'=>str_repeat('a',64)]).PHP_EOL);
 test(inspectJournal($p)['incomplete']===['TABLE:x']);
 file_put_contents($p,json_encode(['event'=>'completed','id'=>'TABLE:x','sha256'=>str_repeat('a',64)]).PHP_EOL,FILE_APPEND);
 test(inspectJournal($p)['incomplete']===[]);
} finally {unlink($p);}
echo "PASS $n offline assertions\n";
