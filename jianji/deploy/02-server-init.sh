#!/usr/bin/env bash
# 帧印 · 服务器初始化（Ubuntu 24.04，root 执行，可重复执行）
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

echo "==> 时区 Asia/Shanghai"
timedatectl set-timezone Asia/Shanghai

echo "==> 4G 交换分区"
if ! swapon --show | grep -q /swapfile; then
  fallocate -l 4G /swapfile
  chmod 600 /swapfile
  mkswap /swapfile >/dev/null
  swapon /swapfile
  grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi
sysctl -w vm.swappiness=10 >/dev/null
echo 'vm.swappiness=10' > /etc/sysctl.d/99-zhenyin.conf

echo "==> 安装 Docker 与基础工具"
apt-get update -q
apt-get install -y -q docker.io docker-compose-v2 ufw unattended-upgrades ca-certificates curl jq >/dev/null
systemctl enable --now docker >/dev/null

# Docker 日志限制，防止磁盘被日志写满
mkdir -p /etc/docker
cat > /etc/docker/daemon.json <<'EOF'
{ "log-driver": "json-file", "log-opts": { "max-size": "20m", "max-file": "3" } }
EOF
systemctl restart docker

echo "==> 自动安全更新"
dpkg-reconfigure -f noninteractive unattended-upgrades >/dev/null

echo "==> 防火墙：仅放行 22 与 5174"
ufw default deny incoming >/dev/null
ufw default allow outgoing >/dev/null
ufw allow 22/tcp >/dev/null
ufw allow 5174/tcp >/dev/null
ufw --force enable >/dev/null

mkdir -p /opt/zhenyin/src /opt/zhenyin/data
echo "==> 完成"
docker --version; docker compose version; swapon --show; ufw status | head -6
