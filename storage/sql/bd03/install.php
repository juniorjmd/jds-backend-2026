<?php
declare(strict_types=1);
// Installation engine candidate. Current compiler never emits an approved manifest.
// No credentials in arguments, no account creation, no GRANT, no automatic recovery.
if (PHP_SAPI !== 'cli' || $argc !== 4) { exit(2); }
function demand(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function readJson(string $file): array { return json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR); }
function journal($handle,array $event): void {
    $line=json_encode($event,JSON_THROW_ON_ERROR).PHP_EOL;
    demand(fwrite($handle,$line)===strlen($line) && fflush($handle),'Journal write failed');
    if (function_exists('fsync')) demand(fsync($handle),'Journal sync failed');
}
try {
    $dir=$argv[1]; $raw=file_get_contents($dir.'/manifest.json');
    demand($raw!==false && hash('sha256',$raw)===$argv[2],'Manifest mismatch');
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    demand($m['target']===['database'=>'jds_carwash_ux','tenant'=>'empresa-ux','port'=>3307],'Wrong target');
    // Deliberately fail before any connection: approval integration is not yet authorized.
    demand($m['status']==='APPROVED_FOR_INSTALLATION' && empty($m['pending_objects']) && empty($m['blockers']),'Installation blocked');
    throw new RuntimeException('Independent approval verification and seed contract not implemented; connection disabled');
} catch (Throwable $e) { fwrite(STDERR,"BD-03: ".$e->getMessage().PHP_EOL); exit(4); }

// Engine primitives for subsequent reviewed integration. Not invoked by this CLI.
function installSteps(PDO $db,array $steps,$log): void {
    foreach ($steps as $step) {
        demand(is_string($step['sql']) && hash('sha256',$step['sql'])===$step['sha256'],'Step integrity mismatch');
        journal($log,['event'=>'started','id'=>$step['id'],'sha256'=>$step['sha256']]);
        try {
            $db->exec($step['sql']);
            journal($log,['event'=>'completed','id'=>$step['id'],'sha256'=>$step['sha256']]);
        } catch (Throwable $e) {
            journal($log,['event'=>'failed','id'=>$step['id'],'sha256'=>$step['sha256']]);
            throw new RuntimeException('RECOVERY_REQUIRED: isolate target; no automatic rollback or resume');
        }
    }
}
function inspectTarget(PDO $db): array {
    $identity=$db->query('SELECT DATABASE() AS db, @@port AS port, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
    demand($identity['db']==='jds_carwash_ux' && (int)$identity['port']===3307 && preg_match('/^11\\.5\\.2-MariaDB/',$identity['version'])===1,'Server identity mismatch');
    $counts=[];
    foreach (['tables'=>"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'",'views'=>"SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()", 'routines'=>"SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()", 'triggers'=>"SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()"] as $key=>$sql) {
        $counts[$key]=(int)$db->query($sql)->fetchColumn();
    }
    return $counts;
}
function preflight(PDO $db): void { demand(array_sum(inspectTarget($db))===0,'RECOVERY_REQUIRED: target not empty'); }
function postflight(PDO $db,array $expected): void {
    demand(inspectTarget($db)===$expected,'Postflight count mismatch; isolate target');
    demand((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")->fetchColumn()===0,'Non-InnoDB table');
}
