[CmdletBinding()]
param(
    [ValidateSet('Unit', 'Feature')]
    [string] $Suite,
    [ValidateNotNullOrEmpty()]
    [string] $Filter,
    [switch] $OpenReport
)

$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $false
$root = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$compose = @('compose', '--project-directory', $root, '-f', (Join-Path $root 'compose.dev.yaml'))
$report = Join-Path $root 'GAM-Backend\coverage'
$html = Join-Path $report 'html\index.html'
$metadata = Join-Path $report 'metadata.json'

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) { throw 'Docker no esta disponible.' }
docker info --format '{{.ServerVersion}}'
if ($LASTEXITCODE -ne 0) { throw 'El motor Docker no responde.' }
$running = @(docker @compose ps --status running --services)
if ($LASTEXITCODE -ne 0 -or 'api' -notin $running -or 'postgres' -notin $running) {
    throw 'Los servicios api y postgres de GAM deben estar levantados.'
}

New-Item -ItemType Directory -Path $report -Force | Out-Null
$phpunit = @()
if ($Suite) { $phpunit += @('--testsuite', $Suite) }
if ($Filter) { $phpunit += @('--filter', $Filter) }
$started = [DateTime]::UtcNow
docker @compose run --rm --no-deps -T -e XDEBUG_MODE=off api php scripts/coverage.php @phpunit
$code = $LASTEXITCODE

Write-Host "Informes: $report"
if ((Test-Path -LiteralPath $metadata) -and (Get-Item -LiteralPath $metadata).LastWriteTimeUtc -ge $started) {
    Write-Host "Trazabilidad: $metadata"
}
if ((Test-Path -LiteralPath $html) -and (Get-Item -LiteralPath $html).LastWriteTimeUtc -ge $started) {
    Write-Host "HTML: $html"
    if ($OpenReport) {
        try { Invoke-Item -LiteralPath $html } catch { Write-Warning 'No se pudo abrir el informe HTML.' }
    }
} else {
    Write-Warning 'Esta ejecucion no genero un informe HTML nuevo.'
}
if ($code -ne 0) { Write-Warning "La cobertura termino con errores (codigo $code)." }
exit $code
