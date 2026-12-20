#!/bin/bash
# jdy-safe-run D3 'bash t/run.sh 1-sample.mjs 20 -- 2-stress.mjs 300'：起假后端，按顺序跑脚本
set -uo pipefail
cd /srv/jdy-work/D3
export PLAYWRIGHT_BROWSERS_PATH=/opt/jdy2-e2e/browsers
python3 t/mock.py fe/dist 19533 route-names.txt 2> mock.err & MOCK=$!
trap 'kill $MOCK' EXIT
if [ -n "${D3_DEV:-}" ]; then
  (cd fe && NODE_OPTIONS=--max-old-space-size=4096 node node_modules/vite/bin/vite.js --mode production --port 19534 --strictPort --host 127.0.0.1 > ../dev.log 2>&1) & 
  for i in $(seq 60); do curl -s -o /dev/null http://127.0.0.1:19534/ && break; sleep 1; done
fi
sleep 1
args=()
run() { [ ${#args[@]} -gt 0 ] && { echo "##### ${args[*]}"; node "t/${args[0]}" "${args[@]:1}"; }; args=(); }
for a in "$@"; do if [ "$a" = -- ]; then run; else args+=("$a"); fi; done
run
