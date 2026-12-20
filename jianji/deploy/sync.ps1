# 把本地源码同步到服务器 /opt/zhenyin/src（保留服务器上的 node_modules 与字体）
param([string]$HostAlias = "zhenyin")
$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $PSScriptRoot
$tmp = Join-Path $env:TEMP "zhenyin-src.tgz"
if (Test-Path $tmp) { Remove-Item $tmp -Force }
Push-Location $root
try {
  & tar -czf $tmp --exclude=node_modules --exclude=dist --exclude=.data --exclude=test-results --exclude=*.otf --exclude=docs --exclude=film/out .
  if ($LASTEXITCODE -ne 0) { throw "tar 打包失败" }
} finally { Pop-Location }
& scp -q -o BatchMode=yes $tmp "${HostAlias}:/tmp/zhenyin-src.tgz"
if ($LASTEXITCODE -ne 0) { throw "scp 上传失败" }
# 远程命令里不能出现双引号：Windows PowerShell 5.1 传参会把它吞掉
& ssh -o BatchMode=yes $HostAlias 'rm -rf /tmp/zy && mkdir -p /tmp/zy && tar -xzf /tmp/zhenyin-src.tgz -C /tmp/zy ./deploy/remote-sync.sh && sed -i ''s/\r$//'' /tmp/zy/deploy/remote-sync.sh && bash /tmp/zy/deploy/remote-sync.sh'
if ($LASTEXITCODE -ne 0) { throw "远程解包失败" }
