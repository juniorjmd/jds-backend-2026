param(
    [Parameter(Mandatory)][string]$Artifact,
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
$Reset=$true
$db='jds_credit_real_offline'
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
 if($Reset){
  & "$dbbin/mariadb.exe" @client -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db COLLATE utf8mb4_unicode_ci; SET GLOBAL automatic_sp_privileges=0"
  if($LASTEXITCODE -ne 0){throw 'Fixture database creation failed'}
  if((Get-FileHash -LiteralPath $artifact).Hash -ne '9FF6BC7543E0335EF0B83D3155597892E9AEBA9C1C254FD70332285C89BF8FE7'){throw 'Unexpected artifact'}
  $objects=(Get-Content $artifact -Raw|ConvertFrom-Json -AsHashtable).objects
  $defs=@{}
  foreach($k in $objects.Keys){
   $o=$objects[$k]; $c=$o.context
   $d=$o.definition.Replace('{{DEFINER_QA_1}}',"'root'@'localhost'").Replace('{{ID_PERSONA_GENERICA}}','1')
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
  Write-Output "Loaded $($objects.Count) real SEG-005 definitions"
 }
 $mode="'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'"
 $identity="'root@localhost'"; $principal="'root'@'localhost'"
 $location=(& "$dbbin/mariadb.exe" @client $db -e 'SELECT @@hostname, @@port') -split "`t"
 $hash=(& "$dbbin/mariadb.exe" @client $db -e "SELECT SHA2(ROUTINE_DEFINITION,256) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='sp_generar_abonos_credito'")
 if($Reset){
  $src=Get-Content "$backend/storage/sql/2026-12-21_compra_credito_cuotas_candidato.sql" -Raw
  # The original distributor is outside SEG-005. Load the exact candidate
  # routine definitions only. Deployment metadata was exercised in CODEX-004.
  $chunks=[regex]::Matches($src,'(?ms)^CREATE (?:OR REPLACE )?DEFINER=.*?^END//')
  if($chunks.Count -ne 2){throw 'Expected exactly two candidate routines'}
  Sql ("SET SESSION sql_mode=$mode;`nDELIMITER //`n"+ (($chunks|ForEach-Object {$_.Value.Replace('{{DEFINER_DISTRIBUIDOR}}',$principal).Replace('{{DEFINER_RECONSTRUCTOR}}',$principal)}) -join "`n")+"`nDELIMITER ;")
  Sql "GRANT EXECUTE ON PROCEDURE $db.reconstruir_cuotas_compra_credito TO $principal;"
  $src=Get-Content "$backend/storage/sql/2026-12-23_registro_abonos_compra_credito_candidato.sql" -Raw
  Sql $src.Replace('{{ESQUEMA}}',"'$db'").Replace('{{SERVIDOR}}',"'$($location[0])'").Replace('{{PUERTO}}',$location[1]).Replace('{{MODO_TRIGGERS}}',$mode).Replace('{{DEFINER_TRIGGERS}}',$principal).Replace('{{IDENTIDAD_TRIGGERS}}',$identity).Replace('9dcaa30da87514d289d79ba4164ac7f477f5a54bb9fad04f71507b20367bfe4d',$hash)
  $patch=Get-Content "$backend/storage/sql/2026-12-23_compatibilidad_registro_credito_candidato.sql" -Raw
  $queries=@(
    "SELECT SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='documentos_AFTER_UPDATE'",
    "SELECT SHA2(ROUTINE_DEFINITION,256) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='sp_devolver_producto_nota_debito'",
    "SELECT SHA2(VIEW_DEFINITION,256) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='vw_documentos_pagos'",
    "SELECT SHA2(VIEW_DEFINITION,256) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='vw_obj_documentos_pagos'",
    "SELECT SHA2(ROUTINE_DEFINITION,256) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='crearNuevoDocumentoAbonoCxP'",
    "SELECT SHA2(ACTION_STATEMENT,256) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='documentos_listado_productos_AFTER_INSERT'"
  )
  for($i=0;$i -lt $queries.Count;$i++){
    $checksum=& "$dbbin/mariadb.exe" @client $db -e $queries[$i]
    if($LASTEXITCODE -ne 0 -or $checksum -notmatch '^[a-f0-9]{64}$'){throw 'Missing restored object'}
    $patch=$patch.Replace("{{HUELLA_$($i+1)}}",$checksum)
  }
  Sql $patch.Replace('{{ESQUEMA}}',"'$db'").Replace('{{SERVIDOR}}',"'$($location[0])'").Replace('{{PUERTO}}',$location[1]).Replace('{{IDENTIDAD_QA}}',$identity).Replace('{{DEFINER_OBJETOS_QA}}',$principal)
  Sql (Get-Content "$backend/storage/sql/2026-12-18_compra_edicion_idempotencia_candidato.sql" -Raw)
 }
 Sql (Get-Content (Join-Path $PSScriptRoot 'PurchaseCreditQaSeed.sql') -Raw)
 & $Php -c $PhpIni (Join-Path $PSScriptRoot 'PurchaseCreditQaPaths.php')
 if($LASTEXITCODE -ne 0){throw 'Integration failed'}
} finally {
 if(!$server.HasExited){& "$dbbin/mariadb-admin.exe" --no-defaults --protocol=PIPE --socket=JdsOrq4CreditOffline -u root shutdown; $server.WaitForExit(8000)|Out-Null}
}
