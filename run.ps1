# Run a bash snippet on the server via stdin (nothing written to disk), with retries.
#   .\run.ps1 -Cmd "ls /opt/jdy2"
#   .\run.ps1 -File server\xxx.sh
param(
  [string]$Cmd = "",
  [string]$File = "",
  [int]$Retries = 6
)
$ErrorActionPreference = 'Continue'
. "$PSScriptRoot\target.ps1"   # $h, $sshOpts (dev server by default; $env:JDY2_TARGET = 'old' for 114.66.45.215)
if ($File -ne "") { $File = (Resolve-Path $File).Path;
  $bytes = [IO.File]::ReadAllBytes($File)
  $Cmd = [Text.Encoding]::UTF8.GetString($bytes).TrimStart([char]0xFEFF).Replace("`r`n","`n").Replace("`r","`n")
}
if ($Cmd -eq "") { throw "need -Cmd or -File" }
$b64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($Cmd))
for ($i = 1; $i -le $Retries; $i++) {
  try { $out = ($b64 | ssh @sshOpts $h "base64 -di | bash 2>&1" 2>&1 | Out-String) } catch { $out = $_.Exception.Message }
  # ssh's own exit code 255 = the connection failed; the text match is kept for the old server, where a
  # dropped connection sometimes ends with exit code 0 and only the message tells
  if ($LASTEXITCODE -ne 255 -and $out -notmatch 'Connection closed by|Connection reset|Connection timed out|kex_exchange_identification') { Write-Output $out; exit 0 }
  Write-Output "RETRY $i"
  Start-Sleep -Seconds 3
}
exit 1


