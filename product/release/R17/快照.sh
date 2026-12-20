#!/bin/bash
# 把工作区拍一份快照到 ~/.jdy2-r17/ws，候选包只从快照出，避免同事边改边打包。不带 .env、密钥、vendor、构建产物。
set -euo pipefail
cd "$(dirname "$0")/../../.."; D=~/.jdy2-r17/ws; mkdir -p "$D"
for t in ai-service billing-service bridge-service custops-service docgen-service installer-service jianji log-service market-service mobile-h5 ops-service overlay packages page-service partner-service site-service survey-service weboffice-service server; do
  rsync -a --delete --exclude '/vendor' --exclude node_modules --exclude '/storage' --exclude '/dist' --exclude '/dist.*' --exclude '/h5/dist*' --exclude '/film' --exclude unpackage --exclude .npm --exclude '.env*' --exclude '*.pem' --exclude '*.key' --exclude '*.mp4' --exclude '/bootstrap/cache' "$t/" "$D/$t/"
done
date '+%F %T' | tee "$D/.at"
(cd "$D" && find . -type f ! -name .at -print0 | LC_ALL=C sort -z | xargs -0 md5 -r) > ~/.jdy2-r17/ws.md5; wc -l < ~/.jdy2-r17/ws.md5
