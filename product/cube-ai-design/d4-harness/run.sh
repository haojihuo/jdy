#!/bin/bash
# 在 jdy-safe-run D4 里执行。 run.sh prepare [real] | twice | check | unit | build | walk | real
set -euo pipefail
W=/srv/jdy-work/D4; [[ "$PWD" == "$W" ]] || exit 1
export NODE_OPTIONS=--max-old-space-size=8192
case "$1" in
prepare)
  rsync -a --delete up-src/ fe/src/
  cp -r ov/vueweb/. fe/
  node ov/patch-upstream.mjs --vueweb "$W/fe" > patch.log 2>&1 || { tail -30 patch.log; exit 1; }
  tail -3 patch.log
  [ "${2:-}" = real ] || cp h/fake-engine.ts fe/src/jdy2/cube-ai/engine/index.ts ;;
check) cd fe; nice node node_modules/vue-tsc/bin/vue-tsc.js --noEmit --skipLibCheck > ../tsc.log 2>&1 || true
  echo "errors: $(grep -c 'error TS' ../tsc.log)"; grep -E 'cube-ai|cube-system|base-layout|form-designer/index' ../tsc.log | head -40 || true ;;
build) cd fe; nice node node_modules/vite/bin/vite.js build 2>&1 | tail -6 ;;
unit) cd fe; node node_modules/tsx/dist/cli.mjs --test src/jdy2/cube-ai/ui/*.test.ts 2>&1 | tail -15 ;;
walk)
  export PLAYWRIGHT_BROWSERS_PATH=/opt/jdy2-e2e/browsers
  python3 h/mock_server.py fe/dist 19544 route-names.txt sample-run.json & M=$!; trap 'kill $M' EXIT; sleep 1
  node h/walk.mjs "${@:2}" ;;
real) # real 宽 高 [场景]：要先用 prepare real 构建
  export PLAYWRIGHT_BROWSERS_PATH=/opt/jdy2-e2e/browsers
  python3 h/mock_server.py fe/dist 19544 route-names.txt sample-run.json h/d3-mock.py & M=$!; trap 'kill $M' EXIT; sleep 1
  node h/real.mjs "${@:2}" ;;
twice) node ov/patch-upstream.mjs --vueweb "$W/fe" > patch2.log 2>&1; tail -1 patch2.log; grep -vE "已打过|^\s*$" patch2.log | head ;;
esac
