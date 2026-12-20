#!/usr/bin/env bash
# 用最新的包重拼「剥离后」的代码树，在开发服务器隔离目录重跑指定服务的全量测试。先跑 python3 r16.py all。
#   bash 演练/重跑后端测试.sh partner-service market-service
set -euo pipefail; cd "$(dirname "$0")"; H=root@64.83.33.218; T=/srv/jdy-work/R16/ct/new; python3 组合树.py
for s in "$@"; do [[ -d ~/.jdy2-r16/ct/new/$s ]]; rsync -ac --exclude vendor --exclude storage --exclude .env --exclude bootstrap/cache ~/.jdy2-r16/ct/new/$s/ $H:$T/$s/; done
# 隔离树里的 .env 是样例，phpunit.xml 没写的键会从它读进来，误报失败：先挪走（只认测试配置）
for s in "$@"; do ssh -o BatchMode=yes $H "cd $T/$s && { [ ! -f .env ] || mv .env ../env-样例-$s; }" </dev/null; done
for s in "$@"; do ssh -o BatchMode=yes $H "jdy-safe-run R16 'bash ct/one.sh new $s'; grep -E '^[0-9]+\) ' /srv/jdy-work/R16/ct/log/new.${s##*/}.log | head -20" </dev/null; done
