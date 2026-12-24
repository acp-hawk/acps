$ErrorActionPreference = 'Stop'

$workerDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$logPath = Join-Path $workerDir 'face-worker.log'
$lockPath = Join-Path $workerDir '.face-worker-supervisor.lock'

try {
    $lockStream = [System.IO.File]::Open(
        $lockPath,
        [System.IO.FileMode]::OpenOrCreate,
        [System.IO.FileAccess]::ReadWrite,
        [System.IO.FileShare]::None
    )
} catch [System.IO.IOException] {
    if (($_.Exception.HResult -band 0xFFFF) -eq 32) {
        Add-Content -LiteralPath $logPath -Value "[$(Get-Date -Format s)] Another face-worker supervisor already owns the lock; exiting."
        exit 0
    }
    throw
}

try {
    $nodeExe = Join-Path $env:LOCALAPPDATA 'Programs\node-v24.18.0\node-v24.18.0-win-x64\node.exe'
    if (-not (Test-Path -LiteralPath $nodeExe -PathType Leaf)) {
        $nodeExe = 'C:\Program Files\nodejs\node.exe'
    }
    if (-not (Test-Path -LiteralPath $nodeExe -PathType Leaf)) {
        Add-Content -LiteralPath $logPath -Value "[$(Get-Date -Format s)] No supported Node.js executable found."
        exit 1
    }

    Add-Content -LiteralPath $logPath -Value "[$(Get-Date -Format s)] Face-worker supervisor started."
    while ($true) {
        & $nodeExe (Join-Path $workerDir 'worker.js') *>> $logPath
        $exitCode = $LASTEXITCODE
        Add-Content -LiteralPath $logPath -Value "[$(Get-Date -Format s)] Face worker exited with code $exitCode."

        if ($exitCode -eq 98) {
            Add-Content -LiteralPath $logPath -Value "[$(Get-Date -Format s)] Another process owns the face-worker port; stopping this supervisor."
            break
        }

        Add-Content -LiteralPath $logPath -Value "[$(Get-Date -Format s)] Restarting face worker in 5 seconds."
        Start-Sleep -Seconds 5
    }
} finally {
    $lockStream.Dispose()
}