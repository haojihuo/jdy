#!/bin/bash
# jdy-safe-run P2 'bash spike/run/rerun.sh 脚本.mjs 参数...'（起假后端 + 跑一个脚本；多个脚本用 -- 分隔）
set -uo pipefail
cd /srv/jdy-work/P2
export PLAYWRIGHT_BROWSERS_PATH=/opt/jdy2-e2e/browsers
python3 spike/run/mock_server.py fe/dist 19527 route-names.txt & MOCK=$!
trap 'kill $MOCK' EXIT
sleep 1
args=()
run() { [ ${#args[@]} -gt 0 ] && { echo "##### ${args[*]}"; node "spike/run/${args[0]}" "${args[@]:1}"; }; args=(); }
for a in "$@"; do if [ "$a" = -- ]; then run; else args+=("$a"); fi; done
run
