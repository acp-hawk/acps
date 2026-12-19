[CmdletBinding()]
param(
    [Parameter(Mandatory = $true, Position = 0)]
    [ValidateScript({ Test-Path -LiteralPath $_ -PathType Leaf })]
    [string]$Photo,

    [Parameter(Mandatory = $true, Position = 1)]
    [ValidatePattern('^[^\s@]+@[^\s@]+\.[^\s@]+$')]
    [string]$Email,

    [switch]$OverwriteOriginal,

    [string]$ExifToolPath
)

$exifToolSource = $null
if ($ExifToolPath) {
    if (-not (Test-Path -LiteralPath $ExifToolPath -PathType Leaf)) {
        throw "The supplied ExifTool path does not exist: $ExifToolPath"
    }
    $exifToolSource = (Resolve-Path -LiteralPath $ExifToolPath).Path
} else {
    $exifTool = Get-Command exiftool.exe, exiftool -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($exifTool) {
        $exifToolSource = $exifTool.Source
    } else {
        $knownPath = 'C:\CPS\ExifTool\ExifTool.exe'
        if (Test-Path -LiteralPath $knownPath -PathType Leaf) {
            $exifToolSource = $knownPath
        }
    }
}

if (-not $exifToolSource) {
    throw "ExifTool was not found. Add it to PATH or pass -ExifToolPath 'C:\path\to\ExifTool.exe'."
}

$photoPath = (Resolve-Path -LiteralPath $Photo).Path
$arguments = @(
    '-EXIF:UserComment=' + $Email
)

if ($OverwriteOriginal) {
    $arguments += '-overwrite_original'
}

$arguments += $photoPath

& $exifToolSource @arguments
if ($LASTEXITCODE -ne 0) {
    throw "ExifTool failed with exit code $LASTEXITCODE."
}

Write-Host "Set EXIF UserComment for '$photoPath' to '$Email'."
Write-Host "Darkroom field: %Photo.User Comment%"
