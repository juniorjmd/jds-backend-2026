#requires -Version 5.1
[CmdletBinding()]
param(
    [string]$CompiledDirectory,
    [string]$ManifestSha256,
    [string]$HistoricalDump,
    [string]$DocsRoot = (Join-Path $PSScriptRoot '..\..\..\..\jds-docs'),
    [string]$Php = 'php',
    [string]$DbaUser = 'root'
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
if (-not $CompiledDirectory) {
    $docs = (Resolve-Path -LiteralPath $DocsRoot).Path
    $private = Join-Path (Split-Path $docs -Parent) 'respaldos-privados'
    $CompiledDirectory = Join-Path $private ('bd03-qa-install-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + [guid]::NewGuid().ToString('N').Substring(0,8))
    & (Join-Path $PSScriptRoot 'compile-local.ps1') -DocsRoot $docs -OutputDirectory $CompiledDirectory -Php $Php
    $ManifestSha256 = (Get-FileHash -LiteralPath (Join-Path $CompiledDirectory 'manifest.json') -Algorithm SHA256).Hash.ToLowerInvariant()
} elseif ($ManifestSha256 -notmatch '^[a-fA-F0-9]{64}$') {
    throw 'Supply the independently recorded manifest SHA256 with an existing compiled directory.'
}
$CompiledDirectory = (Resolve-Path -LiteralPath $CompiledDirectory).Path
$actual = (Get-FileHash -LiteralPath (Join-Path $CompiledDirectory 'manifest.json') -Algorithm SHA256).Hash.ToLowerInvariant()
if ($actual -cne $ManifestSha256.ToLowerInvariant()) { throw 'Manifest hash mismatch.' }
if (-not $HistoricalDump) {
    $privateRoot = Join-Path $PSScriptRoot '..\..\..\..\respaldos-privados'
    $HistoricalDump = Join-Path $privateRoot 'jds-docs\miscelaneo\exportes\backend\dumps\jds_carwash_20260410_202826.sql'
}
$HistoricalDump = (Resolve-Path -LiteralPath $HistoricalDump).Path
$expectedDump = 'b95c15fcd03451c0d7c0126f01ac8e441925943ba75b5f72706fdc7865b8f210'
if ((Get-FileHash -LiteralPath $HistoricalDump -Algorithm SHA256).Hash.ToLowerInvariant() -cne $expectedDump) {
    throw 'Historical backup SHA256 mismatch; no database changes.'
}
Write-Host 'Historical backup SHA256 verified.'
& $Php (Join-Path $PSScriptRoot 'test-qa-historical-catalog.php')
if ($LASTEXITCODE -ne 0) { throw 'Historical catalog regression failed; no database changes.' }
& $Php -l (Join-Path $PSScriptRoot 'install-qa-local.php')
if ($LASTEXITCODE -ne 0) { throw 'PHP installer syntax check failed.' }

function Convert-LocalSecret([Security.SecureString]$value) {
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($value)
    try { return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
}
Write-Host 'LOCAL QA ONLY: source jds_carwash_test (read only), destination jds_carwash_ux (empty).'
Write-Host 'The official signed BD-03 release remains blocked. Stop any concurrent installations.'
$names = @('JDS_QA_DBA_USER','JDS_QA_DBA_PASSWORD','JDS_QA_LOGIN_PASSWORD')
$previous = @{}
foreach ($name in $names) { $previous[$name] = [Environment]::GetEnvironmentVariable($name,'Process') }
try {
    $dbaSecret = Read-Host "Local MariaDB password for $DbaUser" -AsSecureString
    $qaSecret = Read-Host 'Password for qa_ux_admin (minimum 12 characters)' -AsSecureString
    if ($qaSecret.Length -lt 12) { throw 'QA password must have at least 12 characters.' }
    $env:JDS_QA_DBA_USER = $DbaUser
    $dbaPlain = Convert-LocalSecret $dbaSecret
    # PHP interprets an absent password variable as empty for a local DBA.
    [Environment]::SetEnvironmentVariable('JDS_QA_DBA_PASSWORD', $dbaPlain, 'Process')
    $dbaPlain = $null
    $env:JDS_QA_LOGIN_PASSWORD = Convert-LocalSecret $qaSecret
    & $Php (Join-Path $PSScriptRoot 'install-qa-local.php') $CompiledDirectory $actual $HistoricalDump
    if ($LASTEXITCODE -ne 0) { throw "QA installation stopped (exit $LASTEXITCODE). Do not retry after partial DDL; preserve target and inspect error." }
} finally {
    foreach ($name in $names) { [Environment]::SetEnvironmentVariable($name,$previous[$name],'Process') }
    if (Get-Variable dbaSecret -ErrorAction SilentlyContinue) { $dbaSecret.Dispose() }
    if (Get-Variable qaSecret -ErrorAction SilentlyContinue) { $qaSecret.Dispose() }
}
