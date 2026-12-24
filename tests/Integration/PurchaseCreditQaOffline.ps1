param(
    [Parameter(Mandatory)][string]$Artifact,
    [Parameter(Mandatory)][string]$Supplement,
    [Parameter(Mandatory)][string]$MariaDbBin,
    [Parameter(Mandatory)][string]$DataDirectory,
    [Parameter(Mandatory)][string]$Php,
    [Parameter(Mandatory)][string]$PhpIni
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
 Start-Sleep -Seconds 2
 $id=& "$dbbin/mariadb.exe" @client -e 'SELECT @@datadir,@@skip_networking,VERSION()'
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
  Sql "GRANT EXECUTE ON PROCEDURE $db.distribuir_abono_en_cuotas_credito TO $runtime;"
  $names = @(
      'TRIGGER:documentos_AFTER_UPDATE', 'PROCEDURE:sp_devolver_producto_nota_debito',
      'VIEW:vw_documentos_pagos', 'VIEW:vw_obj_documentos_pagos', 'PROCEDURE:crearNuevoDocumentoAbonoCxP',
      'TRIGGER:documentos_listado_productos_AFTER_INSERT', 'PROCEDURE:sp_generar_movimientos_nota_debito'
  )
  $newTriggers = @(
      'mst_mov_credito_abonos_after_insert_registro',
      'mst_mov_credito_abonos_before_insert_registro',
      'mst_mov_credito_before_insert_estado'
  )
  $replaced = @('PROCEDURE:distribuir_abono_en_cuotas_credito') + $names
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
  function BackupDefinition([string]$key) {
      $kind,$name = $key -split ':',2
      [xml]$xml = (& "$dbbin/mariadb.exe" @client --xml $db -e "SHOW CREATE $kind $name") -join "`n"
      if($LASTEXITCODE -ne 0){throw "SHOW CREATE failed for $key"}
      $fields = @{}
      foreach($field in $xml.resultset.row.field){$fields[$field.GetAttribute('name')] = $field.InnerText}
      $definition = if($kind -eq 'TRIGGER'){$fields['SQL Original Statement']}else{$fields["Create $($kind.Substring(0,1))$($kind.Substring(1).ToLowerInvariant())"]}
      if(!$definition){throw "No SHOW CREATE for $key"}
      $restore = $definition -replace '^CREATE ', 'CREATE OR REPLACE '
      $sqlMode = $fields['sql_mode'] ?? ''
      $charset = $fields['character_set_client']
      $collation = $fields['collation_connection']
      return "SET SESSION sql_mode='$sqlMode'; SET NAMES $charset COLLATE $collation;`nDELIMITER //`n$restore//`nDELIMITER ;"
  }
  function Snapshot {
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
      return (@($schema) + @($grants)) -join "`n"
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
  $journal = Get-Content "$backend/storage/sql/2026-12-18_compra_edicion_idempotencia_candidato.sql" -Raw

  function RestorePackage {
      foreach($name in $newTriggers){Sql "DROP TRIGGER IF EXISTS $name"}
      # Restore the JSON view before the underlying view. Preserve existing direct grants via OR REPLACE.
      for($i=$names.Count-1;$i -ge 0;$i--){Sql $backup[$names[$i]]}
      foreach($role in @($principal,$runtime)){
          $grantee = $role.Replace("'@'",'@')
          if((Query "SELECT COUNT(*) FROM mysql.procs_priv WHERE Db=DATABASE() AND Routine_name='reconstruir_cuotas_compra_credito' AND CONCAT(User,'@',Host)=$grantee") -ne '0'){
              Sql "REVOKE EXECUTE ON PROCEDURE reconstruir_cuotas_compra_credito FROM $role"
          }
      }
      Sql 'DROP PROCEDURE IF EXISTS reconstruir_cuotas_compra_credito;'
      Sql $backup[$replaced[0]]
      if((Query "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documentos_compra_ediciones'") -ne '0'){
          if((Query 'SELECT COUNT(*) FROM documentos_compra_ediciones') -ne '0'){throw 'Restore must preserve non-empty journal'}
          Sql 'DROP TABLE documentos_compra_ediciones'
      }
      if((Snapshot) -cne $baseline){throw 'Baseline definitions, context or grants were not restored'}
  }
  function InstallPackage {
      Sql $journal
      Sql $distribution
      Sql $registration
      Sql $patch
      $after = Snapshot
      foreach($key in $replaced){
          $prefix = $key.Replace(':',"`t") + "`t"
          $old = ($baseline -split "`n" | Where-Object {$_.StartsWith($prefix)}) -split "`t"
          $new = ($after -split "`n" | Where-Object {$_.StartsWith($prefix)}) -split "`t"
          if($new.Count -ne 8 -or $old.Count -ne 8 -or $new[2] -eq $old[2] -or
             ($new[3..7] -join "`t") -cne ($old[3..7] -join "`t")){
              throw "Postflight fingerprint or creation context mismatch: $key"
          }
      }
      $total = Query "SELECT (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ('mst_mov_credito','mst_mov_credito_abonos')) + (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='reconstruir_cuotas_compra_credito') + (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documentos_compra_ediciones' AND ENGINE='InnoDB')"
      if($total -ne '5'){throw 'Postflight new objects mismatch'}
  }

  Sql $journal
  Sql $distribution
  # Simulated interruption after DDL already committed, before registration and compatibility.
  RestorePackage
  Write-Output 'Partial package restored with matching definitions, modes, order, definers and grants'
  InstallPackage
  $installed = Snapshot
  RestorePackage
  Write-Output 'Complete package restored with matching definitions, modes, order, definers and grants'
  InstallPackage
  if((Snapshot) -cne $installed){throw 'Full install does not reproduce its catalog'}
  $runtimeClient = $client.Clone()
  $runtimeClient[[array]::IndexOf($runtimeClient,'root')]='codex_credit_runtime'
  $runtimeError=Join-Path $data 'codex006-runtime.err'
  'START TRANSACTION; CALL reconstruir_cuotas_compra_credito(999); ROLLBACK;' | & "$dbbin/mariadb.exe" @runtimeClient $db 2> $runtimeError
  if($LASTEXITCODE -eq 0 -or (Get-Content $runtimeError -Raw) -notmatch 'ERROR 30021'){throw 'Runtime did not reach the routine contract'}
  'SELECT id FROM mst_mov_credito;' | & "$dbbin/mariadb.exe" @runtimeClient $db 2> $runtimeError
  if($LASTEXITCODE -eq 0 -or (Get-Content $runtimeError -Raw) -notmatch 'ERROR 1142'){throw 'Runtime table privileges are excessive'}
  Write-Output 'Routine EXECUTE allowed and direct SELECT denied'
  Sql (Get-Content (Join-Path $PSScriptRoot 'PurchaseCreditQaSeed.sql') -Raw)
  & $Php -c $PhpIni (Join-Path $PSScriptRoot 'PurchaseCreditQaPaths.php')
  if($LASTEXITCODE -ne 0){throw 'Integration failed'}
} finally {
 if(!$server.HasExited){
    & "$dbbin/mariadb-admin.exe" --no-defaults --protocol=PIPE --socket=JdsOrq4CreditOffline -u root shutdown
    $server.WaitForExit(8000) | Out-Null
 }
}
