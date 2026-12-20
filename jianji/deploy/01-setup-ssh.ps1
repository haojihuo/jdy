<#
  帧印 · 服务器 SSH 加固脚本（在本机 Windows 上运行）

  做的事：
    1. 本机没有密钥就生成 ed25519 密钥（~/.ssh/zhenyin_ed25519）
    2. 用你手动输入的 SSH 密码登录一次，把公钥写进服务器 authorized_keys
    3. 验证公钥能登录成功（不成功就停下，绝不关密码登录）
    4. 开启公钥登录、关闭密码登录，sshd -t 校验通过才重载
    5. 再次验证：公钥能登、密码被拒
    6. 在本机 ~/.ssh/config 写入别名 zhenyin，之后 `ssh zhenyin` 即可

  用法（PowerShell）：
    powershell -ExecutionPolicy Bypass -File .\deploy\01-setup-ssh.ps1
    可选参数：-User root -HostName 64.83.42.197 -Port 22

  密码只由 ssh 程序在终端里向你询问，脚本不读取、不保存。
#>
param(
  [string]$HostName = "64.83.42.22",
  [int]$Port = 22,
  [string]$User = "root",
  [string]$Alias = "zhenyin"
)

$ErrorActionPreference = "Stop"
function Write-Step($msg) { Write-Host "`n==> $msg" -ForegroundColor Cyan }
function Write-Ok($msg)   { Write-Host "    [OK] $msg" -ForegroundColor Green }
function Stop-Fail($msg)  { Write-Host "    [失败] $msg" -ForegroundColor Red; exit 1 }

if (-not (Get-Command ssh -ErrorAction SilentlyContinue)) {
  Stop-Fail "找不到 ssh。请在 设置 > 系统 > 可选功能 中安装 OpenSSH 客户端。"
}

$sshDir  = Join-Path $env:USERPROFILE ".ssh"
$keyPath = Join-Path $sshDir "zhenyin_ed25519"
$pubPath = "$keyPath.pub"
$target  = "$User@$HostName"
$common  = @("-p", "$Port", "-o", "StrictHostKeyChecking=accept-new", "-o", "ConnectTimeout=15")

# ---------- 1. 密钥 ----------
Write-Step "检查本机密钥"
if (-not (Test-Path $sshDir)) { New-Item -ItemType Directory -Path $sshDir | Out-Null }
if (-not (Test-Path $keyPath)) {
  # PowerShell 5.1 会丢掉空字符串参数，'""' 才能把空口令传给 ssh-keygen
  & ssh-keygen -t ed25519 -f $keyPath -N '""' -C "zhenyin-deploy@$env:COMPUTERNAME" | Out-Null
  if ($LASTEXITCODE -ne 0) { Stop-Fail "ssh-keygen 生成密钥失败" }
  Write-Ok "已生成 $keyPath"
} else {
  Write-Ok "已存在 $keyPath"
}
$pubKey = (Get-Content $pubPath -Raw).Trim()
if ($pubKey -notmatch '^ssh-ed25519 [A-Za-z0-9+/=]+ [^''"]*$') { Stop-Fail "公钥格式异常：$pubPath" }

# ---------- 2. 上传公钥（这一步会让你输入密码） ----------
Write-Step "上传公钥并开启公钥登录（接下来 ssh 会提示输入服务器密码）"
Write-Host "    这一步只打开公钥登录，密码登录保持可用，确认公钥能登之后才会关闭。" -ForegroundColor DarkGray
$stage1 = @'
set -euo pipefail
SUDO=""; [ "$(id -u)" -eq 0 ] || SUDO="sudo"
PUBKEY='__PUBKEY__'
umask 077
mkdir -p ~/.ssh && touch ~/.ssh/authorized_keys
grep -qxF "$PUBKEY" ~/.ssh/authorized_keys || echo "$PUBKEY" >> ~/.ssh/authorized_keys
chmod 700 ~/.ssh && chmod 600 ~/.ssh/authorized_keys
chmod go-w ~                     # StrictModes 要求家目录不可被他人写
echo "--- 修改前的 sshd 认证配置 ---"
$SUDO sshd -T 2>/dev/null | grep -E '^(pubkeyauthentication|passwordauthentication|authenticationmethods|authorizedkeysfile|permitrootlogin|strictmodes) ' || true
grep -rnE '^\s*(PubkeyAuthentication|AuthenticationMethods|AuthorizedKeysFile|Include)' /etc/ssh/sshd_config /etc/ssh/sshd_config.d/ 2>/dev/null || true
$SUDO cp -a /etc/ssh/sshd_config /etc/ssh/sshd_config.bak.$(date +%Y%m%d%H%M%S)
if ! grep -qE '^\s*Include\s+/etc/ssh/sshd_config\.d/\*\.conf' /etc/ssh/sshd_config; then
  $SUDO sed -i '1i Include /etc/ssh/sshd_config.d/*.conf' /etc/ssh/sshd_config
fi
$SUDO mkdir -p /etc/ssh/sshd_config.d /run/sshd
CONF=/etc/ssh/sshd_config.d/00-zhenyin-hardening.conf
$SUDO tee "$CONF" >/dev/null <<'EOF'
# 阶段 1：开启公钥登录，暂不关闭密码登录
PubkeyAuthentication yes
AuthorizedKeysFile .ssh/authorized_keys .ssh/authorized_keys2
AuthenticationMethods any
EOF
$SUDO chmod 644 "$CONF"
if ! $SUDO sshd -t; then $SUDO rm -f "$CONF"; echo "sshd -t 校验失败，已回滚"; exit 1; fi
$SUDO systemctl reload ssh 2>/dev/null || $SUDO systemctl restart ssh
echo "--- 修改后 ---"
$SUDO sshd -T 2>/dev/null | grep -E '^(pubkeyauthentication|passwordauthentication|authenticationmethods) ' || true
'@
$stage1 = $stage1.Replace("__PUBKEY__", $pubKey)
$b64a = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes(($stage1 -replace "`r", "")))
& ssh @common -o PubkeyAuthentication=no -o PreferredAuthentications=password,keyboard-interactive -t $target "echo $b64a | base64 -d | bash"
if ($LASTEXITCODE -ne 0) { Stop-Fail "上传公钥或开启公钥登录失败（见上方输出）" }
Write-Ok "公钥已写入，公钥登录已开启"
Start-Sleep -Seconds 2

# ---------- 3. 验证公钥登录 ----------
Write-Step "验证公钥登录（关密码登录之前必须先确认这一步）"
$keyOpts = @("-i", $keyPath, "-o", "IdentitiesOnly=yes", "-o", "BatchMode=yes")
$who = & ssh @common @keyOpts $target "whoami"
if ($LASTEXITCODE -ne 0) { Stop-Fail "公钥登录不成功，已停止，服务器的密码登录保持原样。" }
Write-Ok "公钥登录成功，远端用户：$who"

# ---------- 4. 加固 sshd ----------
Write-Step "开启公钥登录、关闭密码登录"
$remoteScript = @'
set -euo pipefail
SUDO=""; [ "$(id -u)" -eq 0 ] || SUDO="sudo"
CONF=/etc/ssh/sshd_config.d/00-zhenyin-hardening.conf
TS=$(date +%Y%m%d%H%M%S)
$SUDO cp -a /etc/ssh/sshd_config /etc/ssh/sshd_config.bak.$TS
# 确保主配置会加载 sshd_config.d（Ubuntu 24.04 默认有这一行）
if ! grep -qE '^\s*Include\s+/etc/ssh/sshd_config\.d/\*\.conf' /etc/ssh/sshd_config; then
  $SUDO sed -i '1i Include /etc/ssh/sshd_config.d/*.conf' /etc/ssh/sshd_config
fi
# 文件名以 00- 开头：sshd 对同一选项取第一次出现的值，这样能压过云厂商的 50-cloud-init.conf
$SUDO tee "$CONF" >/dev/null <<'EOF'
PubkeyAuthentication yes
AuthorizedKeysFile .ssh/authorized_keys .ssh/authorized_keys2
AuthenticationMethods publickey
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitEmptyPasswords no
PermitRootLogin prohibit-password
EOF
$SUDO chmod 644 "$CONF"
$SUDO mkdir -p /run/sshd
if ! $SUDO sshd -t; then
  $SUDO rm -f "$CONF"
  echo "SSHD_TEST_FAILED"; exit 1
fi
$SUDO systemctl reload ssh 2>/dev/null || $SUDO systemctl restart ssh
$SUDO sshd -T 2>/dev/null | grep -E '^(pubkeyauthentication|passwordauthentication|kbdinteractiveauthentication|permitrootlogin) '
echo HARDEN_DONE
'@
$b64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes(($remoteScript -replace "`r", "")))
# -t 让非 root 用户的 sudo 可以在终端里询问密码
# 不捕获输出，这样 sudo 的密码提示能正常显示；靠退出码判断成败
& ssh @common -i $keyPath -o IdentitiesOnly=yes -t $target "echo $b64 | base64 -d | bash"
if ($LASTEXITCODE -ne 0) { Stop-Fail "sshd 配置未生效（已自动回滚加固文件），密码登录仍可用。" }
Write-Ok "sshd 已重载"

# ---------- 5. 复核 ----------
Write-Step "复核：公钥能登、密码被拒"
& ssh @common @keyOpts $target "true"
if ($LASTEXITCODE -ne 0) {
  Stop-Fail "重载后公钥登录失败！请不要关闭任何现有连接，用云厂商的 VNC 控制台删除 /etc/ssh/sshd_config.d/00-zhenyin-hardening.conf 后执行 systemctl restart ssh。"
}
Write-Ok "公钥登录正常"
Write-Host "    （下面出现 Permission denied 是预期结果）" -ForegroundColor DarkGray
& ssh @common -o PubkeyAuthentication=no -o PreferredAuthentications=password,keyboard-interactive -o BatchMode=yes -o NumberOfPasswordPrompts=0 $target "true"
if ($LASTEXITCODE -eq 0) { Stop-Fail "密码方式居然还能登录，请检查服务器 sshd 配置。" }
Write-Ok "密码登录已被拒绝"

# ---------- 6. 本机别名 ----------
Write-Step "写入本机 ~/.ssh/config 别名 $Alias"
$cfgPath = Join-Path $sshDir "config"
$cfg = if (Test-Path $cfgPath) { Get-Content $cfgPath -Raw } else { "" }
if ($cfg -match "(?m)^\s*Host\s+$Alias\s*$") {
  Write-Ok "已存在 Host $Alias，未改动"
} else {
  $block = "`nHost $Alias`n  HostName $HostName`n  Port $Port`n  User $User`n  IdentityFile $keyPath`n  IdentitiesOnly yes`n  ServerAliveInterval 30`n"
  [IO.File]::AppendAllText($cfgPath, $block, (New-Object Text.UTF8Encoding($false)))
  Write-Ok "已添加，之后用：ssh $Alias"
}

Write-Host "`n全部完成。服务器现在只接受公钥登录。" -ForegroundColor Green
Write-Host "私钥位置：$keyPath   请备份，丢失后只能用云厂商控制台恢复。" -ForegroundColor Yellow
