param(
    [Parameter(Mandatory)][string]$Artifact,
    [Parameter(Mandatory)][string]$Supplement,
    [Parameter(Mandatory)][string]$AuthReference,
    [Parameter(Mandatory)][string]$MariaDbBin,
    [Parameter(Mandatory)][string]$DataDirectory,
    [Parameter(Mandatory)][string]$Php,
    [Parameter(Mandatory)][string]$PhpIni,
    [switch]$FullRegression,
    [switch]$PurchaseContention
)
$ErrorActionPreference='Stop'
$OutputEncoding=[Text.UTF8Encoding]::new($false)
$dbbin=(Resolve-Path -LiteralPath $MariaDbBin).Path
$data=(Resolve-Path -LiteralPath $DataDirectory).Path
$backend=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$artifact=(Resolve-Path -LiteralPath $Artifact).Path
if((Split-Path -Leaf $data) -ne 'orq4-mariadb-offline'){
    throw 'Use a dedicated initialized datadir named orq4-mariadb-offline'
}
$principal = "'codex_credit_definer'@'localhost'"
$runtime = "'codex_credit_runtime'@'localhost'"
$identity = "'codex_credit_definer@localhost'"
$mode = "'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'"
$db='jds_credit_debit_offline'
$client=@('--no-defaults','--protocol=PIPE','--socket=JdsOrq4CreditOffline','-u','root','-N','--batch','--default-character-set=utf8mb4')
$server=Start-Process "$dbbin/mariadbd.exe" -ArgumentList '--no-defaults',"--datadir=`"$data`"",'--skip-networking','--enable-named-pipe','--socket=JdsOrq4CreditOffline',"--log-error=`"$data/mariadb.err`"" -WindowStyle Hidden -PassThru
function Sql([string]$text,[string]$schema=$db) {
  $text | & "$dbbin/mariadb.exe" @client $schema
  if($LASTEXITCODE -ne 0){throw "SQL failed ($LASTEXITCODE)"}
}
try {
 for($attempt=0;$attempt -lt 40;$attempt++){
     $id=& "$dbbin/mariadb.exe" @client -e 'SELECT @@datadir,@@skip_networking,VERSION()' 2>$null
     if($LASTEXITCODE -eq 0 -or $server.HasExited){break}
     Start-Sleep -Milliseconds 250
 }
 if($LASTEXITCODE -ne 0 -or $id -notmatch 'orq4-mariadb-offline.*\s1\s11\.5\.2'){throw 'Unexpected target'}
  & "$dbbin/mariadb.exe" @client -e "DROP USER IF EXISTS $principal, $runtime; DROP DATABASE IF EXISTS $db; CREATE DATABASE $db COLLATE utf8mb4_unicode_ci; SET GLOBAL automatic_sp_privileges=0"
  if($LASTEXITCODE -ne 0){throw 'Fixture database creation failed'}
  if((Get-FileHash -LiteralPath $artifact).Hash -ne '9FF6BC7543E0335EF0B83D3155597892E9AEBA9C1C254FD70332285C89BF8FE7'){throw 'Unexpected artifact'}
  if((Get-FileHash -LiteralPath $Supplement).Hash -ne '32A2FBF4481339E8235C078154C6D3F25572A135BC41D72E5AA3B87E42712A7D'){throw 'Unexpected supplement'}
  $objects=(Get-Content $artifact -Raw|ConvertFrom-Json -AsHashtable).objects
  $additional=(Get-Content -LiteralPath $Supplement -Raw|ConvertFrom-Json -AsHashtable).objects
  foreach($key in $additional.Keys){if($objects.Contains($key)){throw "Duplicate $key"}; $objects[$key]=$additional[$key]}
  if($objects.Count -ne 125){throw 'Expected 125 SEG definitions'}
  Sql "CREATE USER IF NOT EXISTS $principal; CREATE USER IF NOT EXISTS $runtime;
       GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER, EXECUTE, CREATE TEMPORARY TABLES ON $db.* TO $principal;"
  $defs=@{}
  foreach($k in $objects.Keys){
   $o=$objects[$k]; $c=$o.context
   $d=$o.definition.Replace('{{DEFINER_QA_1}}',$principal).Replace('{{ID_PERSONA_GENERICA}}','1')
   if($d.Contains('{{')){throw "Unrendered token $k"}
   $mode=$c.sql_mode ?? ''
   $charset=$c.character_set_client ?? 'utf8mb4'
   $collation=$c.collation_connection ?? 'utf8mb4_unicode_ci'
   $defs[$k]="SET SESSION sql_mode='$mode'; SET NAMES $charset COLLATE $collation;`nDELIMITER //`n$d//`nDELIMITER ;`n"
  }
  Sql ("SET FOREIGN_KEY_CHECKS=0;`n"+(($objects.Keys|Where-Object {$_ -match '^(TABLE|FUNCTION|PROCEDURE):'}|ForEach-Object {$defs[$_]}) -join "`n"))
  $pending=@($objects.Keys|Where-Object {$_ -like 'VIEW:*'})
  while($pending.Count){
   $ready=@($pending|Where-Object { $ddl=$objects[$_].definition; -not ($pending|Where-Object { $name=$_.Substring(5); $ddl -match "(?i)(?:from|join)\s+``$([regex]::Escape($name))``" })})
   if(!$ready.Count){throw "Unresolved view dependencies $pending"}
   foreach($key in $ready){try{Sql $defs[$key]}catch{throw "View failed: $key"}}
   $pending=@($pending|Where-Object {$_ -notin $ready})
  }
  $triggers=$objects.Keys|Where-Object {$_ -like 'TRIGGER:*'}|Sort-Object @{Expression={$objects[$_].trigger.table}},@{Expression={$objects[$_].trigger.event}},@{Expression={$objects[$_].trigger.timing}},@{Expression={[int]$objects[$_].trigger.action_order}}
  Sql (($triggers|ForEach-Object {$defs[$_]}) -join "`n")
  Write-Output "Loaded $($objects.Count) real SEG-005 and SEG-006 definitions"
  $mode = "'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'"
  Sql ((Get-Content (Join-Path $PSScriptRoot 'PurchaseCreditQADistributorBaseline.sql') -Raw).Replace('{{DEFINER_QA_1}}',$principal))
  # Previously published definitions for the authorization and purchase projections outside SEG-005/006.
  if((Get-FileHash -LiteralPath $AuthReference).Hash -ne 'C38581C4884C08E6D1EB4159F3F972638245300FE578A583804ECF921350FF68'){
      throw 'Unexpected authorization reference'
  }
  $auth = Get-Content -LiteralPath $AuthReference -Raw | ConvertFrom-Json -AsHashtable
  $tables = @($auth.tables | Where-Object {$_.name -in @('rel_usuario_bodegas','rel_usuario_cajas')})
  if($tables.Count -ne 2){throw 'Missing authorization tables in reference'}
  foreach($table in $tables){Sql ($table.create_table + ';')}
  $viewSource = Get-Content "$backend/storage/sql/2026-12-03_restaurar_vistas_jds_carwash.sql" -Raw
  foreach($view in @('vw_cajas','vw_obj_documentos_compra')){
      $ddl = [regex]::Match($viewSource,"(?ms)^CREATE OR REPLACE ALGORITHM = UNDEFINED SQL SECURITY DEFINER VIEW ``$view`` AS\r?\n[^\r\n]+;")
      if(!$ddl.Success){throw "Missing reference definition for $view"}
      Sql ($ddl.Value.Replace(' SQL SECURITY', " DEFINER=$principal SQL SECURITY"))
  }
  Sql "GRANT EXECUTE ON PROCEDURE $db.distribuir_abono_en_cuotas_credito TO $runtime;"
  Sql "GRANT SELECT ON $db.rel_usuario_bodegas TO $runtime;
       GRANT SELECT ON $db.rel_usuario_cajas TO $runtime;
       GRANT SELECT ON $db.vw_cajas TO $runtime;
       GRANT SELECT ON $db.vw_documentos TO $runtime;
       GRANT SELECT ON $db.vw_obj_documentos TO $runtime;
       GRANT SELECT ON $db.vw_obj_documentos_compra TO $runtime;
       GRANT SELECT ON $db.establecimiento TO $runtime;
       GRANT SELECT ON $db.inv_bodegas TO $runtime;
       GRANT SELECT ON $db.inv_mst_producto TO $runtime;
       GRANT SELECT ON $db.inv_mst_producto_existencias TO $runtime;
       GRANT SELECT ON $db.cnt_operaciones TO $runtime;
       GRANT SELECT ON $db.cnt_transacciones TO $runtime;
       GRANT SELECT ON $db.documentos_compra_aplicaciones TO $runtime;
       GRANT SELECT, INSERT ON $db.mst_mov_credito_abonos TO $runtime;
       GRANT SELECT ON $db.mst_mov_credito TO $runtime;
       GRANT UPDATE (valorInicial,edicionCompra,abonoInicial,idTercero,cuotas,plazos,fecha_inicio) ON $db.mst_mov_credito TO $runtime;
       GRANT SELECT ON $db.mst_mov_credito_cuotas TO $runtime;
       GRANT SELECT, INSERT, UPDATE ON $db.documentos TO $runtime;
       GRANT SELECT, INSERT ON $db.documentos_listado_productos TO $runtime;
       GRANT SELECT, INSERT, DELETE ON $db.documentos_pagos TO $runtime;
       GRANT EXECUTE ON FUNCTION $db.getIdContadorByName TO $runtime;
       GRANT EXECUTE ON PROCEDURE $db.crearNuevoDocumentoNotaDebito TO $runtime;
       GRANT EXECUTE ON PROCEDURE $db.sp_devolver_producto_nota_debito TO $runtime;
       GRANT EXECUTE ON PROCEDURE $db.crearNuevoDocumentoAbonoCxP TO $runtime;"
  $names = @(
      'TRIGGER:documentos_AFTER_UPDATE', 'PROCEDURE:sp_devolver_producto_nota_debito',
      'VIEW:vw_documentos_pagos', 'VIEW:vw_obj_documentos_pagos', 'PROCEDURE:crearNuevoDocumentoAbonoCxP',
      'TRIGGER:documentos_listado_productos_AFTER_INSERT', 'PROCEDURE:sp_generar_movimientos_nota_debito',
      'TRIGGER:documentos_BEFORE_INSERT', 'TRIGGER:documentos_BEFORE_UPDATE'
  )
  $newTriggers = @(
      'mst_mov_credito_abonos_after_insert_registro',
      'mst_mov_credito_abonos_before_insert_registro',
      'mst_mov_credito_before_insert_estado'
  )
  $purchaseWriter = 'PROCEDURE:sp_generar_movimientos_cuenta_inventario_compra'
  $purchaseApplication = 'PROCEDURE:sp_aplicar_compra_idempotente'
  $internalPurchase = 'PROCEDURE:sp_registrar_compra_bloqueada'
  $replaced = @('PROCEDURE:distribuir_abono_en_cuotas_credito') + $names + @($purchaseWriter, $purchaseApplication)
  function Query([string]$statement) {
      $rows = & "$dbbin/mariadb.exe" @client $db -e $statement
      if($LASTEXITCODE -ne 0){throw "Catalog query failed ($LASTEXITCODE)"}
      return $rows
  }
  function ObjectHash([string]$key) {
      $kind,$name = $key -split ':',2
      switch($kind) {
          'TRIGGER' { return Query "SELECT SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='$name'" }
          'PROCEDURE' { return Query "SELECT SHA2(ROUTINE_DEFINITION,256) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='$name'" }
          'VIEW' { return Query "SELECT SHA2(VIEW_DEFINITION,256) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$name'" }
      }
  }
  function ShowDefinition([string]$key) {
      $kind,$name = $key -split ':',2
      [xml]$xml = (& "$dbbin/mariadb.exe" @client --xml $db -e "SHOW CREATE $kind $name") -join "`n"
      if($LASTEXITCODE -ne 0){throw "SHOW CREATE failed for $key"}
      $fields = @{}
      foreach($field in $xml.resultset.row.field){$fields[$field.GetAttribute('name')] = $field.InnerText}
      return $fields
  }
  function BackupDefinition([string]$key) {
      $kind,$name = $key -split ':',2
      $fields = ShowDefinition $key
      $definition = if($kind -eq 'TRIGGER'){$fields['SQL Original Statement']}else{$fields["Create $($kind.Substring(0,1))$($kind.Substring(1).ToLowerInvariant())"]}
      if(!$definition){throw "No SHOW CREATE for $key"}
      $restore = $definition -replace '^CREATE ', 'CREATE OR REPLACE '
      if($kind -eq 'TRIGGER'){
          $next = Query "SELECT nxt.TRIGGER_NAME FROM information_schema.TRIGGERS actual
              JOIN information_schema.TRIGGERS nxt ON nxt.TRIGGER_SCHEMA=actual.TRIGGER_SCHEMA
                AND nxt.EVENT_OBJECT_TABLE=actual.EVENT_OBJECT_TABLE AND nxt.EVENT_MANIPULATION=actual.EVENT_MANIPULATION
                AND nxt.ACTION_TIMING=actual.ACTION_TIMING AND nxt.ACTION_ORDER=actual.ACTION_ORDER+1
              WHERE actual.TRIGGER_SCHEMA=DATABASE() AND actual.TRIGGER_NAME='$name'"
          if($next){$restore = $restore -replace '(?i)FOR EACH ROW', "FOR EACH ROW PRECEDES ``$next``"}
      }
      $sqlMode = $fields['sql_mode'] ?? ''
      $charset = $fields['character_set_client']
      $collation = $fields['collation_connection']
      return "SET SESSION sql_mode='$sqlMode'; SET NAMES $charset COLLATE $collation;`nDELIMITER //`n$restore//`nDELIMITER ;"
  }
  function TableDdl([string]$name) {
      $ddl = (ShowDefinition "TABLE:$name")['Create Table']
      if(!$ddl){throw "Missing table DDL for $name"}
      return ($ddl -replace ' AUTO_INCREMENT=\d+', '')
  }
  function Snapshot([switch]$RetainedJournal) {
      $schema = Query @"
SELECT object_type, name, body_hash, owner, creation_mode, client_charset, connection_collation, gate
FROM (
    SELECT 'TRIGGER' object_type, TRIGGER_NAME name, SHA2(ACTION_STATEMENT,256) body_hash,
           DEFINER owner, SQL_MODE creation_mode, CHARACTER_SET_CLIENT client_charset,
           COLLATION_CONNECTION connection_collation, CONCAT(ACTION_TIMING,'/',EVENT_MANIPULATION,'/',ACTION_ORDER) gate
    FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
    UNION ALL
    SELECT ROUTINE_TYPE, ROUTINE_NAME, SHA2(ROUTINE_DEFINITION,256), DEFINER, SQL_MODE,
           CHARACTER_SET_CLIENT, COLLATION_CONNECTION, SECURITY_TYPE
    FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()
    UNION ALL
    SELECT 'VIEW', TABLE_NAME, SHA2(VIEW_DEFINITION,256), DEFINER, '',
           CHARACTER_SET_CLIENT, COLLATION_CONNECTION, SECURITY_TYPE
    FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()
    UNION ALL
    SELECT 'TABLE', TABLE_NAME, '', '', '', '', TABLE_COLLATION, ENGINE
    FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'
) metadata ORDER BY object_type, name;
"@
      $grants = Query "SELECT User,Host,Routine_name,Proc_priv FROM mysql.procs_priv WHERE Db=DATABASE() ORDER BY User,Host,Routine_name; SHOW GRANTS FOR $principal; SHOW GRANTS FOR $runtime"
      $snapshot = foreach($row in $schema){
          $fields = $row -split "`t"
          if($fields[0] -eq 'TABLE'){
              if($RetainedJournal -and $fields[1] -eq 'documentos_compra_ediciones'){continue}
              $fields[2] = Fingerprint (TableDdl $fields[1])
          }
          $fields -join "`t"
      }
      return (@($snapshot) + @($grants | Sort-Object)) -join "`n"
  }
  function Fingerprint([string]$definition) {
      return [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($definition))).ToLowerInvariant()
  }
  $baseline = Snapshot
  $backup = @{}
  foreach($key in $replaced){$backup[$key] = BackupDefinition $key}
  $target = (Query 'SELECT @@hostname, @@port') -split "`t"
  function BindTarget([string]$sql) {
      return $sql.Replace('{{ESQUEMA}}',"'$db'").Replace('{{SERVIDOR}}',"'$($target[0])'").Replace('{{PUERTO}}',$target[1])
  }
  $distribution = BindTarget (Get-Content "$backend/storage/sql/2026-12-21_compra_credito_cuotas_candidato.sql" -Raw)
  $distribution = $distribution.Replace('{{ESQUEMA_IDENTIFICADOR}}',$db).Replace('{{MODO_DISTRIBUIDOR}}',$mode)
  $distribution = $distribution.Replace('{{MODO_RECONSTRUCTOR}}',$mode).Replace('{{DEFINER_DISTRIBUIDOR}}',$principal)
  $distribution = $distribution.Replace('{{DEFINER_RECONSTRUCTOR}}',$principal).Replace('{{IDENTIDAD_DISTRIBUIDOR}}',$identity)
  $distribution = $distribution.Replace('{{IDENTIDAD_RECONSTRUCTOR}}',$identity).Replace('{{IDENTIDAD_RUNTIME}}',"'codex_credit_runtime@localhost'")
  $distribution = $distribution.Replace('{{CHARSET_DISTRIBUIDOR}}','utf8mb4').Replace('{{COLLATION_DISTRIBUIDOR}}','utf8mb4_unicode_520_ci')
  $distribution = $distribution.Replace('{{CHARSET_RECONSTRUCTOR}}','utf8mb4').Replace('{{COLLATION_RECONSTRUCTOR}}','utf8mb4_unicode_520_ci')
  $distribution = $distribution.Replace('{{RUNTIME_CXP}}',$runtime).Replace('{{SHA256_CUERPO_DISTRIBUIDOR}}',"'$(ObjectHash $replaced[0])'")
  $registration = BindTarget (Get-Content "$backend/storage/sql/2026-12-23_registro_abonos_compra_credito_candidato.sql" -Raw)
  # SEG-005 normalizes trailing spaces. Bind only the catalog hash calculated from the verified replica.
  $registration = $registration.Replace('{{MODO_TRIGGERS}}',$mode).Replace('{{DEFINER_TRIGGERS}}',$principal).Replace('{{IDENTIDAD_TRIGGERS}}',$identity)
  $registration = $registration.Replace('9dcaa30da87514d289d79ba4164ac7f477f5a54bb9fad04f71507b20367bfe4d',(ObjectHash 'PROCEDURE:sp_generar_abonos_credito'))
  $patch = BindTarget (Get-Content "$backend/storage/sql/2026-12-23_compatibilidad_registro_credito_candidato.sql" -Raw)
  $patch = $patch.Replace('{{IDENTIDAD_QA}}',$identity).Replace('{{DEFINER_OBJETOS_QA}}',$principal)
  for($i=0;$i -lt $names.Count;$i++){$patch=$patch.Replace("{{HUELLA_$($i+1)}}",(ObjectHash $names[$i]))}
  $purchaseApply = BindTarget (Get-Content "$backend/storage/sql/2026-12-24_aplicacion_compra_candidato.sql" -Raw)
  $purchaseApply = $purchaseApply.Replace('{{IDENTIDAD_QA}}',$identity).Replace('{{DEFINER_OBJETOS_QA}}',$principal)
  $purchaseApply = $purchaseApply.Replace('{{HUELLA_APLICACION}}',(ObjectHash $purchaseApplication))
  $purchaseApply = $purchaseApply.Replace('{{HUELLA_CONTABILIDAD_COMPRA}}',(ObjectHash $purchaseWriter))
  $journal = Get-Content "$backend/storage/sql/2026-12-18_compra_edicion_idempotencia_candidato.sql" -Raw

  $journalKey = 'TABLE:documentos_compra_ediciones'
  $package = $replaced + @('PROCEDURE:reconstruir_cuotas_compra_credito', $internalPurchase, $journalKey) +
      @($newTriggers | ForEach-Object {"TRIGGER:$_"})
  function JournalContents {
      return (Query 'SELECT request_key,fingerprint,SHA2(response_json,256) FROM documentos_compra_ediciones ORDER BY request_key') -join "`n"
  }
  function CommercialChecksums {
      $keys = [ordered]@{
          documentos = 'orden'
          documentos_listado_productos = 'id'
          documentos_pagos = 'id'
          mst_mov_credito = 'id'
          mst_mov_credito_cuotas = 'id'
          mst_mov_credito_abonos = 'id'
          cnt_operaciones = 'id'
          cnt_transacciones = 'cod_transaccion'
          cnt_saldo_cuenta = 'cod_cuenta, anio'
          cnt_saldo_grupo = 'cod_grupo, anio'
          cnt_saldo_clases = 'cod_clase, anio'
          inv_mst_producto = 'id'
          inv_mst_producto_existencias = 'id'
          documentos_compra_aplicaciones = 'id'
          documentos_compra_datos_productos_aux = 'id'
          documento_iva_retenciones = 'id'
          resumen_iva_en_compra_y_venta = 'id'
      }
      foreach($table in $keys.Keys){
          $rows = Query "SELECT * FROM $table ORDER BY $($keys[$table])"
          "$table $(Fingerprint ($rows -join "`n"))"
      }
  }
  function GrantJournal {
      Sql "GRANT SELECT, INSERT, UPDATE ON $db.documentos_compra_ediciones TO $runtime"
  }
  function RestorePackage {
      foreach($name in $newTriggers){Sql "DROP TRIGGER IF EXISTS $name"}
      # Restore the JSON view before the underlying view. Preserve existing direct grants via OR REPLACE.
      for($i=$names.Count-1;$i -ge 0;$i--){Sql $backup[$names[$i]]}
      Sql $backup[$purchaseApplication]
      Sql $backup[$purchaseWriter]
      Sql 'DROP PROCEDURE IF EXISTS sp_registrar_compra_bloqueada'
      foreach($role in @($principal,$runtime)){
          $grantee = $role.Replace("'@'",'@')
          if((Query "SELECT COUNT(*) FROM mysql.procs_priv WHERE Db=DATABASE() AND Routine_name='reconstruir_cuotas_compra_credito' AND CONCAT(User,'@',Host)=$grantee") -ne '0'){
              Sql "REVOKE EXECUTE ON PROCEDURE reconstruir_cuotas_compra_credito FROM $role"
          }
      }
      Sql 'DROP PROCEDURE IF EXISTS reconstruir_cuotas_compra_credito;'
      Sql $backup[$replaced[0]]
      $retained = $false
      if((Query "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documentos_compra_ediciones'") -ne '0'){
          Sql "REVOKE SELECT, INSERT, UPDATE ON $db.documentos_compra_ediciones FROM $runtime"
          $retained = (Query 'SELECT COUNT(*) FROM documentos_compra_ediciones') -ne '0'
          if(!$retained){Sql 'DROP TABLE documentos_compra_ediciones'}
      }
      if((Snapshot -RetainedJournal:$retained) -cne $baseline){throw 'Baseline definitions, context or grants were not restored'}
  }
  function InstallPackage {
      Sql $journal
      GrantJournal
      Sql $distribution
      Sql $registration
      Sql $purchaseApply
      Sql $patch
      $after = Snapshot
      $actual = [ordered]@{}
      foreach($key in $package){
          $prefix = $key.Replace(':',"`t") + "`t"
          $new = ($after -split "`n" | Where-Object {$_.StartsWith($prefix)}) -split "`t"
          if($new.Count -ne 8){throw "Postflight object missing or ambiguous: $key"}
          $actual[$key] = $new[2..7]
      }
      $expectedPath = Join-Path $PSScriptRoot 'PurchaseCreditQaExpectedCatalog.json'
      $expected = Get-Content -LiteralPath $expectedPath -Raw | ConvertFrom-Json -AsHashtable
      if($expected.Count -ne $package.Count){throw 'Postflight expected perimeter mismatch'}
      foreach($key in $package){
          if(($actual[$key] -join "`t") -cne ($expected[$key] -join "`t")){
              throw "Postflight fingerprint or creation context mismatch: $key"
          }
      }
      $expectedGrant = (Query "SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES
          WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documentos_compra_ediciones'
            AND GRANTEE=CONCAT(QUOTE('codex_credit_runtime'),'@',QUOTE('localhost'))
            AND IS_GRANTABLE='NO' AND PRIVILEGE_TYPE IN ('SELECT','INSERT','UPDATE')")
      $totalJournalGrants = Query "SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES
          WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documentos_compra_ediciones'"
      if($expectedGrant -ne '3' -or $totalJournalGrants -ne '3'){throw 'Postflight journal privileges mismatch'}
  }

  Sql $journal
  GrantJournal
  Sql $distribution
  Sql $registration
  Sql $purchaseApply
  # Simulated interruption after both application entry points were written and before compatibility.
  RestorePackage
  Write-Output 'Partial package restored with matching definitions, modes, order, definers and grants'
  InstallPackage
  if(!$PurchaseContention) {
      $installed = Snapshot
      RestorePackage
      Write-Output 'Complete package restored with matching definitions, modes, order, definers and grants'
      InstallPackage
      if((Snapshot) -cne $installed){throw 'Full install does not reproduce its catalog'}
  }
  $runtimeClient = $client.Clone()
  $runtimeClient[[array]::IndexOf($runtimeClient,'root')]='codex_credit_runtime'
  $runtimeError=Join-Path $data 'codex006-runtime.err'
  'START TRANSACTION; CALL reconstruir_cuotas_compra_credito(999); ROLLBACK;' | & "$dbbin/mariadb.exe" @runtimeClient $db 2> $runtimeError
  if($LASTEXITCODE -eq 0 -or (Get-Content $runtimeError -Raw) -notmatch 'ERROR 30021'){throw 'Runtime did not reach the routine contract'}
  foreach($statement in @(
      'SELECT ID FROM usuarios',
      'UPDATE inv_mst_producto_existencias SET cant_actual=0 WHERE id=0',
      'DELETE FROM documentos_compra_ediciones WHERE request_key=REPEAT(0,64)',
      'CALL sp_registrar_compra_bloqueada(0,NULL,NULL,0,0,0,NULL,@r,@m)',
      'CREATE TABLE codex_denied (id INT)'
  )){
      "$statement;" | & "$dbbin/mariadb.exe" @runtimeClient $db 2> $runtimeError
      $denied = if($statement.StartsWith('CALL ')){'1370'}else{'1142'}
      if($LASTEXITCODE -eq 0 -or (Get-Content $runtimeError -Raw) -notmatch "ERROR $denied"){
          throw "Runtime privileges were not denied as expected: $statement"
      }
  }
  Write-Output 'Restricted runtime: routine EXECUTE allowed; user reads, direct stock writes, journal deletion and DDL denied'
  Sql (Get-Content (Join-Path $PSScriptRoot 'PurchaseCreditQaSeed.sql') -Raw)
  if($FullRegression){
      & $Php -c $PhpIni (Join-Path $PSScriptRoot 'PurchaseCreditQaPaths.php')
  }elseif($PurchaseContention){
      & $Php -c $PhpIni (Join-Path $PSScriptRoot 'PurchaseCreditQaPaths.php') purchase-contention
  }else{
      & $Php -c $PhpIni (Join-Path $PSScriptRoot 'PurchaseCreditQaPaths.php') purchase-cycle
  }
  if($LASTEXITCODE -ne 0){throw 'Integration failed'}
  $savedReceipts = JournalContents
  $savedJournalDdl = TableDdl 'documentos_compra_ediciones'
  $commercial = CommercialChecksums
  if(!$savedReceipts){throw 'Expected confirmed journal entries before restore'}
  RestorePackage
  if((JournalContents) -cne $savedReceipts -or (TableDdl 'documentos_compra_ediciones') -cne $savedJournalDdl){
      throw 'Populated journal data or DDL changed during restoration'
  }
  $differences = @(Compare-Object $commercial @(CommercialChecksums) -CaseSensitive)
  if($differences.Count){throw "DDL restoration changed confirmed business data: $($differences.InputObject -join ', ')"}
  Write-Output 'Populated journal, business data, restored catalog and grants matched'
} finally {
 if(!$server.HasExited){
    & "$dbbin/mariadb-admin.exe" --no-defaults --protocol=PIPE --socket=JdsOrq4CreditOffline -u root shutdown
    $server.WaitForExit(8000) | Out-Null
 }
}
