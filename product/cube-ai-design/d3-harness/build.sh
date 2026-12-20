#!/bin/bash
# 参数 test：入口多引一行测试钩子；不带参数：正式构建，和线上一样
set -euo pipefail
W=/srv/jdy-work/D3; cd "$W"
rm -rf "${W:?}/fe/src/d3-test"
cp main.orig.ts fe/src/main.ts
if [ "${1:-}" = test ]; then cp -r t/src fe/src/d3-test; echo "import './d3-test/install';" >> fe/src/main.ts; fi
cd fe && NODE_OPTIONS=--max-old-space-size=8192 nice node node_modules/vite/bin/vite.js build > ../build.log 2>&1 || { tail -30 ../build.log; exit 1; }
tail -3 ../build.log
