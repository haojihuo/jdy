# 只在任务机跑一次。只放迁移文件、只跑点名的这几个，都是加表加列加宽；旧代码不受影响，所以在换代码之前跑。
source "$(dirname "$0")/common.sh"; (( WORKER )) || { echo "迁移只在任务机跑"; exit 1; }; [[ -f $B/bak/done ]] || { echo "还没备份"; exit 1; }
# 双审按「人」判断的 SameStaff 要等两位超管登记完证件才换（r18.sh people 通过后，第二批第一个服务换），这里先不放
while IFS=$'\t' read -r a p _; do [[ $p == "$SAMESTAFF" ]] || put "$X/tree/$p" "$J/$p"; done < <(list packages/)
go() { local s=$1 f; if skip $s; then echo "跳过 $2"; return; fi; f=database/migrations/$2.php; src=$X/tree/$s/$f
  [[ -f $src ]] || { echo "包里没有 $2，停"; exit 1; }
  put "$src" "$J/$s/$f"; cd "$J/$s"; php "$X/migrate-one.php" $f </dev/null 2>&1 | tail -4 || { echo "$2 失败，旧代码不受影响"; exit 1; }
  php artisan migrate:status --no-interaction --path=$f </dev/null | grep "$2" | grep Ran >/dev/null || { echo "$2 没跑成"; exit 1; }; }
go billing-service 2026_12_27_000001_order_refund_columns
go newcube/services/oss-service 2026_12_16_200001_add_jdy2_file_access_columns
go newcube/services/users-service 2026_12_16_600001_create_jdy2_oa_login_confirms_table
go weboffice-service 2026_12_16_200001_create_weboffice_grants_table
go ops-service 2026_12_28_000001_add_identity_to_ops_staff   # XF：员工证件列，只加列
go ops-service 2026_12_28_000003_create_ops_staff_identity_history   # XF 补丁：换下来的证件的历史表，并从已通过的证件登记单回填（要在 000001 之后）
# 不在这里跑的两个：
#   ops-service 2026_12_28_000002_revoke_money_from_platform_admin：要用新版 ops 的角色表，在 service.sh ops 换完代码后跑
#   market-service 2026_12_16_400001_create_market_auto_renew_tables：线上已经跑过，这次只是文件内容改了（XF 报价锁），不重跑
date > $B/migrated; echo "R18_MIGRATED"
