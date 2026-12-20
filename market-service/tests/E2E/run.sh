#!/usr/bin/env bash
# MD 端到端：在服务器上起整套临时环境 → 跑 tests/E2E → 收尾（停进程、删库、删目录）。
#   bash tests/E2E/run.sh /tmp/jdy2-mkt-MD/e2e      （工作目录必须在 /tmp/jdy2-mkt-MD/ 下；src/ 与 newcube/ 由准备步骤放好，见 stack/up.sh 头部）
# 只用 jdy2_tmp_mkt_<md|me>_e2e* 临时库与临时账号 <md|me>e2e（按工作目录）；不碰 /opt/jdy2、/etc、线上库（线上库只读表结构）。
set -uo pipefail
WORK=${1:?work dir}; [[ "$WORK" =~ ^/tmp/jdy2-mkt-(MD|ME)/ ]] || { echo "工作目录必须在 /tmp/jdy2-mkt-MD/ 或 /tmp/jdy2-mkt-ME/ 下"; exit 2; }
HERE=$(cd "$(dirname "$0")" && pwd)
trap 'bash "$HERE/stack/down.sh" "$WORK" >/dev/null 2>&1' EXIT
bash "$HERE/stack/up.sh" "$WORK" > "$WORK/up.log" 2>&1 || { tail -30 "$WORK/up.log"; exit 1; }
cd "$HERE/../.." && E2E_ENV_FILE="$WORK/e2e.env" vendor/bin/phpunit -c tests/E2E/phpunit.e2e.xml "${@:2}"
