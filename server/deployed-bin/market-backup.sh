#!/usr/bin/env bash
# jdy2：应用市场包仓库 + 签名 / 加密密钥的每晚备份（库在 backup.sh 里）。由 /etc/cron.d/jdy2-market-backup 拉起；由 07-cron.sh 生成，别手改。
set -euo pipefail
dst=/opt/jdy2/backup/market-files
install -d -m 700 "$dst"
src=()
[[ -d /opt/jdy2/installer-service/storage/app/packages ]] && src+=(installer-service/storage/app/packages)
[[ -d /opt/jdy2/keys/market ]] && src+=(keys/market)
(( ${#src[@]} )) || exit 0
f="$dst/market-files-$(date +%Y%m%d).tar.gz"
( umask 077; tar -C /opt/jdy2 -czf "$f.tmp" "${src[@]}" ) && mv -f "$f.tmp" "$f"
ls -1t "$dst"/market-files-*.tar.gz 2>/dev/null | tail -n +15 | xargs -r rm -f
