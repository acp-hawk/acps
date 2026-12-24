$ErrorActionPreference = 'Stop'

$workerDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$rootDir = Split-Path -Parent $workerDir
$package = Get-Content -Raw (Join-Path $workerDir 'package.json') | ConvertFrom-Json
$failureCount = 0

Write-Host "Face worker consistency check - $env:COMPUTERNAME"

function Write-Check {
    param(
        [string]$Name,
        [bool]$Passed,
        [string]$Details
    )

    if ($Passed) {
        Write-Host "[PASS] $Name - $Details" -ForegroundColor Green
    } else {
        Write-Host "[FAIL] $Name - $Details" -ForegroundColor Red
        $script:failureCount++
    }
}

$nodeCandidates = @(
    (Join-Path $env:LOCALAPPDATA 'Programs\node-v24.18.0\node-v24.18.0-win-x64\node.exe'),
    'C:\Program Files\nodejs\node.exe'
)
$nodeExe = $nodeCandidates | Where-Object { Test-Path $_ } | Select-Object -First 1

if (-not $nodeExe) {
    Write-Check 'Node runtime' $false 'No Node.js executable was found at the paths used by start-face-worker.bat.'
} else {
    $nodeVersionOutput = & $nodeExe --version 2>&1
    $nodeVersionMatch = [regex]::Match(($nodeVersionOutput | Out-String), 'v?(\d+)\.(\d+)\.(\d+)')
    $engineMatch = [regex]::Match($package.engines.node, '>=\s*(\d+)\.(\d+)')
    $nodeVersion = $null
    if ($nodeVersionMatch.Success) {
        $nodeVersion = [version]::new(
            [int]$nodeVersionMatch.Groups[1].Value,
            [int]$nodeVersionMatch.Groups[2].Value,
            [int]$nodeVersionMatch.Groups[3].Value
        )
    }
    $minimumNode = $null
    if ($engineMatch.Success) {
        $minimumNode = [version]::new(
            [int]$engineMatch.Groups[1].Value,
            [int]$engineMatch.Groups[2].Value
        )
    }
    $nodeIsSupported = $nodeVersion -and $minimumNode -and $nodeVersion -ge $minimumNode
    Write-Check 'Node runtime' ([bool]$nodeIsSupported) "$nodeExe $nodeVersion (required $($package.engines.node))"

    if ($nodeIsSupported) {
        $moduleProbe = @'
const Database = require('better-sqlite3');
const sharp = require('sharp');
const fs = require('fs');
const path = require('path');
const db = new Database(':memory:');
db.close();
function packageVersion(name) {
  let directory = path.dirname(require.resolve(name));
  while (directory !== path.dirname(directory)) {
    const packagePath = path.join(directory, 'package.json');
    if (fs.existsSync(packagePath)) {
      const metadata = JSON.parse(fs.readFileSync(packagePath, 'utf8'));
      if (metadata.name === name) return metadata.version;
    }
    directory = path.dirname(directory);
  }
  throw new Error(`Could not find package metadata for ${name}.`);
}
const lock = require('./package-lock.json');
const betterSqlite3Version = packageVersion('better-sqlite3');
const sharpVersion = packageVersion('sharp');
console.log(JSON.stringify({
  abi: process.versions.modules,
  betterSqlite3Loads: typeof Database === 'function',
  sharpLoads: typeof sharp === 'function',
  betterSqlite3Version,
  sharpVersion,
  versionsMatchLock:
    lock.packages['node_modules/better-sqlite3'].version === betterSqlite3Version &&
    lock.packages['node_modules/sharp'].version === sharpVersion
}));
'@
        try {
            $moduleOutput = & $nodeExe -e $moduleProbe 2>&1
            if ($LASTEXITCODE -ne 0) {
                throw ($moduleOutput | Out-String)
            }
            $moduleInfo = ($moduleOutput | Out-String | ConvertFrom-Json)
            $modulesLoad = $moduleInfo.betterSqlite3Loads -and $moduleInfo.sharpLoads -and $moduleInfo.versionsMatchLock
            Write-Check 'Native modules' ([bool]$modulesLoad) "Node ABI $($moduleInfo.abi); better-sqlite3 $($moduleInfo.betterSqlite3Version), sharp $($moduleInfo.sharpVersion); versions match lockfile."
        } catch {
            Write-Check 'Native modules' $false ($_.Exception.Message.Trim())
        }
    } else {
        Write-Check 'Native modules' $false 'Skipped because the selected Node.js runtime does not meet the package requirement.'
    }
}

$lockPath = Join-Path $workerDir 'package-lock.json'
$lockMatches = $false
if ((Test-Path $lockPath) -and $nodeExe) {
    $lockProbe = @'
const pkg = require('./package.json');
const lock = require('./package-lock.json');
const root = lock.packages[''];
const dependenciesMatch = Object.entries(pkg.dependencies)
  .every(([name, version]) => root.dependencies[name] === version);
console.log(JSON.stringify({
  matches: root.engines.node === pkg.engines.node && dependenciesMatch
}));
'@
    try {
        $lockOutput = & $nodeExe -e $lockProbe 2>&1
        if ($LASTEXITCODE -ne 0) {
            throw ($lockOutput | Out-String)
        }
        $lockMatches = [bool](($lockOutput | Out-String | ConvertFrom-Json).matches)
    } catch {
        $lockMatches = $false
    }
}
Write-Check 'Package lock' $lockMatches 'package-lock.json engine and direct dependency declarations match package.json.'

$startupEntry = $null
try {
    $startupEntry = (Get-ItemProperty `
        -Path 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Run' `
        -Name 'UniServerZFaceWorker' `
        -ErrorAction Stop).UniServerZFaceWorker
} catch {
    $startupEntry = $null
}
$launcherPath = Join-Path $workerDir 'start-hidden.vbs'
$batchPath = Join-Path $workerDir 'start-face-worker.bat'
$supervisorPath = Join-Path $workerDir 'run-face-worker-supervisor.ps1'
$launcherCallsBatch = (Test-Path $launcherPath) -and
    (Get-Content -Raw $launcherPath) -match 'start-face-worker\.bat' -and
    (Test-Path $batchPath)
$batchCallsSupervisor = (Test-Path $supervisorPath) -and
    (Get-Content -Raw $batchPath) -match 'run-face-worker-supervisor\.ps1'
$startupIsConfigured = $startupEntry -and
    $startupEntry.IndexOf('start-hidden.vbs', [StringComparison]::OrdinalIgnoreCase) -ge 0 -and
    $launcherCallsBatch -and
    $batchCallsSupervisor
$startupDetails = if ($startupIsConfigured) {
    "$startupEntry -> start-hidden.vbs -> start-face-worker.bat -> run-face-worker-supervisor.ps1"
} else {
    'Login Run entry or the single-instance supervisor launcher chain is missing.'
}
Write-Check 'Login startup' ([bool]$startupIsConfigured) $startupDetails

$portText = '3100'
$portFromEnvironment = -not [string]::IsNullOrWhiteSpace($env:FACE_WORKER_PORT)
if ($portFromEnvironment) { $portText = $env:FACE_WORKER_PORT }
foreach ($envFile in @((Join-Path $rootDir '.env'), (Join-Path $rootDir '.env.local'))) {
    if (-not (Test-Path $envFile)) { continue }
    foreach ($line in Get-Content $envFile) {
        if ($line -match '^\s*FACE_WORKER_PORT\s*=\s*(.*?)\s*$') {
            if ($envFile.EndsWith('.env.local') -or -not $portFromEnvironment) {
                $portText = $Matches[1].Trim().Trim('"').Trim("'")
            }
        }
    }
}
$port = 0
$portIsValid = [int]::TryParse($portText, [ref]$port) -and $port -ge 1 -and $port -le 65535
Write-Check 'Worker port' $portIsValid "Using local health-check port $port."

$health = $null
$stats = $null
if ($portIsValid) {
    try {
        $health = Invoke-RestMethod -Uri "http://127.0.0.1:$port/health" -TimeoutSec 5
        $stats = Invoke-RestMethod -Uri "http://127.0.0.1:$port/stats" -TimeoutSec 5
    } catch {
        $health = $null
        $stats = $null
    }
}
$serviceIsHealthy = $health -and $health.ok -and $health.worker_online -and
    $stats -and $stats.worker_online -and $stats.enabled
if ($serviceIsHealthy) {
    Write-Check 'Worker service' $true "Online; backend=$($health.backend); date_path=$($stats.date_path)."
} else {
    Write-Check 'Worker service' $false "Could not confirm a healthy worker at http://127.0.0.1:$port/health and /stats."
}

try {
    $workerProcesses = @(Get-CimInstance Win32_Process -Filter "Name='node.exe'" |
        Where-Object { $_.CommandLine -match '(?i)(?:^|[\s\\/])worker\.js(?:\s|$)' })
    $workerProcessMatchesRuntime = $workerProcesses.Count -eq 1 -and
        $workerProcesses[0].ExecutablePath -and
        [string]::Equals(
            [IO.Path]::GetFullPath($workerProcesses[0].ExecutablePath),
            [IO.Path]::GetFullPath($nodeExe),
            [StringComparison]::OrdinalIgnoreCase
        )
    $processDetails = if ($workerProcesses.Count -eq 1) {
        "PID $($workerProcesses[0].ProcessId) uses $($workerProcesses[0].ExecutablePath)."
    } else {
        "Found $($workerProcesses.Count) Node processes running worker.js; expected exactly one."
    }
    Write-Check 'Worker process' ([bool]$workerProcessMatchesRuntime) $processDetails
} catch {
    Write-Check 'Worker process' $false "Could not inspect the worker process: $($_.Exception.Message)"
}

if ($serviceIsHealthy) {
    $dbPath = [string]$health.db
    $expectedDateSuffix = [string]$stats.date_path -replace '/', '\'
    $dbPathIsDaily = $dbPath.EndsWith(
        ($expectedDateSuffix + '\faces.db'),
        [StringComparison]::OrdinalIgnoreCase
    )
    $dbExists = $dbPathIsDaily -and (Test-Path -LiteralPath $dbPath -PathType Leaf)
    if (-not $dbExists) {
        Write-Check 'Daily database' $false "Expected existing daily faces.db for $($stats.date_path); worker reports $dbPath."
    } elseif ($nodeExe) {
        $databaseProbe = @'
const Database = require('better-sqlite3');
const db = new Database(process.argv[1], { readonly: true, fileMustExist: true });
const datePath = process.argv[2];
const tables = db.prepare(`SELECT name FROM sqlite_master WHERE type='table'`).all().map(row => row.name);
if (!tables.includes('images') || !tables.includes('faces')) {
  throw new Error('Daily database is missing the images or faces table.');
}
const counts = db.prepare(`
  SELECT
    COUNT(*) AS image_rows,
    COALESCE(SUM(CASE WHEN status='queued' THEN 1 ELSE 0 END), 0) AS queued,
    COALESCE(SUM(CASE WHEN status='processing' THEN 1 ELSE 0 END), 0) AS processing,
    COALESCE(SUM(CASE WHEN status IN ('ok','zero') THEN 1 ELSE 0 END), 0) AS done_today,
    COALESCE(SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END), 0) AS failed_today,
    COALESCE(SUM(face_count), 0) AS detected_today
  FROM images WHERE date_path=?
`).get(datePath);
db.close();
console.log(JSON.stringify({ tables, counts }));
'@
        try {
            $dbOutput = & $nodeExe -e $databaseProbe $dbPath $stats.date_path 2>&1
            if ($LASTEXITCODE -ne 0) {
                throw ($dbOutput | Out-String)
            }
            $databaseInfo = ($dbOutput | Out-String | ConvertFrom-Json)
            $databaseIsUsable = $databaseInfo.tables -contains 'images' -and
                $databaseInfo.tables -contains 'faces' -and
                [int]$databaseInfo.counts.image_rows -ge 0 -and
                [int]$databaseInfo.counts.queued -ge 0 -and
                [int]$databaseInfo.counts.processing -ge 0 -and
                [int]$databaseInfo.counts.done_today -ge 0 -and
                [int]$databaseInfo.counts.failed_today -ge 0 -and
                [int]$databaseInfo.counts.detected_today -ge 0
            $databaseDetails = "Read-only daily schema/counts at $dbPath; images=$($databaseInfo.counts.image_rows), queued=$($databaseInfo.counts.queued), done=$($databaseInfo.counts.done_today), failed=$($databaseInfo.counts.failed_today), faces=$($databaseInfo.counts.detected_today)."
            Write-Check 'Daily database' ([bool]$databaseIsUsable) $databaseDetails
        } catch {
            Write-Check 'Daily database' $false ($_.Exception.Message.Trim())
        }
    } else {
        Write-Check 'Daily database' $false "Database exists at $dbPath, but no supported Node runtime was found to verify it."
    }
}

if ($failureCount -gt 0) {
    Write-Host "`nFace worker check failed: $failureCount check(s) need attention." -ForegroundColor Red
    exit 1
}

Write-Host "`nFace worker check passed. This computer matches the configured runtime, startup, service, and daily database checks." -ForegroundColor Green
exit 0
