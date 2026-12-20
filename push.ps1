# Push a local script/config to the server (LF, no BOM), optionally run it.
#   .\push.ps1 -Local server\01-prepare.sh -Remote /opt/jdy2/bin/01-prepare.sh [-Run] [-ScriptArgs "..."]
# Only /opt/jdy2/ or /tmp/jdy2-* remote paths are allowed (red line: never touch the 5173 instance).
param(
  [Parameter(Mandatory=$true)][string]$Local,
  [Parameter(Mandatory=$true)][string]$Remote,
  [switch]$Run,
  [switch]$Binary,        # push the bytes as they are (no BOM stripping, no CRLF -> LF, no UTF-8 check)
  [string]$ScriptArgs = "",
  [int]$Retries = 6
)
$ErrorActionPreference = 'Continue'
if ($Remote -notmatch '^(/opt/jdy2/|/tmp/jdy2-)') { throw "RED LINE: remote path must be under /opt/jdy2/ or /tmp/jdy2-*, refused: $Remote" }
. "$PSScriptRoot\target.ps1"   # $h, $sshOpts (dev server by default; $env:JDY2_TARGET = 'old' for 114.66.45.215)
if (-not (Test-Path $Local)) { throw "local file missing: $Local" }; $Local = (Resolve-Path $Local).Path
$bytes = [IO.File]::ReadAllBytes($Local)
# 2026-12: work on raw bytes, never decode/re-encode. The old code decoded as UTF-8 and encoded again; a file an editor had
# saved as GBK came out with U+FFFD in place of each Chinese character, and a comment that lost its line break swallowed the
# next line of PHP (this is how bridge-service's rate limiters disappeared on the server). Now: strip a UTF-8 BOM, turn
# CRLF into LF byte by byte, and refuse to push a file that is not valid UTF-8 (fix its encoding first; -Binary skips both).
if (-not $Binary) {
  try { [void](New-Object Text.UTF8Encoding($false, $true)).GetString($bytes) }
  catch { throw "not valid UTF-8, refused (re-save the file as UTF-8, or use -Binary for a binary file): $Local" }
  $start = 0
  if ($bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF) { $start = 3 }
  $ms = New-Object IO.MemoryStream
  for ($i = $start; $i -lt $bytes.Length; $i++) {
    if ($bytes[$i] -eq 13 -and ($i + 1) -lt $bytes.Length -and $bytes[$i + 1] -eq 10) { continue }
    $ms.WriteByte($bytes[$i])
  }
  $clean = $ms.ToArray()
} else {
  $clean = $bytes
}
$b64   = [Convert]::ToBase64String($clean)
$md5   = ([Security.Cryptography.MD5]::Create().ComputeHash($clean) | ForEach-Object { $_.ToString('x2') }) -join ''
$dir   = Split-Path $Remote -Parent
$dir   = $dir.Replace('\','/')
# umask 022 + explicit chmod/chown: files land as root:root 644 (scripts 755 below), never group/world writable
$cmd   = "umask 022 && mkdir -p '$dir' && base64 -di > '$Remote' && chown root:root '$Remote' && chmod 644 '$Remote' && md5sum '$Remote'"
# .sh 一律给执行位：cron 直接执行 /opt/jdy2/bin/update.sh，丢了 +x 就是每天「Permission denied」（2026-10-17 ~ 10-20 真发生过）
if ($Remote -match '\.sh$') { $cmd += " && chmod 755 '$Remote'" }
if ($Run) { $cmd += " && bash '$Remote' $ScriptArgs" }
for ($i = 1; $i -le $Retries; $i++) {
  try { $out = ($b64 | ssh @sshOpts $h "( $cmd ) 2>&1" 2>&1 | Out-String) } catch { $out = $_.Exception.Message }
  if ($out -match $md5) { Write-Output $out; exit 0 }
  Write-Output "RETRY $i : $($out.Substring(0, [Math]::Min(300, $out.Length)))"
  Start-Sleep -Seconds 3
}
exit 1


