# ERP Pilot queue supervisor for Windows Task Scheduler.
# The named mutex prevents a second copy of this supervisor from launching another worker.
$ErrorActionPreference = 'Continue'
$projectRoot = Split-Path -Parent $PSScriptRoot
$php = 'C:\php83\php.exe'
$log = Join-Path $projectRoot 'storage\logs\queue-supervisor.log'
$created = $false
$mutex = [System.Threading.Mutex]::new($true, 'Global\ERP-Pilot-Queue-Supervisor', [ref]$created)
if (-not $created) { exit 0 }
try {
    if (-not (Test-Path -LiteralPath $php -PathType Leaf)) { throw 'PHP executable was not found.' }
    while ($true) {
        Set-Location -LiteralPath $projectRoot
        Add-Content -LiteralPath $log -Value "$(Get-Date -Format o) Starting database queue worker."
        & $php artisan queue:work database --queue=default --sleep=3 --tries=3 --backoff=10 --timeout=300 --max-time=3600 --max-jobs=500 --memory=256 --no-ansi --no-interaction 2>&1 |
            ForEach-Object { Add-Content -LiteralPath $log -Value "$(Get-Date -Format o) $_" }
        $code = $LASTEXITCODE
        Add-Content -LiteralPath $log -Value "$(Get-Date -Format o) Worker exited with code $code; restarting in 5 seconds."
        Start-Sleep -Seconds 5
    }
} finally {
    $mutex.ReleaseMutex()
    $mutex.Dispose()
}
