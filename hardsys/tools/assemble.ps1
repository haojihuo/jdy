# 装配一个写死系统工作区：base-kit + 业务目录 → 可部署目录（vendor、前端产物、bootstrap/cache 全部就绪）。
#   .\assemble.ps1 -Source ..\samples\safety                      # 输出到 ..\build\safety
#   .\assemble.ps1 -Source ..\samples\safety -Push                # 并推到 /opt/jdy2/hardsys/workspaces/safety
#   .\assemble.ps1 -Source ..\samples\safety -SkipTests
# 步骤：ai-locked 校验 → 复制 base-kit → 叠业务 → composer install(dev) → phpunit → composer --no-dev → pnpm build → 清理 → (push)
param(
  [Parameter(Mandatory = $true)][string]$Source,
  [string]$Out = '',
  [switch]$Push,
  [switch]$SkipTests,
  [switch]$SkipWeb
)
$ErrorActionPreference = 'Stop'
$php = 'D:\phpEnv\phpEnv\php\php-8.2\php.exe'
$composer = 'D:\phpEnv\phpEnv\tools\Composer\composer.bat'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$baseKit = Resolve-Path (Join-Path $here '..\base-kit')
$Source = (Resolve-Path $Source).Path

$manifest = Get-Content (Join-Path $Source 'hardsys.json') -Raw -Encoding utf8 | ConvertFrom-Json
$slug = [string]$manifest.slug
if ($slug -notmatch '^[a-z][a-z0-9-]{1,19}$') { throw "hardsys.json slug 不合法：$slug" }
if ($Out -eq '') { $Out = Join-Path $here "..\build\$slug" }
New-Item -ItemType Directory -Force -Path (Split-Path $Out -Parent) | Out-Null
$Out = Join-Path (Resolve-Path (Split-Path $Out -Parent)).Path (Split-Path $Out -Leaf)
Write-Host "== 装配 $slug  base-kit=$baseKit  source=$Source  out=$Out"

# 1. ai-locked：业务目录里不许出现锁定文件
$locked = (Get-Content (Join-Path $baseKit 'ai-locked.json') -Raw -Encoding utf8 | ConvertFrom-Json).locked
function Test-GlobMatch([string]$rel, [string]$glob) {
  $re = '^' + [regex]::Escape($glob).Replace('\*\*/', '(.*/)?').Replace('\*\*', '.*').Replace('\*', '[^/]*') + '$'
  return $rel -match $re
}
$violations = @()
Get-ChildItem $Source -Recurse -File | ForEach-Object {
  $rel = $_.FullName.Substring($Source.Length + 1).Replace('\', '/')
  foreach ($g in $locked) { if (Test-GlobMatch $rel $g) { $violations += "$rel  (locked by $g)" } }
}
if ($violations.Count -gt 0) { throw "业务目录改动了 ai-locked 文件：`n  " + ($violations -join "`n  ") }
Write-Host "ai-locked 校验通过（$((Get-ChildItem $Source -Recurse -File).Count) 个业务文件）"

# 2. 复制 base-kit（排除本地产物）
if (Test-Path $Out) { Get-ChildItem $Out -Force | Remove-Item -Recurse -Force }   # 只清内容，目录本身可能被别的终端占着
New-Item -ItemType Directory -Force -Path $Out | Out-Null
$skip = @('vendor', 'node_modules', '.env', '.phpunit.cache', '.phpunit.result.cache', 'public\assets', 'public\index.html', 'tests\Biz\.gitkeep', 'web\node_modules', 'web\dist', 'storage\dev.sqlite')
Get-ChildItem $baseKit -Recurse -Force | ForEach-Object {
  $rel = $_.FullName.Substring($baseKit.Path.Length + 1)
  foreach ($s in $skip) { if ($rel -eq $s -or $rel.StartsWith("$s\")) { return } }
  $dest = Join-Path $Out $rel
  if ($_.PSIsContainer) { New-Item -ItemType Directory -Force -Path $dest | Out-Null } else { Copy-Item $_.FullName $dest -Force }
}
# 3. 叠业务（同名覆盖）
Get-ChildItem $Source -Recurse -Force | ForEach-Object {
  $rel = $_.FullName.Substring($Source.Length + 1)
  $dest = Join-Path $Out $rel
  if ($_.PSIsContainer) { New-Item -ItemType Directory -Force -Path $dest | Out-Null } else { New-Item -ItemType Directory -Force -Path (Split-Path $dest -Parent) | Out-Null; Copy-Item $_.FullName $dest -Force }
}
Write-Host "文件就绪"

# 4. composer + 测试
Push-Location $Out
try {
  if (-not $SkipTests) {
    & $composer install --no-interaction --no-progress --quiet
    if ($LASTEXITCODE -ne 0) { throw 'composer install (dev) 失败' }
    & $php vendor\bin\phpunit --no-progress
    if ($LASTEXITCODE -ne 0) { throw '测试不通过，拒绝装配' }
  }
  & $composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet
  if ($LASTEXITCODE -ne 0) { throw 'composer install --no-dev 失败' }
  foreach ($f in 'bootstrap\cache\packages.php', 'bootstrap\cache\services.php') { if (-not (Test-Path $f)) { throw "缺 $f（package:discover 没跑？）" } }
  Remove-Item '.phpunit.cache', '.phpunit.result.cache', 'phpunit.xml' -Recurse -Force -ErrorAction SilentlyContinue

  # 5. 前端
  if (-not $SkipWeb) {
    Push-Location web
    try {
      if (Test-Path (Join-Path $baseKit 'web\node_modules')) {
        # 复用 base-kit 已装的依赖（同一份 package.json）
        cmd /c mklink /J node_modules (Join-Path $baseKit 'web\node_modules') | Out-Null
      } else {
        pnpm install --reporter=silent
        if ($LASTEXITCODE -ne 0) { throw 'pnpm install 失败' }
      }
      pnpm run build
      if ($LASTEXITCODE -ne 0) { throw '前端构建失败' }
      if (Test-Path node_modules) { (Get-Item node_modules).Delete() }   # junction 只删链接
    } finally { Pop-Location }
    if (-not (Test-Path 'public\index.html')) { throw '前端产物缺 public/index.html' }
  }

  # 6. 清理不该上线的东西
  Remove-Item 'storage\logs\*', 'storage\framework\cache\data\*', 'storage\framework\views\*' -Recurse -Force -ErrorAction SilentlyContinue -Exclude '.gitignore'
  Remove-Item '.env.example', '.gitignore' -Force -ErrorAction SilentlyContinue
} finally { Pop-Location }

$count = (Get-ChildItem $Out -Recurse -File).Count
Write-Host "== 装配完成：$Out（$count 个文件）"

# 7. 推送
if ($Push) {
  $pushDir = Resolve-Path (Join-Path $here '..\..\push-dir.ps1')
  & $pushDir -Local $Out -Remote "/opt/jdy2/hardsys/workspaces/$slug" -Exclude 'web/node_modules' -Mirror
  if ($LASTEXITCODE -ne 0) { throw 'push 失败' }
  # 推上去的文件归 root；沙箱以 jdy2-hs（容器内 uid 10001，--userns keep-id）只读挂载它，所以统一归属给 jdy2-hs:nginx；
  # a+rX：crun 以用户命名空间 root（宿主 subuid）开 /app/storage 挂载点，目录要对 other 可进可读（工作区里没有密钥）
  $runPs = Resolve-Path (Join-Path $here '..\..\run.ps1')
  & $runPs -Cmd "chown -R jdy2-hs:nginx /opt/jdy2/hardsys/workspaces/$slug && chmod -R a+rX /opt/jdy2/hardsys/workspaces/$slug && echo WORKSPACE-OWNED"
}
