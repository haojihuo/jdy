#!/usr/bin/env bash
# 在 jdy-safe-run DV 里跑：用 ws/（开发服现版 + 精简集，由 ws-dev.sh 组好） 出被测代码 src_in/。be 后端；fe 电脑端（打补丁、构建）；tsc 类型检查；补丁一律连打两遍，第二遍必须 0 处
set -uo pipefail; D=/srv/jdy-work/DV; W=$D/ws; S=$D/src_in; mkdir -p "$S"; export NODE_OPTIONS=--max-old-space-size=8192 CI=1
twice() { local k=$1 d=$2 l=$D/run-patch-$1; node $W/overlay/patch-upstream.mjs --$k "$d" > $l.1 2>&1 || { tail -20 $l.1; echo "补丁失败"; exit 1; }; node $W/overlay/patch-upstream.mjs --$k "$d" > $l.2 2>&1 || { tail -20 $l.2; exit 1; }
  echo "第一遍：$(grep 新打 $l.1 | tail -1)"; echo "第二遍：$(grep 新打 $l.2 | tail -1)"; grep -q '新打 0 处' $l.2 || { echo "第二遍不是 0 处"; exit 1; }; }
case "$1" in
 be) rm -rf "${S:?}/newcube.new"; cp -a $W/up/newcube "$S/newcube.new"; cp -a $W/overlay/newcube/. "$S/newcube.new/"; twice newcube "$S/newcube.new"; rm -rf "${S:?}/newcube"; mv "$S/newcube.new" "$S/newcube"
  for x in ai-service billing-service bridge-service custops-service docgen-service installer-service jianji log-service market-service ops-service page-service partner-service site-service survey-service weboffice-service packages server overlay; do rsync -a --delete $W/$x/ $S/$x/; done; echo "R16 DV（开发服现版 + AI 鼠标精简集）$(date '+%m-%d %H:%M')" > $S/VERSION ;;
 fe) cd $D/vueweb; rsync -a --delete $W/up/vueweb/src/ src/; for x in build packages public; do rsync -a --delete --exclude node_modules $W/up/vueweb/$x/ $x/; done; for x in package.json vite.config.ts uno.config.ts tsconfig.json index.html; do cp $W/up/vueweb/$x .; done; cp -r $W/overlay/vueweb/. .; twice vueweb $D/vueweb
  rm -rf ./dist.new; t=$SECONDS; VITE_BUILD_OUT_DIR=dist.new node node_modules/vite/bin/vite.js build > ../fe.log 2>&1 || { tail -30 ../fe.log; exit 1; }; echo "构建 $((SECONDS-t)) 秒，$(find dist.new -type f | wc -l) 个文件"; mkdir -p $S/vueweb-dist; rsync -a --delete dist.new/ $S/vueweb-dist/ ;;
 tsc) cd $D/vueweb; node node_modules/vue-tsc/bin/vue-tsc.js --noEmit --skipLibCheck > ../tsc.log 2>&1; echo "类型错误 $(grep -c 'error TS' ../tsc.log) 处，其中 cube-ai $(grep 'error TS' ../tsc.log | grep -c cube-ai) 处" ;;
esac
