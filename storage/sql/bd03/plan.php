<?php
declare(strict_types=1);
// Produce an offline, non-executable installation work plan. Never connects to SQL.
if (PHP_SAPI !== 'cli' || $argc !== 3) { exit(2); }
try {
    $dir=$argv[1];
    $raw=file_get_contents($dir.'/manifest.json');
    if ($raw===false || hash('sha256',$raw)!==$argv[2]) { throw new RuntimeException('Manifest mismatch'); }
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $tables=json_decode(file_get_contents($dir.'/tables.json'),true,512,JSON_THROW_ON_ERROR);
    $objects=json_decode(file_get_contents($dir.'/object-templates.json'),true,512,JSON_THROW_ON_ERROR);
    if (array_map(fn($v)=>hash('sha256',$v),$tables)!==$m['table_sha256'] || hash('sha256',json_encode($objects,JSON_THROW_ON_ERROR))!==$m['object_metadata_sha256']) { throw new RuntimeException('Artifact mismatch'); }
    if (!is_array($m['target']) || !isset($m['target']['host'],$m['target']['database'],$m['target']['tenant'],$m['target']['port'],$m['target']['version']) || !in_array($m['target']['host'],['localhost','127.0.0.1'],true)) { throw new RuntimeException('Unauthorized target'); }
    if (!is_string($m['target']['database']) || preg_match('/^[A-Za-z0-9_]+$/D',$m['target']['database'])!==1 || !is_string($m['target']['tenant']) || preg_match('/^[A-Za-z0-9_-]+$/D',$m['target']['tenant'])!==1 || !is_int($m['target']['port']) || $m['target']['port']<1 || $m['target']['port']>65535 || $m['target']['version']!=='11.5.2') { throw new RuntimeException('Invalid target'); }
    $steps=[];
    foreach ($m['table_order'] as $name) {
        $steps[]=['phase'=>'table','name'=>$name,'sha256'=>$m['table_sha256'][$name],'execution'=>'blocked'];
    }
    foreach ($objects as $key=>$object) {
        $steps[]=['phase'=>'programmable','name'=>$key,'sha256'=>hash('sha256',$object['template']),'dependencies'=>$object['object_dependencies'],'context'=>$object['creation_sql_mode'],'execution'=>'blocked'];
    }
    $plan=['status'=>'BLOCKED_NOT_INSTALLABLE','manifest_sha256'=>$argv[2],'target'=>$m['target'],'steps'=>$steps,'candidate_creation_order'=>$m['candidate_creation_order'],'seed'=>['status'=>'blocked','catalog'=>'approved identification and parameters','administrator'=>'approved synthetic identity and profile; local secret only','sessions'=>'empty'],'preflight'=>['verify server and tenant mapping','empty schema including programmable objects','approved context and definer privileges','independent approval bound to final manifest'],'postflight'=>['compare object definitions and modes','verify catalogs, identity and grants','verify no sessions or business rows','authorized isolated WAMP acceptance'],'recovery'=>['stop at first failure','external step journal with hashes','isolate partial schema','no automatic DROP or resume']];
    echo json_encode($plan,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR,"Invalid plan inputs.\n"); exit(1); }
