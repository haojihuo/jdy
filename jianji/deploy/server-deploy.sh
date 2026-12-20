#!/usr/bin/env bash
# 服务器端部署：下载字体、生成秘钥、构建镜像、启动服务（可重复执行）
set -euo pipefail
cd /opt/zhenyin/src

echo "==> 字体（浏览器与渲染进程共用同一份文件）"
mkdir -p fonts
for f in Sans/SubsetOTF/SC/NotoSansSC-Regular.otf Sans/SubsetOTF/SC/NotoSansSC-Medium.otf Sans/SubsetOTF/SC/NotoSansSC-Bold.otf \
         Serif/SubsetOTF/SC/NotoSerifSC-Regular.otf Serif/SubsetOTF/SC/NotoSerifSC-Bold.otf; do
  name=$(basename "$f")
  if [ ! -s "fonts/$name" ]; then
    curl -fsSL --retry 3 -o "fonts/$name.tmp" "https://github.com/notofonts/noto-cjk/raw/main/$f"
    head -c 4 "fonts/$name.tmp" | grep -q OTTO || { echo "字体文件格式异常：$name"; exit 1; }
    mv "fonts/$name.tmp" "fonts/$name"
  fi
done
ls -la fonts

echo "==> 环境变量"
if [ ! -f .env ]; then
  umask 077
  cat > .env <<EOF
DB_PASSWORD=$(openssl rand -hex 24)
FILE_SIGNING_SECRET=$(openssl rand -hex 32)
PUBLIC_BASE_URL=http://64.83.42.197:5174
FETCH_ALLOW_HTTP=true
WORKER_CONCURRENCY=1
FFMPEG_THREADS=3
RATE_LIMIT_PER_MIN=300
LOG_LEVEL=info
EOF
fi
# .env 在源码目录之外也留一份，防止同步源码时被删
cp -n .env /opt/zhenyin/.env 2>/dev/null || true
cp /opt/zhenyin/.env .env

mkdir -p /opt/zhenyin/data
chown -R 10001:10001 /opt/zhenyin/data

echo "==> 构建镜像"
docker compose build --pull=false app
echo "==> 启动"
docker compose up -d --remove-orphans
for i in $(seq 1 40); do
  if curl -fsS http://127.0.0.1:5174/healthz >/dev/null 2>&1; then echo "HEALTH_OK"; break; fi
  sleep 2
done
docker compose ps
