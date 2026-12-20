#!/bin/bash
# jdy-safe-run D3 'bash t/setup.sh'：上游原文 + overlay + 全部补丁，打两遍（第二遍要全是「已打过」）
set -euo pipefail
W=/srv/jdy-work/D3; [[ "$PWD" == "$W" ]]
rsync -a --delete --exclude node_modules --exclude .env.production --exclude dist up/ fe/
rsync -a ov/vueweb/ fe/
node ov/patch-upstream.mjs --vueweb "$W/fe" > patch1.log 2>&1 || { tail -20 patch1.log; exit 1; }
node ov/patch-upstream.mjs --vueweb "$W/fe" > patch2.log 2>&1 || { tail -20 patch2.log; exit 1; }
tail -2 patch1.log; tail -2 patch2.log
cp fe/src/main.ts main.orig.ts
