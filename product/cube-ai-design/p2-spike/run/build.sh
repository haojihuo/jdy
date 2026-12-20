#!/bin/bash
# 只重新放入试验代码并构建（改过 src/ 后用）
set -euo pipefail
W=/srv/jdy-work/P2
cd "$W"
rm -rf "${W:?}/fe/src/p2-spike"
cp -r spike/src fe/src/p2-spike
cp main.orig.ts fe/src/main.ts
echo "import './p2-spike/install'; // p2 试验：唯一改动点" >> fe/src/main.ts
cd fe && NODE_OPTIONS=--max-old-space-size=8192 node node_modules/vite/bin/vite.js build 2>&1 | tail -6
