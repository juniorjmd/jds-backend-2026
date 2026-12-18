<?php
declare(strict_types=1);
// Local QA bootstrap only. Not the signed BD-03 release installer.
// Requires an empty UX schema, explicit local DBA confirmation and isolated runtime credentials.
if (PHP_SAPI !== 'cli') { exit(2); }
require_once __DIR__.'/qa-historical-catalog.php';
const SOURCE = 'jds_carwash_test';
const TARGET = 'jds_carwash_ux';
const HOST = '127.0.0.1';
const PORT = 3307;
const OWNER = 'jds_ux_qa_definer';
const COUNTS = ['BASE TABLE'=>123,'VIEW'=>142,'PROCEDURE'=>97,'FUNCTION'=>23,'TRIGGER'=>69];
const FALLBACK = ['PROCEDURE:eliminarCompras','PROCEDURE:sp_buscar_productos','PROCEDURE:sp_eliminar_elemento','PROCEDURE:truncate_table','PROCEDURE:getUserGenericDocuments','TRIGGER:corte_de_caja_AFTER_INSERT'];
function qaRequire(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function qi(string $name): string {
    qaRequire(preg_match('/^[A-Za-z0-9_]+$/D',$name)===1,'Invalid identifier');
    return chr(96).$name.chr(96);
}
function db(string $user, string $pass, string $schema=''): PDO {
    return new PDO('mysql:host='.HOST.';port='.PORT.';charset=utf8mb4'.($schema!==''?';dbname='.$schema:''),$user,$pass,[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]);
}
function value(PDO $db,string $sql,array $args=[]): mixed { $s=$db->prepare($sql);$s->execute($args);return $s->fetchColumn(); }
function rows(PDO $db,string $sql,array $args=[]): array { $s=$db->prepare($sql);$s->execute($args);return $s->fetchAll(); }
function inventory(PDO $db,string $schema): array {
    $result=[];
    foreach (rows($db,'SELECT TABLE_TYPE AS t,TABLE_NAME AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=?',[$schema]) as $r) $result[$r['t'].':'.$r['n']]=true;
    foreach (rows($db,'SELECT ROUTINE_TYPE AS t,ROUTINE_NAME AS n FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=?',[$schema]) as $r) $result[$r['t'].':'.$r['n']]=true;
    foreach (rows($db,"SELECT 'TRIGGER' AS t,TRIGGER_NAME AS n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=?",[$schema]) as $r) $result[$r['t'].':'.$r['n']]=true;
    ksort($result);
    return $result;
}
function countTypes(array $inventory): array { $n=array_fill_keys(array_keys(COUNTS),0);foreach ($inventory as $k=>$v){$t=explode(':',$k,2)[0];qaRequire(isset($n[$t]),'Unknown object type');++$n[$t];}return $n; }
function inspectServer(PDO $db): void {
    $r=$db->query('SELECT VERSION() AS v,@@port AS p')->fetch();
    qaRequire(preg_match('/^11\.5\.2-MariaDB(?:[-+].*)?$/D',$r['v'])===1 && (int)$r['p']===PORT,'Unexpected MariaDB server/version');
}
function input(string $message): string { fwrite(STDOUT,$message);$s=fgets(STDIN);qaRequire($s!==false,'Input canceled');return trim($s); }
function jsonFile(string $path): array {
    $raw=file_get_contents($path);qaRequire(is_string($raw),'Missing artifact: '.basename($path));
    $v=json_decode($raw,true,512,JSON_THROW_ON_ERROR);qaRequire(is_array($v),'Invalid JSON artifact');return $v;
}
function createInfo(PDO $db,string $type,string $name): array {
    $r=$db->query('SHOW CREATE '.$type.' '.qi(SOURCE).'.'.qi($name))->fetch();
    qaRequire(is_array($r),'Missing source definition: '.$type.':'.$name);
    $field=match($type){'VIEW'=>'Create View','PROCEDURE'=>'Create Procedure','FUNCTION'=>'Create Function','TRIGGER'=>'SQL Original Statement'};
    qaRequire(is_string($r[$field]??null)&&$r[$field]!=='','Unavailable source body: '.$type.':'.$name);
    return ['sql'=>$r[$field],'mode'=>$r['sql_mode']??null,'charset'=>$r['character_set_client']??null,'collation'=>$r['collation_connection']??null];
}
function ownerSql(): string { return qi(OWNER).'@'.chr(39).'localhost'.chr(39); }
function renderSql(string $sql,string $type,string $name,array $schemas,bool $fromSource): string {
    $owner=ownerSql();
    if ($fromSource) {
        $sql=preg_replace('/\A(CREATE\s+(?:ALGORITHM\s*=\s*[A-Z]+\s+)?)DEFINER\s*=\s*(?:[^\s@]+)@(?:[^\s]+)\s+/i','$1DEFINER='.$owner.' ',$sql,1,$n);
        qaRequire($n===1,'Unrecognized source definer: '.$name);
        // Only relocate explicitly quoted schema identifiers, never arbitrary literals.
        $sql=str_replace(qi(SOURCE).'.',qi(TARGET).'.',$sql);
    } else {
        qaRequire(substr_count($sql,'{{TENANT_DEFINER}}')===1,'Invalid definer marker: '.$name);
        $sql=str_replace('{{TENANT_DEFINER}}',$owner,$sql);
    }
    qaRequire(!str_contains($sql,'{{'),'Unresolved marker: '.$name);
    foreach ($schemas as $schema) {
        if (strcasecmp($schema,TARGET)===0) continue;
        $escaped=preg_quote($schema,'/');
        qaRequire(preg_match('/(?<![A-Za-z0-9_])(?:'.chr(96).$escaped.chr(96).'|'.$escaped.')\s*\./i',$sql)!==1,'Foreign schema reference: '.$type.':'.$name);
    }
    $head='/\ACREATE\s+(?:ALGORITHM\s*=\s*[A-Z]+\s+)?DEFINER\s*=\s*'.preg_quote($owner,'/').'\s+(?:SQL\s+SECURITY\s+(?:DEFINER|INVOKER)\s+)?'.$type.'\s+(?:'.preg_quote(qi(TARGET).'.','/').')?'.'(?:'.preg_quote(qi($name),'/').'|'.preg_quote($name,'/').')(?=[\s(]|$)/i';
    qaRequire(preg_match($head,$sql)===1,'Unexpected creation header: '.$type.':'.$name);
    return $sql;
}
function applyContext(PDO $db,array $object,string $defaultMode): void {
    $charset=$object['charset'];$collation=$object['collation'];
    qaRequire(in_array($charset,['utf8mb4','utf8mb3','utf8'],true)&&is_string($collation)&&preg_match('/^[A-Za-z0-9_]+$/D',$collation)===1,'Unsupported SQL creation charset/collation');
    $mode=$object['mode']??$defaultMode;
    qaRequire(is_string($mode)&&preg_match('/^[A-Z0-9_,]*$/D',$mode)===1,'Invalid SQL mode');
    $db->exec('SET NAMES '.$charset.' COLLATE '.$collation);
    $db->exec('SET SESSION sql_mode='.$db->quote($mode));
}
function runtimeGrants(PDO $runtime): void {
    $identity=(string)value($runtime,'SELECT CURRENT_USER()');
    qaRequire(preg_match('/^[A-Za-z0-9_]+@(localhost|127\.0\.0\.1)$/D',$identity)===1 && !str_starts_with(strtolower($identity),'root@'),'Runtime must be a dedicated local non-root account');
    $allowed=[];
    foreach ($runtime->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        qaRequire(!preg_match('/WITH GRANT OPTION|WITH ADMIN OPTION/i',$grant),'Runtime grant option forbidden');
        if (preg_match('/^GRANT USAGE ON \*\.\* TO /i',$grant)) continue;
        qaRequire(preg_match('/^GRANT (.+) ON '.preg_quote(qi(TARGET),'/').'\.\* TO /i',$grant,$m)===1,'Runtime grants must be scoped exclusively to UX');
        foreach (explode(',',$m[1]) as $priv) {
            $priv=strtoupper(trim($priv));
            qaRequire(in_array($priv,['SELECT','INSERT','UPDATE','DELETE','EXECUTE','SHOW VIEW','CREATE TEMPORARY TABLES'],true),'Excess runtime privilege: '.$priv);
            $allowed[$priv]=true;
        }
    }
    qaRequire(!array_diff(['SELECT','INSERT','UPDATE','DELETE','EXECUTE'],array_keys($allowed)),'Runtime lacks required UX privileges');
}
function seedCatalog(PDO $db,string $table,string $columns, string $where='',array $args=[]): array {
    $keys=explode(' ',$columns);$explicit=implode(',',array_map('qi',$keys));
    return rows($db,'SELECT '.$explicit.' FROM '.qi(SOURCE).'.'.qi($table).($where!==''?' WHERE '.$where:''),$args);
}
function insertRow(PDO $db,string $table,array $row): void {
    $stmt=$db->prepare('INSERT INTO '.qi(TARGET).'.'.qi($table).' ('.implode(',',array_map('qi',array_keys($row))).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')');
    $stmt->execute(array_values($row));
}
function addSeed(array &$seed,string $table,array $data): void { foreach($data as $r)$seed[]=[$table,$r]; }
function buildSeed(PDO $db,string $password,array $historical): array {
    $seed=[];
    $status=seedCatalog($db,'estado_registro','id estado nombre_estado',"estado IN ('A','I')");
    qaRequire(count($status)===2&&count(array_unique(array_column($status,'estado')))===2,'Missing or duplicated A/I status');
    $active=(int)array_values(array_filter($status,fn($r)=>$r['estado']==='A'))[0]['id'];
    qaRequire($active>0,'Invalid active status');
    addSeed($seed,'estado_registro',$status);
    foreach ([
        'recurso_tipo'=>'idtipoRecurso nombre_recurso',
        'recurso'=>'id tipo_recurso nombre_recurso estado img padreId display_nombre',
        'recurso_direcciones'=>'id id_recurso direccion'
    ] as $table=>$cols) {
        $data=seedCatalog($db,$table,$cols);
        if (in_array($table,['recurso_tipo','recurso'],true)) qaRequire(count($data)>0,'Empty technical catalog: '.$table);
        addSeed($seed,$table,$data);
    }
    // Keep the two catalogs and their mappings together from the same verified historical snapshot.
    foreach(['mst_per_clientes_tipos_id','tipos_de_documentos'] as $table){
        echo 'HISTORICAL QA CATALOG: '.$table.' rows='.count($historical[$table]).PHP_EOL;
        addSeed($seed,$table,$historical[$table]);
    }
    $params=$historical['parametros'];
    echo 'HISTORICAL QA PARAMETERS: '.count($params).PHP_EOL;
    foreach($params as $p)echo $p['cod_parametro'].' -> identification ID '.$p['par_id'].PHP_EOL;
    qaRequire(input('Type APPROVE QA CATALOG to authorize these historical mappings for local QA only: ')==='APPROVE QA CATALOG','Historical QA mapping not authorized');
    $idTypes=array_column(array_map(fn($r)=>$r[1],array_filter($seed,fn($r)=>$r[0]==='mst_per_clientes_tipos_id')),'id');
    $cedula=null;
    foreach ($params as $p) {
        $id=(int)($p['par_id']??0);
        qaRequire($id>0&&in_array($id,array_map('intval',$idTypes),true),'Identification mapping invalid: '.$p['cod_parametro']);
        if ($p['cod_parametro']==='ID_TIPO_ID_CEDULA') $cedula=$id;
    }
    addSeed($seed,'parametros',$params);
    $profiles=seedCatalog($db,'perfiles','id Perf_Nombre estado');
    echo "Select a QA profile from the source (permissions only; no users copied):\n";
    foreach ($profiles as $p) {
        $count=value($db,'SELECT COUNT(*) FROM '.qi(SOURCE).'.perfil_recurso WHERE id_perfil=? AND estado=?',[(int)$p['id'],(string)$active]);
        echo (int)$p['id'].' | '.str_replace(["\r","\n"],' ',(string)$p['Perf_Nombre']).' | permissions: '.$count.PHP_EOL;
    }
    $selected=input('Profile ID to authorize for the synthetic QA administrator: ');
    qaRequire(ctype_digit($selected)&&((int)$selected)>0&&in_array((int)$selected,array_map('intval',array_column($profiles,'id')),true),'Invalid profile choice');
    $chosen=array_values(array_filter($profiles,fn($p)=>(int)$p['id']===(int)$selected))[0];
    qaRequire((int)$chosen['estado']===$active,'Selected profile is not active');
    $permissions=seedCatalog($db,'perfil_recurso','id_recurso estado','id_perfil=? AND estado=?',[(int)$selected,(string)$active]);
    qaRequire(count($permissions)>0,'Selected profile has no active permissions');
    $branch=['id_suc'=>1,'nombre_suc'=>'SOFDLA QA UX','nom_database'=>TARGET,'tel1'=>'','tel2'=>'','dir'=>'QA','mail'=>'qa@example.invalid','ciudad'=>'QA','descripcion'=>sha1('JDS_SUCURSAL_PRINCIPAL'),'logo'=>'assets/img/jds_ico.png'];
    foreach (['inventario','salidas','entradas','ventas','salidasimplicito','entradasimplicito','ventasimplicito','entradastemp','salidastemp','ventastemp'] as $column) $branch[$column]='';
    $seed[]=['sucursales',$branch];
    $seed[]=['mst_per_clientes',['id'=>1,'tipoIdentificacion'=>$cedula,'numIdentificacion'=>'QA-UX-0001','nombre'=>'QA','apellido'=>'UX','estado'=>$active,'email'=>'qa@example.invalid']];
    $person=['orden'=>1,'id'=>1,'name'=>'QA UX','display_name'=>'QA UX','company_type'=>'person','is_company'=>'false','email'=>'qa@example.invalid','mobile'=>'','phone'=>'','type'=>'contact','vat'=>'QA-UX-0001','lang'=>'es_CO','street'=>'','city'=>'QA','street2'=>'','zip'=>'','function'=>'','title'=>'','nombre_pais'=>'','nombre_estado'=>'','active'=>1,'l10n_latam_identification_type_id'=>$cedula];
    $seed[]=['documentos_clientes',$person];
    $seed[]=['usuarios',['ID'=>1,'Login'=>'qa_ux_admin','estado'=>(string)$active,'usr_registro'=>1,'Fecha_Registro'=>date('Y-m-d H:i:s'),'pass'=>sha1($password),'idPersona'=>1,'Nombre1'=>'QA','Apellido1'=>'UX','change_pass'=>0]];
    $seed[]=['perfiles',['id'=>1,'Perf_Nombre'=>'QA UX','estado'=>$active]];
    $seed[]=['perfil_usuario',['id_perfil'=>1,'id_usuario'=>1]];
    foreach($permissions as $p) $seed[]=['perfil_recurso',['id_perfil'=>1,'id_recurso'=>(int)$p['id_recurso'],'estado'=>$p['estado']]];
    $seed[]=['inv_stock_init_lock',['id'=>1]];
    return $seed;
}
function showCounts(array $counts): void { foreach ($counts as $t=>$n) echo $t.': '.$n.PHP_EOL; }
function run(array $argv): void {
    qaRequire(count($argv)===4,'Usage: install-qa-local.php compiled-dir manifest-sha256 historical-dump');
    $historical=loadTechnicalCatalog($argv[3]);
    $root=dirname(__DIR__,3);
    require $root.'/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable($root)->load();
    qaRequire(($_ENV['TENANT_UX_DB_HOST']??'')===HOST && (int)($_ENV['TENANT_UX_DB_PORT']??0)===PORT && ($_ENV['TENANT_UX_DB_DATABASE']??'')===TARGET,'UX .env target mismatch');
    qaRequire(($_ENV['TENANT_FUNCIONAL_DB_DATABASE']??'')===SOURCE,'Functional .env target mismatch');
    $user=(string)($_ENV['TENANT_UX_DB_USERNAME']??'');
    qaRequire($user!=='' && $user!==($_ENV['TENANT_FUNCIONAL_DB_USERNAME']??'') && $user!==OWNER,'Runtime account must differ from functional and definer');
    $dba=getenv('JDS_QA_DBA_USER');$pass=getenv('JDS_QA_DBA_PASSWORD');if($pass===false)$pass='';$qaPass=getenv('JDS_QA_LOGIN_PASSWORD');
    qaRequire(is_string($dba)&&$dba!==''&&$dba!==$user&&$dba!==OWNER&&is_string($pass)&&is_string($qaPass)&&strlen($qaPass)>=12,'Missing DBA credentials or QA password shorter than 12 characters');
    $manifestFile=$argv[1].'/manifest.json';
    qaRequire(hash_file('sha256',$manifestFile)===$argv[2],'Manifest SHA256 mismatch');
    $m=jsonFile($manifestFile);$tables=jsonFile($argv[1].'/tables.json');$templates=jsonFile($argv[1].'/object-templates.json');
    qaRequire(($m['status']??null)==='BLOCKED_NOT_INSTALLABLE'&&$m['target']===['host'=>HOST,'database'=>TARGET,'tenant'=>'empresa-ux','port'=>PORT,'version'=>'11.5.2'],'Unexpected compiled candidate');
    qaRequire(array_map(fn($v)=>hash('sha256',$v),$tables)===$m['table_sha256']&&hash('sha256',json_encode($templates,JSON_THROW_ON_ERROR))===$m['object_metadata_sha256'],'Artifact integrity mismatch');
    qaRequire(count($tables)===123&&count($templates)===327&&array_keys($tables)===$m['table_order'],'Unexpected candidate inventory');
    $db=db($dba,$pass);inspectServer($db);
    qaRequire((int)value($db,'SELECT GET_LOCK(?,0)',['JDS-QA-UX-3307'])===1,'Another QA installation is running');
    $started=false;
    try {
        $runtime=db($user,(string)($_ENV['TENANT_UX_DB_PASSWORD']??''));inspectServer($runtime);runtimeGrants($runtime);
        $source=inventory($db,SOURCE);qaRequire(countTypes($source)===COUNTS,'Functional source inventory differs from 123/142/97/23/69');
        $expected=array_fill_keys(array_merge(array_map(fn($n)=>'BASE TABLE:'.$n,array_keys($tables)),array_keys($templates),array_filter(FALLBACK,fn($k)=>!isset($templates[$k]))),true);
        ksort($expected);qaRequire($source===$expected,'Source and compiled object names differ');
        qaRequire(inventory($db,TARGET)===[],'Target is not empty; refusing to overwrite any objects');
        qaRequire((int)value($db,'SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=?',[TARGET])===0,'Target has events');
        qaRequire((int)value($db,'SELECT COUNT(*) FROM mysql.user WHERE User=?',[OWNER])===0,'Dedicated QA definer already exists; review before retry');
        $schemas=$db->query('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA')->fetchAll(PDO::FETCH_COLUMN);
        $schema=rows($db,'SELECT DEFAULT_CHARACTER_SET_NAME AS c,DEFAULT_COLLATION_NAME AS l FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?',[SOURCE])[0]??null;
        qaRequire(is_array($schema)&&preg_match('/^[a-zA-Z0-9_]+$/D',$schema['c'])&&preg_match('/^[a-zA-Z0-9_]+$/D',$schema['l']),'Source default collation unavailable');
        foreach($tables as $name=>$sql) {
            qaRequire(preg_match('/\ACREATE TABLE\s+'.preg_quote(qi($name),'/').'\s*\(/i',$sql)===1,'Invalid table header: '.$name);
            foreach($schemas as $other) if(strcasecmp($other,TARGET)!==0) qaRequire(!str_contains($sql,qi($other).'.'),'Foreign table reference: '.$name);
        }
        $defaultMode=(string)value($db,'SELECT @@SESSION.sql_mode');
        $objects=[];
        foreach($source as $key=>$unused) {
            [$type,$name]=explode(':',$key,2);if($type==='BASE TABLE')continue;
            $info=createInfo($db,$type,$name);
            $fallback=in_array($key,FALLBACK,true);
            qaRequire($fallback||isset($templates[$key]),'Unexpected missing template: '.$key);
            $sql=$fallback?$info['sql']:$templates[$key]['template'];
            $info['sql']=renderSql($sql,$type,$name,$schemas,$fallback);
            if(!$fallback) {
                $info['mode']=$templates[$key]['creation_sql_mode']??$info['mode'];
                $info['charset']=$templates[$key]['creation_context']['character_set_client']??$info['charset'];
                $info['collation']=$templates[$key]['creation_context']['collation_connection']??$info['collation'];
            }
            qaRequire(in_array($info['charset'],['utf8mb4','utf8mb3','utf8'],true)&&is_string($info['collation'])&&preg_match('/^[A-Za-z0-9_]+$/D',$info['collation'])===1,'Unsupported creation context: '.$key);
            $objects[$type][$key]=$info;
            if($fallback)echo 'LOCAL SOURCE: '.$key.PHP_EOL;
        }
        $triggerOrder=rows($db,'SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_ORDER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? ORDER BY EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_ORDER',[SOURCE]);
        $seed=buildSeed($db,$qaPass,$historical);
        echo 'Source verified; target empty. Technical/synthetic seed rows: '.count($seed).PHP_EOL;
        showCounts(countTypes($source));
        echo 'QA bootstrap only. No production approval, no commercial rows; the signed BD-03 release remains blocked.'.PHP_EOL;
        qaRequire(input('Type INSTALL jds_carwash_ux to execute local DDL: ')==='INSTALL jds_carwash_ux','Installation canceled');
        qaRequire(inventory($db,TARGET)===[],'Target changed after confirmation');
        $started=true;
        $db->exec('CREATE DATABASE IF NOT EXISTS '.qi(TARGET).' CHARACTER SET '.$schema['c'].' COLLATE '.$schema['l']);
        $db->exec('ALTER DATABASE '.qi(TARGET).' CHARACTER SET '.$schema['c'].' COLLATE '.$schema['l']);
        $db->exec('USE '.qi(TARGET));
        $db->exec('CREATE USER '.ownerSql().' IDENTIFIED BY '.$db->quote(bin2hex(random_bytes(32))).' ACCOUNT LOCK');
        $db->exec('GRANT SELECT, INSERT, UPDATE, DELETE, EXECUTE, TRIGGER, CREATE TEMPORARY TABLES ON '.qi(TARGET).'.* TO '.ownerSql());
        // Runtime is pre-existing and never granted cross-schema or administrative rights.
        foreach($tables as $name=>$sql) {
            qaRequire(preg_match('/\ACREATE TABLE\s+'.preg_quote(qi($name),'/').'\s*\(/i',$sql)===1,'Invalid table header');
            $db->exec($sql);
        }
        echo "Tables created: 123\n";
        $db->beginTransaction();
        try { foreach($seed as [$table,$row])insertRow($db,$table,$row);$db->commit(); }
        catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        echo "Technical and synthetic seed inserted\n";
        foreach(['FUNCTION','PROCEDURE'] as $type) foreach($objects[$type] as $key=>$o){applyContext($db,$o,$defaultMode);$db->exec($o['sql']);}
        // Views may depend on other views; retry only dependency/invalid-view errors.
        $pending=$objects['VIEW'];
        do {
            $progress=false;
            foreach($pending as $key=>$o) {
                applyContext($db,$o,$defaultMode);
                try{$db->exec($o['sql']);unset($pending[$key]);$progress=true;}
                catch(PDOException $e){if(!in_array((int)($e->errorInfo[1]??0),[1146,1356],true))throw new RuntimeException('View creation failed: '.$key.' SQLSTATE '.$e->getCode());}
            }
        } while($pending&&$progress);
        qaRequire(!$pending,'Unresolved views: '.implode(', ',array_keys($pending)));
        // Install triggers last to prevent legacy side effects from technical seeds.
        foreach($triggerOrder as $tr){$o=$objects['TRIGGER']['TRIGGER:'.$tr['TRIGGER_NAME']];applyContext($db,$o,$defaultMode);$db->exec($o['sql']);}
        $actualOrder=rows($db,'SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_ORDER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=? ORDER BY EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_ORDER',[TARGET]);
        qaRequire($actualOrder===$triggerOrder,'Trigger firing order mismatch');
        $actual=inventory($db,TARGET);
        qaRequire($actual===$source,'Postflight object inventory differs');
        qaRequire((int)value($db,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'",[TARGET])===0,'Non-InnoDB table');
        $runtime=db($user,(string)($_ENV['TENANT_UX_DB_PASSWORD']??''),TARGET);runtimeGrants($runtime);
        qaRequire((string)value($runtime,'SELECT nombre_suc FROM vw_sucursales WHERE descripcion=?',[sha1('JDS_SUCURSAL_PRINCIPAL')])==='SOFDLA QA UX','Runtime branch view failed');
        $login=$runtime->prepare('CALL sp_login(?,?,?)');$token=bin2hex(random_bytes(20));
        $login->execute(['qa_ux_admin',sha1($qaPass),$token]);$result=$login->fetch();$login->closeCursor();
        qaRequire((string)($result['_result']??'')==='100','Synthetic login failed');
        qaRequire((int)value($runtime,'SELECT COUNT(*) FROM vw_perfil_recurso WHERE id_perfil=1')>0,'No runtime profile resources');
        $runtime->exec('SET autocommit=1');
        $del=$runtime->prepare('DELETE FROM '.qi(TARGET).'.'.qi('session').' WHERE '.qi('key').'=?');$del->execute([$token]);
        qaRequire((int)value($db,'SELECT COUNT(*) FROM '.qi(TARGET).'.'.qi('session'))===0,'Unexpected sessions');
        qaRequire(inventory($db,SOURCE)===$source,'Source inventory changed during execution');
        showCounts(countTypes($actual));
        echo "QA_SCHEMA_INSTALLED: synthetic SQL login and profile checks passed.\n";
        echo "Login: qa_ux_admin (password supplied by operator). HTTP/WAMP and commercial module tests remain pending; BD-03 official release remains blocked.\n";
    } catch(Throwable $e) {
        if($started)fwrite(STDERR,"RECOVERY_REQUIRED: installation stopped; preserve partial UX schema; no automatic drop or retry.\n");
        throw $e;
    } finally { value($db,'SELECT RELEASE_LOCK(?)',['JDS-QA-UX-3307']); }
}
try { run($argv); } catch(Throwable $e) {
    // SQL exceptions can contain private literals; report only the SQLSTATE.
    fwrite(STDERR,'QA installer: '.($e instanceof PDOException?'Database operation failed (SQLSTATE '.$e->getCode().', driver '.($e->errorInfo[1]??'unknown').')':$e->getMessage()).PHP_EOL);
    exit(1);
}
