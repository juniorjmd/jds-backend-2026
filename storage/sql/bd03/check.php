<?php
declare(strict_types=1);
// Offline installation gate and recovery classification. No database connection.
if (PHP_SAPI !== 'cli' || $argc !== 4) { exit(2); }
try {
    $dir = $argv[1];
    $raw = file_get_contents($dir.'/manifest.json');
    if ($raw === false || hash('sha256',$raw) !== $argv[2]) { throw new RuntimeException('Manifest hash mismatch'); }
    $m = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($m['target']) || !isset($m['target']['host'],$m['target']['database'],$m['target']['tenant'],$m['target']['port'],$m['target']['version']) || !in_array($m['target']['host'],['localhost','127.0.0.1'],true)) { throw new RuntimeException('Unauthorized target'); }
    if (!is_string($m['target']['database']) || preg_match('/^[A-Za-z0-9_]+$/D',$m['target']['database'])!==1 || !is_string($m['target']['tenant']) || preg_match('/^[A-Za-z0-9_-]+$/D',$m['target']['tenant'])!==1 || !is_int($m['target']['port']) || $m['target']['port']<1 || $m['target']['port']>65535 || $m['target']['version']!=='11.5.2') { throw new RuntimeException('Invalid target'); }
    foreach (['tables.json'=>'table_sha256','object-templates.json'=>'object_sha256'] as $file=>$field) {
        $data = json_decode(file_get_contents($dir.'/'.$file),true,512,JSON_THROW_ON_ERROR);
        $hashes = array_map(fn($v)=>hash('sha256',is_array($v)?$v['template']:$v),$data);
        if ($hashes !== $m[$field]) { throw new RuntimeException('Artifact hash mismatch'); }
    }
    $objects = json_decode(file_get_contents($dir.'/object-templates.json'),true,512,JSON_THROW_ON_ERROR);
    if (hash('sha256',json_encode($objects,JSON_THROW_ON_ERROR)) !== $m['object_metadata_sha256']) { throw new RuntimeException('Object metadata hash mismatch'); }
    $e = json_decode(file_get_contents($argv[3]),true,512,JSON_THROW_ON_ERROR);
    if ($e['target'] !== $m['target'] || $e['manifest_sha256'] !== $argv[2]) { throw new RuntimeException('Evidence target mismatch'); }
    $counts = $e['observed_counts'];
    foreach (['tables','views','routines','triggers'] as $key) {
        if (!isset($counts[$key]) || !is_int($counts[$key]) || $counts[$key]<0) { throw new RuntimeException('Invalid evidence counts'); }
    }
    if (array_sum($counts)>0) {
        fwrite(STDOUT,"RECOVERY_REQUIRED: isolate target; preserve evidence; no automatic DROP or resume.\n");
        exit(3);
    }
    if ($m['status'] !== 'READY_FOR_REVIEW' || !empty($m['pending_objects']) || !empty($m['blockers'])) {
        fwrite(STDOUT,"BLOCKED_NOT_INSTALLABLE\n");
        exit(4);
    }
    // No approval or execution path exists in this candidate.
    fwrite(STDOUT,"REVIEW_REQUIRED: no installation authorized by this tool.\n");
    exit(4);
} catch (Throwable $e) {
    fwrite(STDERR,"BD-03 gate: invalid or missing evidence.\n");
    exit(1);
}
