# 只在任务机跑一次。只放迁移文件、只跑点名的这几个，都是加表加列加宽；旧代码不受影响，所以在换代码之前跑。
source "$(dirname "$0")/common.sh"; (( WORKER )) || { echo "迁移只在任务机跑"; exit 1; }; [[ -f $B/bak/done ]] || { echo "还没备份"; exit 1; }
while IFS=$'\t' read -r a p _; do put "$X/tree/$p" "$J/$p"; done < <(list packages/)
go() { local s=$1 f; if skip $s; then echo "跳过 $2"; return; fi; f=database/migrations/$2.php; src=$X/tree/$s/$f
  [[ -f $src ]] || { echo "包里没有 $2，停"; exit 1; }
  put "$src" "$J/$s/$f"; cd "$J/$s"; php "$X/migrate-one.php" $f </dev/null 2>&1 | tail -4 || { echo "$2 失败，旧代码不受影响"; exit 1; }
  php artisan migrate:status --no-interaction --path=$f </dev/null | grep "$2" | grep Ran >/dev/null || { echo "$2 没跑成"; exit 1; }; }
go billing-service 2026_12_26_000002_widen_commission_refund_mode
go billing-service 2026_12_26_000001_create_launch_configs
go market-service 2026_12_16_400001_create_market_auto_renew_tables
go partner-service 2026_12_26_100001_create_launch_configs
go ai-service 2026_12_26_100001_create_ai_guide_config_tables
go newcube/services/company-service 2026_12_16_100001_create_jdy2_weixin_bind_table
echo "R16_MIGRATED"
