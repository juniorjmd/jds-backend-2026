<?php
declare(strict_types=1);
// BD-03 offline compiler. Never connects to MariaDB or executes SQL.
// Usage: php compile.php reference.json prior-reference.json inventory.json output-directory [supplement.json sha256 ...] [--target-config target.json]
if (PHP_SAPI !== 'cli') { exit(2); }
$targetConfigPath = null;
if ($argc >= 7 && $argv[$argc - 2] === '--target-config') {
    $targetConfigPath = $argv[$argc - 1];
    $argc -= 2; // Preserve the original positional supplement contract.
}
if (!in_array($argc, [5,7,9], true)) { exit(2); }
function requireCondition(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
}
// Explicit configuration selects a QA destination; it never grants installation approval.
function readCompileTarget(string $path): array {
    requireCondition(is_file($path) && is_readable($path), 'Target config unavailable');
    $raw = file_get_contents($path);
    requireCondition($raw !== false, 'Target config unavailable');
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    requireCondition(is_array($data), 'Invalid target config');
    // The existing installation policy is also a valid independent config.
    if (isset($data['target']) && is_array($data['target'])) {
        $data = $data['target'];
        if (array_key_exists('server', $data) && !array_key_exists('host', $data)) {
            $data['host'] = $data['server'];
            unset($data['server']);
        }
    }
    $keys = ['host','database','tenant','port','version'];
    requireCondition(count($data) === count($keys) && !array_diff($keys, array_keys($data)), 'Invalid target config fields');
    $target = [];
    foreach ($keys as $key) { $target[$key] = $data[$key]; }
    return $target;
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
                $objects[$type.':'.$name] = ['template'=>$body,'source'=>'pinned-critical-reference','creation_sql_mode'=>null,'object_dependencies'=>[],'state'=>'compiled','context_complete'=>false];
            }
        }
    }
    $supplementSeen = [];
    for ($arg=5; $arg<$argc; $arg+=2) {
        $raw = file_get_contents($argv[$arg]);
        requireCondition($raw !== false && preg_match('/^[a-f0-9]{64}$/D', $argv[$arg+1]) && hash('sha256',$raw) === $argv[$arg+1], 'Supplement hash mismatch');
        $supplement = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $qaPackage = ($supplement['contract_version'] ?? null) === 2 && $argv[$arg+1] === '9505404b576726bc8432214bedf79372733943f29854f6f567f071af15c898dc';
        requireCondition($qaPackage || ($supplement['version'] === 2 && $supplement['base_reference_sha256'] === '0d00b4475ea7300e800d08a87e2c413acc6d1964cdc5e14e30fdbb0427c6dd3c'), 'Supplement version mismatch');
        foreach ($supplement['objects'] as $o) {
            $key = $o['type'].':'.$o['name'];
            requireCondition(isset($expectedObjects[$key]) && !isset($supplementSeen[$key]), 'Unknown or duplicate object');
            $supplementSeen[$key] = true;
            $body = $o['definition_template'];
            requireCondition(!isset($objects[$key]) || $objects[$key]['template'] === $body || ($qaPackage && $o['source_equivalence'] === 'token_equivalent_after_definer_redaction'),'Pinned routine body differs');
            requireCondition(hash('sha256',$body) === $o['sha256'], 'Object hash mismatch');
            requireCondition(preg_match('/^[a-f0-9]{40}$/D',$o['source_blob']) === 1 && is_string($o['review_reference']) && trim($o['review_reference']) !== '', 'Missing provenance');
            $type = $o['type'];
            $header = '/^CREATE\s+(?:ALGORITHM\s*=\s*(?:UNDEFINED|MERGE|TEMPTABLE)\s+)?DEFINER\s*=\s*\{\{TENANT_DEFINER\}\}\s+(?:SQL\s+SECURITY\s+(DEFINER|INVOKER)\s+)?'.preg_quote($type,'/').'\s+`?'.preg_quote($o['name'],'/').'`?(?=\s|\()/i';
            requireCondition(substr_count($body,'{{TENANT_DEFINER}}') === 1 && preg_match($header,$body,$headerMatch) === 1, 'Unexpected object header');
            $securityMismatch = $o['security_mode'] !== $expectedObjects[$key]['security_mode'];
            requireCondition(!$securityMismatch || ($qaPackage && $key === 'PROCEDURE:sp_inserta_tabla_auditoria' && $o['security_mode']==='INVOKER'), 'Security mode mismatch');
            // Routine characteristics are inspected only before the body; ambiguous syntax is rejected.
            $effective = 'DEFINER';
            if ($type === 'VIEW') { $effective = strtoupper($headerMatch[1] ?? 'DEFINER'); }
            elseif ($type !== 'TRIGGER') {
                $prefix = preg_split('/\b(?:BEGIN|RETURN\s+|SELECT\s+|INSERT\s+|UPDATE\s+|DELETE\s+|CALL\s+|SET\s+)\b/i',$body,2)[0];
                preg_match_all('/\bSQL\s+SECURITY\s+(DEFINER|INVOKER)\b/i',$prefix,$modes);
                requireCondition(count($modes[1]) <= 1,'Ambiguous routine security');
                $effective = strtoupper($modes[1][0] ?? 'DEFINER');
            }
            requireCondition($effective === $o['security_mode'],'Effective security mismatch');
            requireCondition(array_key_exists('creation_sql_mode',$o) && ($o['creation_sql_mode'] === null || (is_string($o['creation_sql_mode']) && preg_match('/^(?:[A-Z][A-Z0-9_]*(?:,[A-Z][A-Z0-9_]*)*)?$/D',$o['creation_sql_mode']) === 1)),'Invalid creation SQL mode');
            requireCondition(in_array($o['provenance_kind'],['qa_sanitized','historical_equivalent'],true),'Invalid provenance kind');
            requireCondition(is_array($o['creation_context']) && array_key_exists('database_collation',$o['creation_context']) && isset($o['creation_context']['character_set_client'],$o['creation_context']['collation_connection']), 'Missing creation context');
            foreach (['character_set_client','collation_connection','database_collation'] as $field) {
                requireCondition(($o['creation_context'][$field] === null || (is_string($o['creation_context'][$field]) && preg_match('/^[a-zA-Z0-9_]+$/D',$o['creation_context'][$field])===1)),'Invalid creation context');
            }
            requireCondition(is_array($o['table_dependencies']) && !array_diff($o['table_dependencies'],array_keys($ordered)), 'Unknown table dependency');
            requireCondition(is_array($o['object_dependencies']) && !array_diff($o['object_dependencies'],array_keys($expectedObjects)), 'Unknown object dependency');
            requireCondition(is_array($o['security_review']) && isset($o['security_review']['dynamic_sql'],$o['security_review']['qualified_schema_references'],$o['security_review']['identity_functions'],$o['security_review']['required_privileges']), 'Missing security review');
            $sr = $o['security_review'];
            requireCondition(is_bool($sr['dynamic_sql']), 'Invalid dynamic SQL flag');
            foreach (['qualified_schema_references','identity_functions','required_privileges'] as $field) {
                requireCondition(is_array($sr[$field]) && array_is_list($sr[$field]) && count(array_filter($sr[$field],'is_string'))===count($sr[$field]),'Invalid security list');
            }
            if ($qaPackage) {
                requireCondition(is_bool($sr['effective_grants_verified']) && is_string($sr['manual_review_status']), 'Invalid review metadata');
                requireCondition(is_array($o['source_locator']) && is_array($o['dependency_analysis']) && is_bool($o['dependency_analysis']['complete']), 'Missing source or dependency evidence');
                $loc = $o['source_locator'];
                requireCondition(($loc['source_blob_sha1'] ?? null)===$o['source_blob'] || (in_array($o['source_blob'],['2a27fb4b49f0dad91e243b04de4893e1cf7509f1','b2a12eacaad7af49ad54eb76638584fff4521149'],true) && isset($loc['reference'])), 'Unmatched source locator');
            }
            $objects[$key] = ['template'=>$body,'source'=>$o['source_blob'],'review_reference'=>$o['review_reference'],'object_dependencies'=>$o['object_dependencies'],'table_dependencies'=>$o['table_dependencies'],'security_mode'=>$effective,'creation_sql_mode'=>$o['creation_sql_mode'],'creation_context'=>$o['creation_context'],'provenance_kind'=>$o['provenance_kind'],'security_review'=>$o['security_review'],'state'=>'compiled','context_complete'=>$o['creation_sql_mode']!==null && !in_array(null,$o['creation_context'],true),'creation_context_status'=>$o['creation_context_status']??null,'approved_installation_context'=>null,'source_locator'=>$o['source_locator']??null,'dependency_analysis'=>$o['dependency_analysis']??null,'security_mismatch'=>$securityMismatch];
        }
    }
    if ($argc === 9) {
        requireCondition($argv[6]==='9505404b576726bc8432214bedf79372733943f29854f6f567f071af15c898dc' && $argv[8]==='8eed86f92048e1aa8d3f36bd357a11977470e514b0312c399f4b9260a5d4ba0b' && count($objects)===327,'Unexpected consolidated package');
    }
    $unresolvedMarkers=[];
    foreach ($objects as $key=>$object) {
        preg_match_all('/\{\{([A-Z_][A-Z0-9_]*)\}\}/',$object['template'],$markers);
        $unresolvedMarkers[$key]=array_values(array_unique($markers[1]));
    }
    // Confirmed corrections from COP-ORQ-ME-009-005; preserve source bodies.
    foreach (['PROCEDURE:sp_crear_editar_perfil'=>'perfiles','PROCEDURE:sp_generar_movimientos_cuenta_inventario_compra'=>'documento_iva_retenciones'] as $key=>$table) {
        if (isset($objects[$key])) {
            requireCondition(isset($ordered[$table]),'Confirmed dependency absent');
            $objects[$key]['table_dependencies']=array_values(array_unique(array_merge($objects[$key]['table_dependencies'],[$table])));
            $objects[$key]['dependency_correction_reference']='COP-ORQ-ME-009-005';
        }
    }
    foreach (['FUNCTION:GetChildren','FUNCTION:get_recurso_hijos'] as $key) {
        if (isset($objects[$key])) {
            $objects[$key]['object_dependencies']=array_values(array_unique(array_merge($objects[$key]['object_dependencies'],[$key])));
            $objects[$key]['recursive_function_blocked']=true;
        }
    }
    // Closure over declared dependencies, including the known trigger edges.
    $required = ['FUNCTION:getIdContadorByName','PROCEDURE:sp_aplicar_compra_idempotente','PROCEDURE:sp_generar_abonos_cartera','PROCEDURE:sp_generar_abonos_credito','PROCEDURE:sp_generar_movimientos_cuenta_inventario','PROCEDURE:sp_generar_movimientos_cuenta_pagos','PROCEDURE:sp_generar_movimientos_devolucion','PROCEDURE:sp_generar_movimientos_nota_debito'];
    if (isset($objects['TRIGGER:documentos_AFTER_UPDATE'])) {
        requireCondition(!array_diff($required,$objects['TRIGGER:documentos_AFTER_UPDATE']['object_dependencies']),'Missing known trigger dependency');
    }
    $closure = [];
    foreach ($objects as $key => $object) {
        $seen = []; $missing = []; $incomplete = []; $stack = [$key];
        while ($stack) {
            $node = array_pop($stack);
            if (isset($seen[$node])) { continue; }
            $seen[$node] = true;
            if (!isset($objects[$node])) { $missing[] = $node; continue; }
            if (!$objects[$node]['context_complete']) { $incomplete[] = $node; }
            foreach ($objects[$node]['object_dependencies'] as $dep) { $stack[] = $dep; }
        }
        $closure[$key] = ['missing'=>$missing,'incomplete_context'=>$incomplete,'declared_closure_complete'=>!$missing && !$incomplete];
    }
    $order = [];
    do {
        $progress = false;
        foreach ($objects as $key=>$object) {
            if (!in_array($key,$order,true) && $closure[$key]['declared_closure_complete'] && !array_diff($object['object_dependencies'],$order)) {
                $order[]=$key; $progress=true;
            }
        }
    } while ($progress);
    $target = $inventory['target'] ?? $ref['target'] ?? null;
    if ($targetConfigPath !== null) {
        $configured = readCompileTarget($targetConfigPath);
        $policyTarget = readCompileTarget(__DIR__.'/installation-policy.json');
        requireCondition($configured === $policyTarget, 'Target config differs from authorized QA policy');
        foreach ([$inventory['target'] ?? null, $ref['target'] ?? null] as $embedded) {
            if ($embedded === null) { continue; }
            requireCondition(is_array($embedded) && count($embedded) === count($configured), 'Conflicting embedded target');
            foreach ($configured as $key => $value) {
                requireCondition(array_key_exists($key, $embedded) && $embedded[$key] === $value, 'Conflicting embedded target');
            }
        }
        $target = $configured;
    }
    requireCondition(is_array($target) && isset($target['host'],$target['database'],$target['tenant'],$target['port'],$target['version']), 'Authorized target is required');
    requireCondition(is_string($target['host']) && in_array($target['host'], ['localhost','127.0.0.1'], true), 'Unauthorized target host');
    requireCondition(is_string($target['database']) && preg_match('/^[A-Za-z0-9_]+$/D', $target['database']) === 1, 'Invalid target database');
    requireCondition(is_string($target['tenant']) && preg_match('/^[A-Za-z0-9_-]+$/D', $target['tenant']) === 1, 'Invalid target tenant');
    requireCondition(is_int($target['port']) && $target['port'] >= 1 && $target['port'] <= 65535, 'Invalid target port');
    requireCondition($target['version'] === '11.5.2', 'Unauthorized MariaDB version');
    $manifest = [
        'status' => 'BLOCKED_NOT_INSTALLABLE',
        'base' => 'ca6d622b1a7363e5497810ccbda120b099e13307',
        'target' => ['host'=>$target['host'],'database'=>$target['database'],'tenant'=>$target['tenant'],'port'=>$target['port'],'version'=>$target['version']],
        'expected_counts' => [
            'tables' => count($ordered),
            'views' => count(array_filter(array_keys($objects), fn($key) => str_starts_with($key, 'VIEW:'))),
            'routines' => count(array_filter(array_keys($objects), fn($key) => str_starts_with($key, 'PROCEDURE:') || str_starts_with($key, 'FUNCTION:'))),
            'triggers' => count(array_filter(array_keys($objects), fn($key) => str_starts_with($key, 'TRIGGER:'))),
        ],
        'table_order' => array_keys($ordered),
        'table_sha256' => array_map(fn($s)=>hash('sha256',$s), $ordered),
        'routine_sha256' => array_map(fn($s)=>hash('sha256',$s), $routines),
        'pending_objects' => $ref['object_review'],
        'unresolved_markers' => $unresolvedMarkers,
        'package_sha256' => $argc===9?[$argv[6],$argv[8]]:($argc===7?[$argv[6]]:[]),
        'missing_templates' => array_values(array_filter($ref['object_review'], fn($o)=>!isset($objects[$o['type'].':'.$o['name']]))),
        'declared_dependency_closure' => $closure,
        'candidate_creation_order' => $order,
        'object_states' => array_map(fn($o)=>['received'=>true,'compiled'=>true,'reviewed'=>false,'approved'=>false],$objects),
        'object_metadata_sha256' => hash('sha256',json_encode($objects,JSON_THROW_ON_ERROR)),
        'object_sha256' => array_map(fn($o)=>hash('sha256',$o['template']),$objects),
        'blockers' => ['remaining_object_bodies_and_semantic_review','definer_effective_privileges','identification_catalog_and_parameters','approved_admin_profile_and_seed','installation_approval'],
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
