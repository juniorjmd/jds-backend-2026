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
$general = "'codex_general_runtime'@'localhost'"
$legacy = "'codex_previous_runtime'@'localhost'"
$identity = "'codex_credit_definer@localhost'"
$mode = "'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'"
$db='jds_credit_debit_offline'
$archive='jds_credit_receipts_archive_offline'
$client=@('--no-defaults','--protocol=PIPE','--socket=JdsOrq4CreditOffline','-u','root','-N','--batch','--default-character-set=utf8mb4')
$server=Start-Process "$dbbin/mariadbd.exe" -ArgumentList '--no-defaults',"--datadir=`"$data`"",'--skip-networking','--enable-named-pipe','--socket=JdsOrq4CreditOffline',"--log-error=`"$data/mariadb.err`"","--log-bin=`"$data/orq4-permissions-bin`"",'--binlog-format=ROW','--server-id=1010','--log-bin-trust-function-creators=1' -WindowStyle Hidden -PassThru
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
  & "$dbbin/mariadb.exe" @client -e "DROP USER IF EXISTS $principal, $runtime, $general, $legacy; DROP ROLE IF EXISTS codex_credit_probe; DROP DATABASE IF EXISTS $db; DROP DATABASE IF EXISTS $archive; CREATE DATABASE $db COLLATE utf8mb4_unicode_ci; SET GLOBAL automatic_sp_privileges=0"
  if($LASTEXITCODE -ne 0){throw 'Fixture database creation failed'}
  if((Get-FileHash -LiteralPath $artifact).Hash -ne '9FF6BC7543E0335EF0B83D3155597892E9AEBA9C1C254FD70332285C89BF8FE7'){throw 'Unexpected artifact'}
  if((Get-FileHash -LiteralPath $Supplement).Hash -ne '32A2FBF4481339E8235C078154C6D3F25572A135BC41D72E5AA3B87E42712A7D'){throw 'Unexpected supplement'}
  $objects=(Get-Content $artifact -Raw|ConvertFrom-Json -AsHashtable).objects
  $additional=(Get-Content -LiteralPath $Supplement -Raw|ConvertFrom-Json -AsHashtable).objects
  foreach($key in $additional.Keys){if($objects.Contains($key)){throw "Duplicate $key"}; $objects[$key]=$additional[$key]}
  if($objects.Count -ne 125){throw 'Expected 125 SEG definitions'}
  Sql "CREATE USER IF NOT EXISTS $principal; CREATE USER IF NOT EXISTS $runtime; CREATE USER IF NOT EXISTS $general;
       CREATE USER $legacy; GRANT SELECT, INSERT, UPDATE, DELETE, EXECUTE, CREATE TEMPORARY TABLES ON $db.* TO $legacy;
       ALTER USER $legacy ACCOUNT LOCK;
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
  $authTables = @('session','rel_usuario_bodegas','rel_usuario_cajas','perfiles','perfil_usuario',
      'recurso','recurso_tipo','recurso_direcciones','perfil_recurso')
  $tables = @(foreach($name in $authTables){$auth.tables | Where-Object {$_.name -eq $name}})
  if($tables.Count -ne $authTables.Count){throw 'Missing authorization tables in reference'}
  foreach($table in $tables){Sql ($table.create_table + ';')}
  $referenceDirectory = Split-Path -Parent $AuthReference
  $ddlReference = Join-Path $referenceDirectory 'bd03-jds_carwash_test-tablas-ddl-sanitizadas-2026-12-09.json'
  $routineReference = Join-Path $referenceDirectory 'bd03-candidatos-programables-sanitizados-v2-2026-12-09.json'
  if((Get-FileHash -LiteralPath $ddlReference).Hash -ne 'FB21D93FBD23CA1EAD64E1B8EF53D343FE872C6E939FDF437A8EC35573681F2E' -or
     (Get-FileHash -LiteralPath $routineReference).Hash -ne '9505404B576726BC8432214BEDF79372733943F29854F6F567F071AF15C898DC'){
      throw 'Unexpected previously reviewed compatibility references'
  }
  $bookTables = (Get-Content -LiteralPath $ddlReference -Raw | ConvertFrom-Json -AsHashtable).tables
  $cashTables = @($bookTables | Where-Object {$_.name -in @('corte_de_caja_pagos','corte_de_caja_parcial_pagos')})
  if($cashTables.Count -ne 2){throw 'Missing compatibility tables for settlement'}
  foreach($table in $cashTables){Sql $table.create_table_reference}
  $referenceRoutines = (Get-Content -LiteralPath $routineReference -Raw | ConvertFrom-Json -AsHashtable).objects
  $routines = @($referenceRoutines | Where-Object {$_.name -in @('getIdEstado','actualizaCierresPagos','sp_actualizar_saldo_bonos')})
  if($routines.Count -ne 3){throw 'Missing checkout or authentication routine definitions'}
  foreach($routine in $routines){
      $definition = $routine.definition_template.Replace('{{TENANT_DEFINER}}',$principal)
      $creationMode = $routine.creation_sql_mode
      $creationCollation = $routine.creation_context.collation_connection
      Sql "SET SESSION sql_mode='$creationMode'; SET NAMES utf8mb4 COLLATE $creationCollation;`nDELIMITER //`n$definition//`nDELIMITER ;"
  }
  $viewSource = Get-Content "$backend/storage/sql/2026-12-03_restaurar_vistas_jds_carwash.sql" -Raw
  foreach($view in @('vw_session','vw_recurso_dir_array','vw_recurso','vw_perfil_recurso',
      'vw_usuario_response_ok','vw_cajas','vw_obj_documentos_compra')){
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
       GRANT SELECT ON $db.tipos_de_documentos TO $runtime;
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
       GRANT EXECUTE ON PROCEDURE $db.actualizaCierresPagos TO $runtime;
       GRANT EXECUTE ON PROCEDURE $db.sp_actualizar_saldo_bonos TO $runtime;
       GRANT EXECUTE ON PROCEDURE $db.crearNuevoDocumentoNotaDebito TO $runtime;
       GRANT EXECUTE ON PROCEDURE $db.sp_devolver_producto_nota_debito TO $runtime;
       GRANT EXECUTE ON PROCEDURE $db.crearNuevoDocumentoAbonoCxP TO $runtime;"
  $generalPlan = (Get-Content "$backend/storage/sql/2026-12-24_runtime_general_plan_concesiones.sql" -Raw).
      Replace('{{USUARIO_RUNTIME_GENERAL}}',"'codex_general_runtime'").Replace('{{HOST_RUNTIME_GENERAL}}',"'localhost'")
  $generalGrants = & "$dbbin/mariadb.exe" @client $db -e $generalPlan
  if($LASTEXITCODE -ne 0 -or !$generalGrants){throw 'General runtime grant inventory failed'}
  Sql ($generalGrants -join "`n")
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
      $grants = Query "SELECT User,Host,Routine_name,Proc_priv FROM mysql.procs_priv WHERE Db=DATABASE() ORDER BY User,Host,Routine_name; SHOW GRANTS FOR $principal; SHOW GRANTS FOR $runtime; SHOW GRANTS FOR $general"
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
  $patch = $patch.Replace('{{USUARIO_RUNTIME_COMPRA}}',"'codex_credit_runtime'")
  for($i=0;$i -lt $names.Count;$i++){$patch=$patch.Replace("{{HUELLA_$($i+1)}}",(ObjectHash $names[$i]))}
  $purchaseApply = BindTarget (Get-Content "$backend/storage/sql/2026-12-24_aplicacion_compra_candidato.sql" -Raw)
  $purchaseApply = $purchaseApply.Replace('{{IDENTIDAD_QA}}',$identity).Replace('{{DEFINER_OBJETOS_QA}}',$principal)
  $purchaseApply = $purchaseApply.Replace('{{HUELLA_APLICACION}}',(ObjectHash $purchaseApplication))
  $purchaseApply = $purchaseApply.Replace('{{HUELLA_CONTABILIDAD_COMPRA}}',(ObjectHash $purchaseWriter))
  $journal = Get-Content "$backend/storage/sql/2026-12-18_compra_edicion_idempotencia_candidato.sql" -Raw
  $privilegeGate = BindTarget (Get-Content "$backend/storage/sql/2026-12-24_compra_privilegios_preflight.sql" -Raw)
  $privilegeGate = $privilegeGate.Replace('{{USUARIO_RUNTIME_GENERAL}}',"'codex_general_runtime'").
      Replace('{{HOST_RUNTIME_GENERAL}}',"'localhost'").Replace('{{USUARIO_RUNTIME_COMPRA}}',"'codex_credit_runtime'").
      Replace('{{HOST_RUNTIME_COMPRA}}',"'localhost'").Replace('{{USUARIO_RUNTIME_ANTERIOR}}',"'codex_previous_runtime'").
      Replace('{{HOST_RUNTIME_ANTERIOR}}',"'localhost'")

  function AssertPrivilegeRejection([string]$grant,[string]$revoke){
      Sql $grant
      try{
          $probeLog = Join-Path $data 'codex009-privilege-probe.err'
          $privilegeGate | & "$dbbin/mariadb.exe" @client $db 2> $probeLog
          if($LASTEXITCODE -eq 0 -or (Get-Content -LiteralPath $probeLog -Raw) -notmatch 'ERROR 1644'){
              throw "Privilege preflight did not reject the incompatible synthetic grant"
          }
      }finally{Sql $revoke}
  }

  $journalKey = 'TABLE:documentos_compra_ediciones'
  $package = $replaced + @('PROCEDURE:reconstruir_cuotas_compra_credito', $internalPurchase, $journalKey) +
      @($newTriggers | ForEach-Object {"TRIGGER:$_"})
  function JournalContents([string]$schema=$db) {
      return (Query "SELECT request_key,fingerprint,receipt_for,legacy_format,SHA2(response_json,256) FROM $schema.documentos_compra_ediciones ORDER BY request_key") -join "`n"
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
  function PhysicalChecksums {
      return @(Query 'CHECKSUM TABLE documentos, documentos_listado_productos, documentos_pagos,
          documentos_compra_ediciones, documentos_compra_aplicaciones, inv_mst_producto_existencias,
          mst_mov_credito, mst_mov_credito_cuotas, mst_mov_credito_abonos, cnt_operaciones, cnt_transacciones')
  }
  function GrantJournal {
      Sql "GRANT SELECT, INSERT (request_key,fingerprint,receipt_for,response_json) ON $db.documentos_compra_ediciones TO $runtime"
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
          Sql "REVOKE SELECT, INSERT (request_key,fingerprint,receipt_for,response_json) ON $db.documentos_compra_ediciones FROM $runtime"
          $retained = (Query 'SELECT COUNT(*) FROM documentos_compra_ediciones') -ne '0'
          if(!$retained){Sql 'DROP TABLE documentos_compra_ediciones'}
      }
      if((Snapshot -RetainedJournal:$retained) -cne $baseline){throw 'Baseline definitions, context or grants were not restored'}
  }
  function InstallPackage {
      Sql $privilegeGate
      Sql $journal
      GrantJournal
      Sql $distribution
      Sql $registration
      Sql $purchaseApply
      Sql $patch
      Sql $privilegeGate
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
            AND IS_GRANTABLE='NO' AND PRIVILEGE_TYPE='SELECT'")
      $writeGrants = Query "SELECT COUNT(*) FROM information_schema.COLUMN_PRIVILEGES
          WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documentos_compra_ediciones'
            AND GRANTEE=CONCAT(QUOTE('codex_credit_runtime'),'@',QUOTE('localhost'))
            AND PRIVILEGE_TYPE='INSERT'"
      if($expectedGrant -ne '1' -or $writeGrants -ne '4'){throw 'Postflight journal privileges mismatch'}
  }

  Sql $privilegeGate
  AssertPrivilegeRejection "ALTER USER $legacy ACCOUNT UNLOCK" "ALTER USER $legacy ACCOUNT LOCK"
  AssertPrivilegeRejection "SET GLOBAL binlog_format=STATEMENT" "SET GLOBAL binlog_format=ROW"
  AssertPrivilegeRejection "GRANT EXECUTE ON *.* TO $runtime" "REVOKE EXECUTE ON *.* FROM $runtime"
  AssertPrivilegeRejection "GRANT EXECUTE, DELETE ON $db.* TO $general" "REVOKE EXECUTE, DELETE ON $db.* FROM $general"
  AssertPrivilegeRejection "GRANT PROXY ON $principal TO $runtime" "REVOKE PROXY ON $principal FROM $runtime"
  Sql "CREATE ROLE codex_credit_probe; GRANT EXECUTE ON $db.* TO codex_credit_probe"
  AssertPrivilegeRejection "GRANT codex_credit_probe TO $runtime" "REVOKE codex_credit_probe FROM $runtime"
  Sql 'DROP ROLE codex_credit_probe'
  Sql $journal
  GrantJournal
  Sql $distribution
  Sql $registration
  Sql $purchaseApply
  # Simulated interruption after both application entry points were written and before compatibility.
  RestorePackage
  Write-Output 'Partial package restored with matching definitions, modes, order, definers and grants'
  InstallPackage
  AssertPrivilegeRejection "GRANT EXECUTE ON PROCEDURE $db.sp_registrar_compra_bloqueada TO $runtime" "REVOKE EXECUTE ON PROCEDURE $db.sp_registrar_compra_bloqueada FROM $runtime"
  AssertPrivilegeRejection "GRANT DELETE ON $db.documentos_compra_ediciones TO $general" "REVOKE DELETE ON $db.documentos_compra_ediciones FROM $general"
  AssertPrivilegeRejection "GRANT UPDATE (response_json) ON $db.documentos_compra_ediciones TO $runtime" "REVOKE UPDATE (response_json) ON $db.documentos_compra_ediciones FROM $runtime"
  Sql $privilegeGate
  Write-Output 'Preflight rejected prior login, statement binlog, global, schema, role, proxy and protected object grants'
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
  Sql "INSERT INTO estado_registro VALUES (2,'I','Inactivo');
       INSERT INTO ``session`` (nombre,estado,usuario,``key``,fecha_hora_ini)
       VALUES ('Fixture compra',1,1,'fixture-purchase-operator',NOW());
       INSERT INTO perfiles (id,Perf_Nombre) VALUES (1,'Fixture perfil');
       INSERT INTO perfil_usuario (id_perfil,id_usuario) VALUES (1,1);
       INSERT INTO recurso_tipo (idtipoRecurso,nombre_recurso) VALUES (1,'Fixture tipo');
       INSERT INTO recurso (id,tipo_recurso,nombre_recurso) VALUES (1,1,'Fixture recurso');
       INSERT INTO perfil_recurso (id_perfil,id_recurso,estado) VALUES (1,1,'1');"
  if($FullRegression){
      & $Php -c $PhpIni (Join-Path $PSScriptRoot 'PurchaseCreditQaPaths.php')
  }elseif($PurchaseContention){
      & $Php -c $PhpIni (Join-Path $PSScriptRoot 'PurchaseCreditQaPaths.php') purchase-contention
  }else{
      & $Php -c $PhpIni (Join-Path $PSScriptRoot 'PurchaseCreditQaPaths.php') purchase-permissions
  }
  if($LASTEXITCODE -ne 0){throw 'Integration failed'}
  $savedReceipts = JournalContents
  $savedJournalDdl = TableDdl 'documentos_compra_ediciones'
  $commercial = CommercialChecksums
  $physical = PhysicalChecksums
  if(!$savedReceipts){throw 'Expected confirmed journal entries before restore'}
  RestorePackage
  if((JournalContents) -cne $savedReceipts -or (TableDdl 'documentos_compra_ediciones') -cne $savedJournalDdl){
      throw 'Populated journal data or DDL changed during restoration'
  }
  $differences = @(Compare-Object $commercial @(CommercialChecksums) -CaseSensitive)
  if($differences.Count){throw "DDL restoration changed confirmed business data: $($differences.InputObject -join ', ')"}
  $physicalDifferences = @(Compare-Object $physical @(PhysicalChecksums) -CaseSensitive)
  if($physicalDifferences.Count){
      $tables = $physicalDifferences.InputObject | ForEach-Object {($_ -split "`t",2)[0]} | Sort-Object -Unique
      Write-Output "Physical checksum differed while ordered row fingerprints matched: $($tables -join ', ')"
  }else{Write-Output 'Physical checksums and ordered row fingerprints matched'}
  Write-Output 'Populated journal, business data, restored catalog and grants matched'
  Sql "CREATE DATABASE $archive COLLATE utf8mb4_unicode_ci;
       RENAME TABLE $db.documentos_compra_ediciones TO $archive.documentos_compra_ediciones;
       ALTER USER $general ACCOUNT LOCK; ALTER USER $runtime ACCOUNT LOCK;"
  if((JournalContents $archive) -cne $savedReceipts){throw 'Archived journal rows differ before legacy cutover'}
  Sql "ALTER USER $legacy ACCOUNT UNLOCK"
  try{
      $legacyClient = $client.Clone()
      $legacyClient[[array]::IndexOf($legacyClient,'root')]='codex_previous_runtime'
      & "$dbbin/mariadb.exe" @legacyClient $db -e 'SELECT COUNT(*) FROM documentos' | Out-Null
      if($LASTEXITCODE -ne 0){throw 'Restored previous runtime lost ordinary document access'}
      & "$dbbin/mariadb.exe" @legacyClient $db -e "DELETE FROM $archive.documentos_compra_ediciones" 2> $runtimeError
      if($LASTEXITCODE -eq 0 -or (Get-Content -LiteralPath $runtimeError -Raw) -notmatch 'ERROR (1044|1142)'){
          throw 'Restored previous runtime can reach the preserved journal'
      }
  }finally{Sql "ALTER USER $legacy ACCOUNT LOCK"}
  if((JournalContents $archive) -cne $savedReceipts){throw 'Archived journal changed during legacy cutover'}
  Write-Output 'Identity reversal restored ordinary legacy access while keeping archived receipts outside its schema grants'
} finally {
 if(!$server.HasExited){
    & "$dbbin/mariadb-admin.exe" --no-defaults --protocol=PIPE --socket=JdsOrq4CreditOffline -u root shutdown
    $server.WaitForExit(8000) | Out-Null
 }
}
