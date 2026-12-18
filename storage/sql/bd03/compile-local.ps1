#requires -Version 5.1
[CmdletBinding()]
param(
    [string]$DocsRoot = (Join-Path $PSScriptRoot '..\..\..\..\jds-docs'),
    [string]$OutputDirectory,
    [string]$TargetConfig = (Join-Path $PSScriptRoot 'installation-policy.json'),
    [string]$Php = 'php',
    [switch]$RunOfflineTests
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$docs = (Resolve-Path -LiteralPath $DocsRoot).Path
$target = (Resolve-Path -LiteralPath $TargetConfig).Path
$source = Join-Path $docs '05-modernizacion\fase-03.3\evidencia'
if (-not $OutputDirectory) {
    $private = Join-Path (Split-Path $docs -Parent) 'respaldos-privados'
    $OutputDirectory = Join-Path $private ('bd03-compilado-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + [guid]::NewGuid().ToString('N').Substring(0,8))
}
$out = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputDirectory)
if (Test-Path -LiteralPath $out) { throw 'Output directory must be new.' }
$parent = Split-Path $out -Parent
[void][IO.Directory]::CreateDirectory($parent)
$stage = Join-Path $parent ('bd03-stage-' + [guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($stage)
$utf8 = [Text.UTF8Encoding]::new($false, $true)
# Pins are identical to compile.php. Never derive an expected digest from local bytes.
$files = @(
    @{ Name='bd03-jds_carwash_test-tablas-ddl-sanitizadas-2026-12-09.json'; Blob='ef9dbac292e4bf06ddf63632311b9918470c5df1'; Sha='0d00b4475ea7300e800d08a87e2c413acc6d1964cdc5e14e30fdbb0427c6dd3c' },
    @{ Name='bd03-auth-schema-reference-sanitized-2026-12-07.json'; Blob='992a9f53a0c8f9082a2638a6345e92e8540319c2'; Sha=$null },
    @{ Name='bd03-jds_carwash_test-estructura-sanitizada-2026-12-07.json'; Blob='fcd3f00a425bca19e4ae86534b417f9792f5e4c7'; Sha=$null },
    @{ Name='bd03-candidatos-programables-sanitizados-v2-2026-12-09.json'; Blob=$null; Sha='9505404b576726bc8432214bedf79372733943f29854f6f567f071af15c898dc' },
    @{ Name='bd03-suplemento-2-objetos-SEG-COORD-019-2026-12-09.json'; Blob=$null; Sha='8eed86f92048e1aa8d3f36bd357a11977470e514b0312c399f4b9260a5d4ba0b' }
)
function Get-ByteDigest([byte[]]$Bytes, [string]$Algorithm) {
    $hasher = if ($Algorithm -eq 'SHA1') { [Security.Cryptography.SHA1]::Create() } else { [Security.Cryptography.SHA256]::Create() }
    try { return ([BitConverter]::ToString($hasher.ComputeHash($Bytes))).Replace('-','').ToLowerInvariant() }
    finally { $hasher.Dispose() }
}
function Get-BlobDigest([byte[]]$Bytes) {
    $header = [Text.Encoding]::ASCII.GetBytes(('blob ' + $Bytes.Length + [char]0))
    $buffer = [byte[]]::new($header.Length + $Bytes.Length)
    [Array]::Copy($header, 0, $buffer, 0, $header.Length)
    [Array]::Copy($Bytes, 0, $buffer, $header.Length, $Bytes.Length)
    return (Get-ByteDigest $buffer 'SHA1')
}
try {
    $verified = @()
    foreach ($file in $files) {
        $raw = [IO.File]::ReadAllBytes((Join-Path $source $file.Name))
        $lf = $utf8.GetString($raw).Replace(([string][char]13 + [char]10), [string][char]10)
        $found = $false
        foreach ($mode in @('original','LF','CRLF')) {
            [byte[]]$candidate = $raw
            if ($mode -eq 'LF') { $candidate = $utf8.GetBytes($lf) }
            if ($mode -eq 'CRLF') { $candidate = $utf8.GetBytes($lf.Replace([string][char]10, ([string][char]13 + [char]10))) }
            $sha = Get-ByteDigest $candidate 'SHA256'
            $blob = Get-BlobDigest $candidate
            if (($null -eq $file.Sha -or $sha -ceq $file.Sha) -and ($null -eq $file.Blob -or $blob -ceq $file.Blob)) {
                $path = Join-Path $stage $file.Name
                [IO.File]::WriteAllBytes($path, $candidate)
                $verified += $path
                Write-Host ("OK [{0}] {1} SHA256={2}" -f $mode,$file.Name,$sha)
                $found = $true
                break
            }
        }
        if (-not $found) { throw ("No pinned byte representation matches: " + $file.Name) }
    }
    if ($RunOfflineTests) {
        & $Php (Join-Path $PSScriptRoot 'test-compile-offline.php') $stage $target
        if ($LASTEXITCODE -ne 0) { throw "Offline compiler tests failed: $LASTEXITCODE" }
        & $Php (Join-Path $PSScriptRoot 'test-offline.php')
        if ($LASTEXITCODE -ne 0) { throw "Existing offline suite failed: $LASTEXITCODE" }
    }
    & $Php (Join-Path $PSScriptRoot 'compile.php') $verified[0] $verified[1] $verified[2] $out $verified[3] ($files[3].Sha) $verified[4] ($files[4].Sha) '--target-config' $target
    if ($LASTEXITCODE -ne 0) { throw "BD-03 compilation failed: $LASTEXITCODE" }
    $manifestPath = Join-Path $out 'manifest.json'
    $manifest = [IO.File]::ReadAllText($manifestPath, $utf8) | ConvertFrom-Json
    if ($manifest.status -cne 'BLOCKED_NOT_INSTALLABLE') { throw 'Unexpected manifest status; do not install.' }
    $digest = (Get-FileHash -LiteralPath $manifestPath -Algorithm SHA256).Hash.ToLowerInvariant()
    $plan = & $Php (Join-Path $PSScriptRoot 'plan.php') $out $digest
    if ($LASTEXITCODE -ne 0) { throw "Offline plan failed: $LASTEXITCODE" }
    [IO.File]::WriteAllText((Join-Path $out 'plan.json'), ($plan -join [Environment]::NewLine), $utf8)
    Write-Host "Manifest SHA256: $digest"
    Write-Host "Output: $out"
    Write-Host "Status: $($manifest.status)"
    Write-Host 'Pending objects:'
    $manifest.missing_templates | ForEach-Object { Write-Host ("  {0}:{1}" -f $_.type,$_.name) }
    Write-Host 'Blockers:'
    $manifest.blockers | ForEach-Object { Write-Host "  $_" }
    Write-Host 'No SQL was executed. Installation remains blocked.'
}
finally {
    # Remove only the unique staging directory created by this invocation.
    Remove-Item -LiteralPath $stage -Recurse -Force
}
