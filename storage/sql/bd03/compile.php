<?php
declare(strict_types=1);
// BD-03 offline compiler. Never connects to MariaDB or executes SQL.
// Usage: php compile.php reference.json prior-reference.json inventory.json output-directory
if (PHP_SAPI !== 'cli' || !in_array($argc, [5,7], true)) { exit(2); }
function requireCondition(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
}
function loadReference(string $path, string $gitBlob, ?string $sha256 = null): array {
    $raw = file_get_contents($path);
    requireCondition($raw !== false, 'Reference unavailable');
    requireCondition(sha1('blob '.strlen($raw)."\0".$raw) === $gitBlob, 'Reference blob mismatch');
    requireCondition($sha256 === null || hash('sha256', $raw) === $sha256, 'Reference SHA256 mismatch');
    return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
}
try {
    $ref = loadReference($argv[1], 'ef9dbac292e4bf06ddf63632311b9918470c5df1', '0d00b4475ea7300e800d08a87e2c413acc6d1964cdc5e14e30fdbb0427c6dd3c');
    $prior = loadReference($argv[2], '992a9f53a0c8f9082a2638a6345e92e8540319c2');
    $inventory = loadReference($argv[3], 'fcd3f00a425bca19e4ae86534b417f9792f5e4c7');
    $tables = [];
    foreach ($ref['tables'] as $t) { $tables[$t['name']] = $t['create_table_reference']; }
    foreach ($prior['tables'] as $t) {
        if (in_array($t['name'], ['session','usuarios','sucursales'], true)) {
            requireCondition(!isset($tables[$t['name']]), 'Duplicate table');
            $tables[$t['name']] = $t['create_table'];
        }
    }
    requireCondition(count($tables) === 123, 'Table count mismatch');
    $expected = array_column(array_filter($inventory['objects'], fn($o) => $o['TABLE_TYPE'] === 'BASE TABLE'), 'TABLE_NAME');
    requireCondition(!array_diff($expected, array_keys($tables)) && !array_diff(array_keys($tables), $expected), 'Table inventory mismatch');
    $ordered = [];
    while ($tables) {
        $progress = false;
        foreach ($tables as $name => $ddl) {
            requireCondition((bool)preg_match('/^CREATE TABLE `'.preg_quote($name, '/').'`\s*\(/i', $ddl), 'Unexpected table declaration');
            preg_match_all('/REFERENCES\s+`([^`]+)`/i', $ddl, $matches);
            if (array_diff($matches[1], array_keys($ordered), [$name])) { continue; }
            $ordered[$name] = rtrim(trim($ddl), ';').';';
            unset($tables[$name]);
            $progress = true;
        }
        requireCondition($progress, 'Unresolved foreign key dependency');
    }
    $routines = [];
    foreach ($ref['reviewed_routines'] as $r) {
        $body = $r['definition_template'];
        requireCondition(hash('sha256', $body) === $r['definition_template_sha256'], 'Routine hash mismatch');
        requireCondition(substr_count($body, '{{TENANT_DEFINER}}') === 1, 'Invalid definer placeholder');
        requireCondition(!array_diff(array_merge($r['direct_tables_read'], $r['direct_tables_written']), array_keys($ordered)), 'Missing routine table');
        $routines[$r['name']] = $body;
    }
    requireCondition(count($routines) === 3, 'Critical routine count mismatch');
    // Optional reviewed supplement, pinned by an independently supplied SHA256.
    $objects = [];
    $expectedObjects = [];
    foreach ($ref['object_review'] as $o) {
        $expectedObjects[$o['type'].':'.$o['name']] = $o;
    }
    foreach ($routines as $name => $body) {
        foreach (['FUNCTION','PROCEDURE'] as $type) {
            if (isset($expectedObjects[$type.':'.$name])) {
                $objects[$type.':'.$name] = ['template'=>$body,'source'=>'pinned-critical-reference'];
            }
        }
    }
    if ($argc === 7) {
        $raw = file_get_contents($argv[5]);
        requireCondition($raw !== false && preg_match('/^[a-f0-9]{64}$/D', $argv[6]) && hash('sha256',$raw) === $argv[6], 'Supplement hash mismatch');
        $supplement = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        requireCondition($supplement['version'] === 1 && $supplement['base_reference_sha256'] === '0d00b4475ea7300e800d08a87e2c413acc6d1964cdc5e14e30fdbb0427c6dd3c', 'Supplement version mismatch');
        foreach ($supplement['objects'] as $o) {
            $key = $o['type'].':'.$o['name'];
            requireCondition(isset($expectedObjects[$key]) && !isset($objects[$key]), 'Unknown or duplicate object');
            $body = $o['definition_template'];
            requireCondition(hash('sha256',$body) === $o['sha256'], 'Object hash mismatch');
            requireCondition(preg_match('/^[a-f0-9]{40}$/D',$o['source_blob']) === 1 && is_string($o['review_reference']) && trim($o['review_reference']) !== '', 'Missing provenance');
            requireCondition(substr_count($body,'{{TENANT_DEFINER}}') === 1 && preg_match('/^CREATE\s+DEFINER\s*=\s*\{\{TENANT_DEFINER\}\}\s+(?:SQL\s+SECURITY\s+(?:DEFINER|INVOKER)\s+)?'.preg_quote($o['type'],'/').'\s+`?'.preg_quote($o['name'],'/').'`?(?=\s|\()/i',$body) === 1, 'Unexpected object header');
            requireCondition($o['security_mode'] === $expectedObjects[$key]['security_mode'], 'Security mode mismatch');
            requireCondition(!array_diff($o['table_dependencies'],array_keys($ordered)), 'Unknown table dependency');
            requireCondition(!array_diff($o['object_dependencies'],array_keys($expectedObjects)), 'Unknown object dependency');
            $objects[$key] = ['template'=>$body,'source'=>$o['source_blob'],'review_reference'=>$o['review_reference'],'object_dependencies'=>$o['object_dependencies'],'security_mode'=>$o['security_mode']];
        }
    }
    $manifest = [
        'status' => 'BLOCKED_NOT_INSTALLABLE',
        'base' => 'ca6d622b1a7363e5497810ccbda120b099e13307',
        'target' => ['database'=>'jds_carwash_ux','tenant'=>'empresa-ux','port'=>3307],
        'table_order' => array_keys($ordered),
        'table_sha256' => array_map(fn($s)=>hash('sha256',$s), $ordered),
        'routine_sha256' => array_map(fn($s)=>hash('sha256',$s), $routines),
        'pending_objects' => array_values(array_filter($ref['object_review'], fn($o)=>!isset($objects[$o['type'].':'.$o['name']]))),
        'object_sha256' => array_map(fn($o)=>hash('sha256',$o['template']),$objects),
        'blockers' => ['remaining_object_bodies_and_equivalence','definer_effective_privileges','identification_catalog_and_parameters','approved_admin_profile_and_seed','installation_approval'],
    ];
    requireCondition(!file_exists($argv[4]), 'Output must be a new directory');
    requireCondition(mkdir($argv[4], 0700), 'Cannot create output directory');
    $files = [
        'tables.json' => $ordered,
        'object-templates.json' => $objects,
        'routine-templates.json' => $routines,
        'catalog-reference.json' => ['technical'=>$ref['catalogs'],'resources'=>$inventory['permission_catalog']],
        'manifest.json' => $manifest,
    ];
    foreach ($files as $name => $data) {
        $json = json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
        requireCondition(file_put_contents($argv[4].DIRECTORY_SEPARATOR.$name, $json, LOCK_EX) === strlen($json), 'Output write failed');
    }
    fwrite(STDOUT, "123 tables and reviewed object templates compiled; installation BLOCKED.\n");
} catch (Throwable $e) {
    fwrite(STDERR, "BD-03: ".$e->getMessage()."\n");
    exit(1);
}
