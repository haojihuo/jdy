# 只在任务机跑一次。只放迁移文件、只跑点名的这几个，都是加表加列加宽；旧代码不受影响，所以在换代码之前跑。
source "$(dirname "$0")/common.sh"; (( WORKER )) || { echo "迁移只在任务机跑"; exit 1; }; [[ -f $B/bak/done ]] || { echo "还没备份"; exit 1; }
while IFS=$'\t' read -r a p _; do put "$X/tree/$p" "$J/$p"; done < <(list packages/)
go() { local s=$1 f; if skip $s; then echo "跳过 $2"; return; fi; f=database/migrations/$2.php; src=$X/tree/$s/$f
  [[ -f $src ]] || { echo "包里没有 $2，停"; exit 1; }
  put "$src" "$J/$s/$f"; cd "$J/$s"; php "$X/migrate-one.php" $f </dev/null 2>&1 | tail -4 || { echo "$2 失败，旧代码不受影响"; exit 1; }
  php artisan migrate:status --no-interaction --path=$f </dev/null | grep "$2" | grep Ran >/dev/null || { echo "$2 没跑成"; exit 1; }; }
go billing-service 2026_12_27_000001_order_refund_columns
go newcube/services/oss-service 2026_12_16_200001_add_jdy2_file_access_columns
go newcube/services/users-service 2026_12_16_600001_create_jdy2_oa_login_confirms_table
go weboffice-service 2026_12_16_200001_create_weboffice_grants_table
date > $B/migrated; echo "R17_MIGRATED"
