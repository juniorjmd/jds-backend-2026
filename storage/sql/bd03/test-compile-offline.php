<?php
declare(strict_types=1);
// Offline CLI regression tests using verified public/sanitized input files.
if (PHP_SAPI !== 'cli' || $argc !== 3) { exit(2); }
function expect(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: '.$label); }
    echo 'PASS: '.$label.PHP_EOL;
}
function cli(array $args): array {
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'xdebug.mode=off'], $args), [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($p)) { throw new RuntimeException('Cannot start PHP CLI'); }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    return [proc_close($p), $out, $err];
}
function cleanTree(string $dir): void {
    foreach (new DirectoryIterator($dir) as $entry) {
        if ($entry->isDot()) { continue; }
        if ($entry->isDir() && !$entry->isLink()) { cleanTree($entry->getPathname()); }
        else { unlink($entry->getPathname()); }
    }
    rmdir($dir);
}
$dir = $argv[1];
$config = $argv[2];
$root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bd03-compile-test-'.bin2hex(random_bytes(12));
if (!mkdir($root,0700)) { exit(1); }
$exitCode = 0;
try {
    $ref = $dir.'/bd03-jds_carwash_test-tablas-ddl-sanitizadas-2026-12-09.json';
    $prior = $dir.'/bd03-auth-schema-reference-sanitized-2026-12-07.json';
    $inventory = $dir.'/bd03-jds_carwash_test-estructura-sanitizada-2026-12-07.json';
    $supp = $dir.'/bd03-candidatos-programables-sanitizados-v2-2026-12-09.json';
    $supp2 = $dir.'/bd03-suplemento-2-objetos-SEG-COORD-019-2026-12-09.json';
    $base = [__DIR__.'/compile.php', $ref, $prior, $inventory, $root.'/compiled', $supp, '9505404b576726bc8432214bedf79372733943f29854f6f567f071af15c898dc', $supp2, '8eed86f92048e1aa8d3f36bd357a11977470e514b0312c399f4b9260a5d4ba0b'];
    [$code, $out, $err] = cli(array_merge($base, ['--target-config', $config]));
    expect($code === 0, 'explicit independent target compiles: '.$err);
    $manifestPath = $root.'/compiled/manifest.json';
    $m = json_decode(file_get_contents($manifestPath),true,512,JSON_THROW_ON_ERROR);
    expect($m['status']==='BLOCKED_NOT_INSTALLABLE' && !empty($m['blockers']), 'manifest remains blocked');
    expect($m['target']===['host'=>'127.0.0.1','database'=>'jds_carwash_ux','tenant'=>'empresa-ux','port'=>3307,'version'=>'11.5.2'], 'manifest target');
    expect($m['expected_counts']===['tables'=>123,'views'=>142,'routines'=>116,'triggers'=>69], 'object counts');
    $missing = array_column($m['missing_templates'],'name'); sort($missing);
    expect($missing===['eliminarCompras','sp_buscar_productos','sp_eliminar_elemento','truncate_table'], 'four missing procedures preserved');
    expect(count($m['object_states'])===327 && !array_filter($m['object_states'],fn($o)=>$o['approved'] || $o['reviewed']), 'no object self-approved');
    [$code, $out, $err] = cli([__DIR__.'/plan.php',$root.'/compiled',hash_file('sha256',$manifestPath)]);
    expect($code===0 && json_decode($out,true,512,JSON_THROW_ON_ERROR)['status']==='BLOCKED_NOT_INSTALLABLE', 'plan remains non-executable');
    $bad = $base; $bad[4] = $root.'/missing-target';
    [$code,,$err] = cli($bad);
    expect($code===1 && str_contains($err,'Authorized target is required') && !file_exists($bad[4]), 'missing target rejected');
    $wrong = $m['target']; $wrong['database']='jds_carwash_test';
    $wrongConfig = $root.'/wrong.json'; file_put_contents($wrongConfig,json_encode($wrong,JSON_THROW_ON_ERROR));
    $bad = $base; $bad[4] = $root.'/wrong-target';
    [$code,,$err] = cli(array_merge($bad,['--target-config',$wrongConfig]));
    expect($code===1 && str_contains($err,'Target config differs') && !file_exists($bad[4]), 'functional database rejected');
    $wrong = $m['target']; $wrong['host']='remote.example';
    file_put_contents($wrongConfig,json_encode($wrong,JSON_THROW_ON_ERROR));
    [$code,,$err] = cli(array_merge($bad,['--target-config',$wrongConfig]));
    expect($code===1 && str_contains($err,'Target config differs') && !file_exists($bad[4]), 'remote target rejected');
    $tampered = $root.'/tampered.json'; file_put_contents($tampered,file_get_contents($ref).' ');
    $bad = $base; $bad[1] = $tampered; $bad[4] = $root.'/wrong-reference';
    [$code,,$err] = cli(array_merge($bad,['--target-config',$config]));
    expect($code===1 && str_contains($err,'Reference blob mismatch') && !file_exists($bad[4]), 'tampered reference rejected');
    file_put_contents($tampered,file_get_contents($supp).' ');
    $bad = $base; $bad[5] = $tampered; $bad[4] = $root.'/wrong-supplement';
    [$code,,$err] = cli(array_merge($bad,['--target-config',$config]));
    expect($code===1 && str_contains($err,'Supplement hash mismatch') && !file_exists($bad[4]), 'tampered supplement rejected');
    [$code,,$err] = cli(array_merge($base,['--target-config',$config]));
    expect($code===1 && str_contains($err,'Output must be a new directory'), 'existing output not overwritten');
    echo "BD-03 compiler CLI regression PASS (offline only).".PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL); $exitCode = 1;
} finally {
    cleanTree($root);
}
exit($exitCode);
