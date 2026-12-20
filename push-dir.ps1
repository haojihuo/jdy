# Push a local directory to the server as a tarball and unpack it in place (rsync-like, deletes nothing).
#   .\push-dir.ps1 -Local overlay      -Remote /opt/jdy2/overlay
#   .\push-dir.ps1 -Local ai-service   -Remote /opt/jdy2/ai-service -Exclude vendor,node_modules,.env,storage,.git
# Only /opt/jdy2/ or /tmp/jdy2-* remote paths are allowed (red line: never touch the 5173 instance).
# The tarball is written to %TEMP% only; nothing is written to C:\ outside %TEMP%.
param(
  [Parameter(Mandatory=$true)][string]$Local,
  [Parameter(Mandatory=$true)][string]$Remote,
  [string[]]$Exclude = @(),
  [switch]$Mirror,        # rsync --delete inside the target (still never touches anything outside $Remote)
  [int]$Retries = 4
)
$ErrorActionPreference = 'Stop'
if ($Remote -notmatch '^(/opt/jdy2/|/tmp/jdy2-)') { throw "RED LINE: remote path must be under /opt/jdy2/ or /tmp/jdy2-*, refused: $Remote" }
. "$PSScriptRoot\target.ps1"   # $h, $sshOpts, $scpOpts (dev server by default; $env:JDY2_TARGET = 'old' for 114.66.45.215)
if (-not (Test-Path $Local -PathType Container)) { throw "local dir missing: $Local" }
$Local = (Resolve-Path $Local).Path
$name = Split-Path $Local -Leaf
$stamp = Get-Date -Format 'yyyyMMddHHmmss'
$tgz = Join-Path $env:TEMP "jdy2-push-$name-$stamp.tgz"
$remoteTgz = "/tmp/jdy2-push-$name-$stamp.tgz"

$args = @('-czf', $tgz, '-C', (Split-Path $Local -Parent))
foreach ($e in @('.git', '.DS_Store', 'Thumbs.db') + $Exclude) { $args += "--exclude=$name/$e"; $args += "--exclude=$e" }
$args += $name
& tar @args
if ($LASTEXITCODE -ne 0) { throw "tar failed" }
$size = [Math]::Round((Get-Item $tgz).Length / 1MB, 2)
Write-Host "tarball $tgz ($size MB)"

$md5 = (Get-FileHash $tgz -Algorithm MD5).Hash.ToLower()
$del = if ($Mirror) { '--delete' } else { '' }
$excl = ($Exclude | ForEach-Object { "--exclude='$_'" }) -join ' '
# 2026-12: do not carry owner / permissions from the Windows tarball to the server. A tarball made on Windows records every
# directory as 777 and every file as 666; unpacked by root with plain `tar -x` + `rsync -a` that is exactly what the code
# directories on the server ended up as. Now: unpack under umask 022 without the stored owner/mode, and let rsync copy
# content and timestamps only (-rlt), stripping group/world write. The tarball itself is a binary stream end to end
# (scp + md5 check); no text conversion is done on any file in it.
$cmd = "set -e; umask 022; echo '$md5  $remoteTgz' | md5sum -c --quiet && rm -rf /tmp/jdy2-unpack-$stamp && mkdir -p /tmp/jdy2-unpack-$stamp '$Remote' && tar --no-same-owner --no-same-permissions -xzf '$remoteTgz' -C /tmp/jdy2-unpack-$stamp && rsync -rlt --chmod=Dgo-w,Fgo-w $del $excl /tmp/jdy2-unpack-$stamp/$name/ '$Remote'/ && rm -rf /tmp/jdy2-unpack-$stamp '$remoteTgz' && echo PUSHED-$md5 && find '$Remote' -type f | wc -l"

for ($i = 1; $i -le $Retries; $i++) {
  $ErrorActionPreference = 'Continue'
  scp @scpOpts -q $tgz "${h}:$remoteTgz" 2>&1 | Out-Null
  $out = (ssh @sshOpts $h "( $cmd ) 2>&1" 2>&1 | Out-String)
  if ($out -match "PUSHED-$md5") { Write-Output $out; Remove-Item $tgz -Force; exit 0 }
  Write-Output "RETRY $i : $($out.Substring(0, [Math]::Min(300, $out.Length)))"
  Start-Sleep -Seconds 3
}
Remove-Item $tgz -Force -ErrorAction SilentlyContinue
exit 1
