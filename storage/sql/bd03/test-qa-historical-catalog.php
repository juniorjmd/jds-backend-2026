<?php
declare(strict_types=1);
require __DIR__.'/qa-historical-catalog.php';
function check(bool $pass,string $label): void {
    if(!$pass)throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
function rejected(callable $fn,string $label): void {
    try{$fn();}catch(RuntimeException $e){check(true,$label);return;}
    throw new RuntimeException('FAIL: '.$label);
}
function specimen(): string {
    $sql='';
    foreach(QA_DUMP_COLUMNS as $table=>$columns) {
        $sql.="CREATE TABLE \x60".$table."\x60 (\n  ".implode(",\n  ",array_map(fn($col)=>"\x60".$col."\x60 text",$columns))."\n) ENGINE=InnoDB;\n";
        $tuples=[];
        if($table==='mst_per_clientes_tipos_id'){
            for($i=1;$i<=14;++$i)$tuples[]="($i,'Type $i','a, b; c (d)','O''Brien','CO')";
        }elseif($table==='tipos_de_documentos'){
            for($i=1;$i<=25;++$i)$tuples[]="($i,'Doc $i',1,NULL)";
        }else{
            $tuples[]="(1,'ID_TIPO_ID_CEDULA','Technical','id',0,'',1,0,'NA','NA','NA')";
            $tuples[]="(2,'ID_TIPO_ID_NIT','Technical','id',0,'',2,0,'NA','NA','NA')";
            $tuples[]="(3,'OTHER','Excluded','id',0,'PRIVATE_SENTINEL',3,0,'NA','NA','NA')";
        }
        $sql.="INSERT INTO \x60".$table."\x60 VALUES ".implode(",\n",$tuples).";\n";
    }
    return $sql."DELIMITER ;;\nCREATE TRIGGER ignored BEFORE INSERT ON unrelated FOR EACH ROW\nBEGIN\nINSERT INTO \x60tipos_de_documentos\x60 VALUES (99,'ignored',1,NULL);\nEND;;\nDELIMITER ;\n";
}
$sql=specimen();
$r=extractTechnicalCatalog($sql);
check(array_map('count',$r)===['mst_per_clientes_tipos_id'=>14,'tipos_de_documentos'=>25,'parametros'=>2],'exact allowlist and counts');
check($r['mst_per_clientes_tipos_id'][0]['description']==='a, b; c (d)'&&$r['mst_per_clientes_tipos_id'][0]['display_name']==="O'Brien",'quoted delimiters preserved');
check($r['tipos_de_documentos'][0]['prefijoAux']===null,'SQL NULL preserved');
check(!str_contains(json_encode($r),'PRIVATE_SENTINEL'),'unrelated parameters excluded');
check(extractTechnicalCatalog(str_replace("\n","\r\n",$sql))===$r,'CRLF tuples preserved');
rejected(fn()=>extractTechnicalCatalog(str_replace("(2,'ID_TIPO_ID_NIT','Technical','id',0,'',2","(2,'ID_TIPO_ID_NIT','Technical','id',0,'',999",$sql)),'invalid identification mapping rejected');
rejected(fn()=>extractTechnicalCatalog(str_replace("(25,'Doc 25'","(24,'Doc 25'",$sql)),'duplicate key rejected');
rejected(fn()=>extractTechnicalCatalog(str_replace("(25,'Doc 25',1,NULL)","(25,NOW(),1,NULL)",$sql)),'SQL expression rejected');
rejected(fn()=>loadTechnicalCatalog(__FILE__),'unverified dump rejected');
echo "Historical technical catalog regression PASS (offline, synthetic data only).\n";
