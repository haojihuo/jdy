#!/usr/bin/env bash
# 服务器端：用上传的源码包替换 /opt/zhenyin/src（保留 node_modules 与字体）
set -euo pipefail
cd /opt/zhenyin/src
[ -d film/out ] && mv film/out /opt/zhenyin/film-out-keep
find . -mindepth 1 -maxdepth 1 ! -name node_modules ! -name fonts ! -name .env ! -name test-results -exec rm -rf {} +
tar -xzf /tmp/zhenyin-src.tgz
[ -d /opt/zhenyin/film-out-keep ] && mkdir -p film && rm -rf film/out && mv /opt/zhenyin/film-out-keep film/out
# Windows 换行转 Unix
find . -path ./node_modules -prune -o -path '*/node_modules' -prune -o -type f \
  \( -name '*.sh' -o -name '*.sql' -o -name '*.ts' -o -name '*.tsx' -o -name '*.json' -o -name '*.yml' -o -name 'Dockerfile*' -o -name '*.css' -o -name '*.html' -o -name '*.mjs' \) \
  -print0 | xargs -0 -r sed -i 's/\r$//'
chmod +x deploy/*.sh 2>/dev/null || true
echo SYNC_OK
