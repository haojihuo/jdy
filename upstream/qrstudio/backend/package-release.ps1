$ErrorActionPreference = "Stop"

# Run from the backend directory regardless of the current directory.
Set-Location $PSScriptRoot

$commit = (git rev-parse --short HEAD).Trim()
if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($commit)) {
    throw "Unable to read the Git commit hash. Run this inside a Git repository."
}

$time = Get-Date -Format "yyyyMMdd-HHmmss"

# Build with the repository Maven Wrapper.
& .\mvnw.cmd clean -DskipTests package
if ($LASTEXITCODE -ne 0) {
    throw "Maven build failed."
}

$targetDir = Join-Path $PSScriptRoot "target"
$sourceJar = Get-ChildItem -Path $targetDir -Filter "*.jar" -File |
    Where-Object { $_.Name -notlike "*.original" } |
    Sort-Object LastWriteTime -Descending |
    Select-Object -First 1

if ($null -eq $sourceJar) {
    throw "No packaged JAR file was found."
}

$releaseDir = Join-Path $targetDir "releases"
New-Item -ItemType Directory -Force -Path $releaseDir | Out-Null

$releaseName = "qrstudio-$time-$commit.jar"
$releaseJar = Join-Path $releaseDir $releaseName
Copy-Item -LiteralPath $sourceJar.FullName -Destination $releaseJar -Force

Write-Host "Build complete: $releaseJar"
