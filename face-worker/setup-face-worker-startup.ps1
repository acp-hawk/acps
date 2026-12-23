$ErrorActionPreference = 'Stop'

$workerDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$rootDir = Split-Path -Parent $workerDir
$launcherPath = Join-Path $workerDir 'start-hidden.vbs'
$batchPath = Join-Path $workerDir 'start-face-worker.bat'
$runKey = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Run'
$runName = 'UniServerZFaceWorker'

foreach ($requiredPath in @($launcherPath, $batchPath)) {
    if (-not (Test-Path -LiteralPath $requiredPath -PathType Leaf)) {
        throw "Required startup file is missing: $requiredPath"
    }
}

$wscriptPath = Join-Path $env:SystemRoot 'System32\wscript.exe'
if (-not (Test-Path -LiteralPath $wscriptPath -PathType Leaf)) {
    throw "Windows Script Host was not found at $wscriptPath"
}

$startupCommand = '"{0}" //B "{1}"' -f $wscriptPath, $launcherPath
New-ItemProperty -Path $runKey -Name $runName -Value $startupCommand -PropertyType String -Force | Out-Null
Write-Host "Registered current-user login startup: $startupCommand"

$portText = '3100'
if (-not [string]::IsNullOrWhiteSpace($env:FACE_WORKER_PORT)) {
    $portText = $env:FACE_WORKER_PORT
}
foreach ($envFile in @((Join-Path $rootDir '.env'), (Join-Path $rootDir '.env.local'))) {
    if (-not (Test-Path $envFile)) { continue }
    foreach ($line in Get-Content $envFile) {
        if ($line -match '^\s*FACE_WORKER_PORT\s*=\s*(.*?)\s*$') {
            $portText = $Matches[1].Trim().Trim('"').Trim("'")
        }
    }
}
$port = 0
if (-not [int]::TryParse($portText, [ref]$port) -or $port -lt 1 -or $port -gt 65535) {
    throw "FACE_WORKER_PORT must be a valid TCP port; found '$portText'."
}

$workerProcesses = @(Get-CimInstance Win32_Process -Filter "Name='node.exe'" |
    Where-Object { $_.CommandLine -match '(?i)(?:^|[\s\\/])worker\.js(?:\s|$)' })
if ($workerProcesses.Count -gt 1) {
    throw "Found $($workerProcesses.Count) Node processes running worker.js. Stop and investigate duplicate workers before setup."
}

$alreadyHealthy = $false
try {
    $health = Invoke-RestMethod -Uri "http://127.0.0.1:$port/health" -TimeoutSec 3
    $alreadyHealthy = $health.ok -and $health.worker_online
} catch {
    $alreadyHealthy = $false
}

if ($alreadyHealthy) {
    Write-Host "The face worker is already healthy at http://127.0.0.1:$port; leaving the running process unchanged."
} elseif ($workerProcesses.Count -eq 1) {
    throw "A worker.js process (PID $($workerProcesses[0].ProcessId)) exists but the health endpoint is not responding. Check face-worker.log before starting another copy."
} else {
    Start-Process -FilePath $wscriptPath -ArgumentList @('//B', "`"$launcherPath`"") -WindowStyle Hidden
    Write-Host 'Started the hidden face-worker launcher.'

    $deadline = (Get-Date).AddSeconds(60)
    do {
        Start-Sleep -Seconds 2
        try {
            $health = Invoke-RestMethod -Uri "http://127.0.0.1:$port/health" -TimeoutSec 3
            $alreadyHealthy = $health.ok -and $health.worker_online
        } catch {
            $alreadyHealthy = $false
        }
    } while (-not $alreadyHealthy -and (Get-Date) -lt $deadline)

    if (-not $alreadyHealthy) {
        throw "The worker did not become healthy within 60 seconds. Review $(Join-Path $workerDir 'face-worker.log')."
    }
}

Write-Host "Worker health check passed: $($health.db)"
Write-Host 'Run npm run check to verify the startup entry, runtime, native modules, worker process, and daily database.'
