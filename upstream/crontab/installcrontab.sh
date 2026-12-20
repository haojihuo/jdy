#!/bin/bash
# jdy2 版：上游会把 crontab/<ip>.cron 直接 cp 到 /var/spool/cron/root（root 的 crontab）。
# 本机绝不这么做——这里只落一个「请求同步」标记，/etc/cron.d/jdy2-crontab-sync 每分钟由 root 跑
# /opt/jdy2/bin/crontab-sync.sh，把文件装进专用用户 jdy2cron 的 crontab。由 14-crontab.sh 生成，别手改。
set -euo pipefail
name="${1:-}"
if [[ ! "$name" =~ ^[0-9]+\.cron$ ]]; then echo "invalid cron name" >&2; exit 1; fi
root="$(cd "$(dirname "$0")" && pwd)"
[[ -f "$root/crontab/$name" ]] || { echo "cron file missing" >&2; exit 1; }
mkdir -p "$root/runtime"
date '+%F %T' > "$root/runtime/cron.install-request"
exit 0
