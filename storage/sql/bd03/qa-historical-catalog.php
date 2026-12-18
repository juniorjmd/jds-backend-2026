<?php
declare(strict_types=1);
// Offline-only extraction. Never sends dump SQL to MariaDB.
const QA_DUMP_SHA = 'b95c15fcd03451c0d7c0126f01ac8e441925943ba75b5f72706fdc7865b8f210';
const QA_DUMP_COLUMNS = [
    'mst_per_clientes_tipos_id'=>['id','name','description','display_name','l10n_co_document_code'],
    'tipos_de_documentos'=>['id','nombre','estado','prefijoAux'],
    'parametros'=>['idparametros','cod_parametro','descripcion','tip_parametro','par_numerico','par_string','par_id','par_boolean','nombreTabla','columnaDescripcion','columnaId']
];
function catalogRequire(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException('Historical technical catalog: '.$message);
}
function catalogSpace(string $sql,int &$pos): void {
    $pos+=strspn($sql," \t\r\n",$pos);
}
function catalogChar(string $sql,int &$pos,string $expected): void {
    catalogSpace($sql,$pos);
    catalogRequire(($sql[$pos]??'')===$expected,'Unexpected SQL tuple separator');
    ++$pos;
}
function catalogScalar(string $sql,int &$pos): mixed {
    catalogSpace($sql,$pos);
    if (($sql[$pos]??'')==="'") {
        ++$pos;$result='';
        while ($pos<strlen($sql)) {
            $ch=$sql[$pos++];
            if ($ch==="'") {
                if (($sql[$pos]??'')==="'") {++$pos;$result.="'";continue;}
                return $result;
            }
            if ($ch==="\\") {
                catalogRequire($pos<strlen($sql),'Incomplete SQL escape');
                $ch=$sql[$pos++];
                $result.=match($ch) {'0'=>"\0",'b'=>"\x08",'n'=>"\n",'r'=>"\r",'t'=>"\t",'Z'=>"\x1a",'%','_'=>'\\'.$ch,default=>$ch};
            } else $result.=$ch;
        }
        throw new RuntimeException('Historical technical catalog: unterminated SQL literal');
    }
    catalogRequire(preg_match('/\G(?:NULL|[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?)(?=[\s,)])/i',$sql,$m,0,$pos)===1,'Unsupported SQL scalar');
    $pos+=strlen($m[0]);
    return strtoupper($m[0])==='NULL'?null:$m[0];
}
function catalogTuples(string $sql,int $pos,array $columns): array {
    $result=[];
    do {
        catalogChar($sql,$pos,'(');
        $row=[];
        foreach($columns as $i=>$column) {
            if($i>0)catalogChar($sql,$pos,',');
            $row[$column]=catalogScalar($sql,$pos);
        }
        catalogChar($sql,$pos,')');
        $result[]=$row;
        catalogSpace($sql,$pos);
        if(($sql[$pos]??'')===';')return $result;
        catalogChar($sql,$pos,',');
    } while(true);
}
function extractTechnicalCatalog(string $dump): array {
    $result=array_fill_keys(array_keys(QA_DUMP_COLUMNS),[]);
    // Only accept top-level INSERT statements, not routine bodies.
    $delimiter=';';
    $schemaColumns=[];
    $lines=preg_split('/(?<=\n)/',$dump);
    catalogRequire(is_array($lines),'Cannot split dump');
    $offset=0;
    foreach($lines as $line){
        $start=$offset;$offset+=strlen($line);
        if(preg_match('/^\s*DELIMITER\s+(\S+)/i',$line,$m)) {$delimiter=$m[1];continue;}
        if($delimiter!==';')continue;
        if(preg_match('/^\s*CREATE TABLE\s+(?:IF NOT EXISTS\s+)?(?:\x60jds_carwash\x60\.)?\x60([A-Za-z0-9_]+)\x60\s*\(/i',$line,$m)&&isset(QA_DUMP_COLUMNS[$m[1]])) {
            $table=$m[1];
            catalogRequire(!isset($schemaColumns[$table]),'Duplicate historical table definition: '.$table);
            $tail=substr($dump,$start);
            catalogRequire(preg_match('/\ACREATE TABLE[^\r\n]*\r?\n(.*?)^\s*\)\s*(?:ENGINE|DEFAULT|;)/ims',ltrim($tail),$body)===1,'Cannot read historical column order: '.$table);
            preg_match_all('/^\s*\x60([A-Za-z0-9_]+)\x60\s+/m',$body[1],$cols);
            catalogRequire(count($cols[1])>0&&count(array_unique($cols[1]))===count($cols[1]),'Invalid historical columns: '.$table);
            $schemaColumns[$table]=$cols[1];
        }
        if(!preg_match('/^\s*INSERT INTO\s+(?:\x60jds_carwash\x60\.)?\x60([A-Za-z0-9_]+)\x60\s*(?:\(([^)]*)\)\s*)?VALUES\s*/i',$line,$m)||!isset(QA_DUMP_COLUMNS[$m[1]]))continue;
        $table=$m[1];
        $columns=$schemaColumns[$table]??[];
        if(($m[2]??'')!=='') {
            $columns=[];
            foreach(explode(',',$m[2]) as $col){
                catalogRequire(preg_match('/^\s*\x60([A-Za-z0-9_]+)\x60\s*$/D',$col,$cm)===1,'Invalid explicit column');
                $columns[]=$cm[1];
            }
        }
        catalogRequire($columns&&count(array_unique($columns))===count($columns)&&!array_diff(QA_DUMP_COLUMNS[$table],$columns),'Historical/current columns differ: '.$table);
        foreach(catalogTuples($dump,$start+strlen($m[0]),$columns) as $row){
            if($table==='parametros'&&!in_array($row['cod_parametro'],['ID_TIPO_ID_CEDULA','ID_TIPO_ID_NIT'],true))continue;
            $result[$table][]=array_intersect_key($row,array_flip(QA_DUMP_COLUMNS[$table]));
        }
    }
    foreach(['mst_per_clientes_tipos_id'=>14,'tipos_de_documentos'=>25,'parametros'=>2] as $table=>$count){
        catalogRequire(count($result[$table])===$count,'Unexpected count for '.$table);
        $pk=$table==='parametros'?'idparametros':'id';
        $ids=array_column($result[$table],$pk);
        foreach($ids as $id)catalogRequire(is_string($id)&&ctype_digit($id)&&(int)$id>0,'Invalid historical key: '.$table);
        catalogRequire(count(array_unique(array_map('intval',$ids)))===$count,'Duplicate historical key: '.$table);
    }
    catalogRequire(count(array_unique(array_column($result['parametros'],'cod_parametro')))===2,'Duplicate identification parameter');
    $ids=array_map('intval',array_column($result['mst_per_clientes_tipos_id'],'id'));
    $mapped=[];
    foreach($result['parametros'] as $p){
        $id=$p['par_id'];
        catalogRequire(is_string($id)&&ctype_digit($id)&&in_array((int)$id,$ids,true),'Unresolved historical parameter: '.$p['cod_parametro']);
        $mapped[]=(int)$id;
    }
    catalogRequire(count(array_unique($mapped))===2,'Identification parameters reference the same type');
    return $result;
}
function loadTechnicalCatalog(string $path): array {
    catalogRequire(is_file($path)&&filesize($path)===4891038,'Unexpected dump size or missing file');
    $dump=file_get_contents($path);
    catalogRequire(is_string($dump)&&hash('sha256',$dump)===QA_DUMP_SHA,'Dump SHA256 mismatch');
    catalogRequire(preg_match('//u',$dump)===1,'Dump is not UTF-8; cannot safely decode');
    return extractTechnicalCatalog($dump);
}
