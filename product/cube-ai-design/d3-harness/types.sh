#!/bin/bash
# 类型检查，和「没有 AI 鼠标」的同一份代码比：先 jdy-safe-run D3 'bash t/types.sh'（JDY_MEM=14G）
set -uo pipefail
W=/srv/jdy-work/D3; cd "$W"
chk() { (cd "$1" && NODE_OPTIONS=--max-old-space-size=8192 node node_modules/vue-tsc/bin/vue-tsc.js --noEmit --skipLibCheck) | grep -E 'error TS' | sed -E 's/\([0-9]+,[0-9]+\)//' | sort > "$2"; }
rm -rf "${W:?}/fe/src/d3-test" "${W:?}/fe2" "${W:?}/ov2"
cp main.orig.ts fe/src/main.ts
chk fe ts-now.txt
rsync -a --exclude node_modules --exclude .env.production --exclude dist up/ fe2/
rsync -a ov/ ov2/
rm -rf "${W:?}/ov2/vueweb/src/jdy2/cube-ai"; rm -f ov2/patches.d/99[vwx]-cube-ai-*.mjs
rsync -a ov2/vueweb/ fe2/
ln -s "$W/fe/node_modules" fe2/node_modules
node ov2/patch-upstream.mjs --vueweb "$W/fe2" > patch-base.log 2>&1 || tail -5 patch-base.log
chk fe2 ts-base.txt
echo "现在 $(wc -l < ts-now.txt)，基线 $(wc -l < ts-base.txt)，新增："; comm -23 ts-now.txt ts-base.txt | cut -c1-260
rm -rf "${W:?}/fe2" "${W:?}/ov2"
