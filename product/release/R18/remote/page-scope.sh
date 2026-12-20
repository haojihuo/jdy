# 自定义页面清单里的 data_scope（总条数按谁算）：page-scope.sh count | clean | restore。只在任务机跑一次，库是共用的。
# page-service 退回旧版后，新版期间存过的页面照常能看，但旧版不认识这一行，再保存、再发布都会被拒。clean 只去掉这一行，别的内容不动，原值留在 $B/page-scope/
source "$(dirname "$0")/common.sh"; (( WORKER )) || { echo "只在任务机跑"; exit 1; }; D=$J/page-service; V=$D/app/Page/Access/DataScope.php; K=$B/page-scope
case "${1:?}" in
  count) ;;
  clean) [[ ! -f $V ]] || { echo "page-service 还是新版，不用清。先 rollback page-service"; exit 1; }; mkdir -p -m 700 "$K";;
  restore) [[ -f $V ]] || { echo "page-service 还是旧版，放回去会让页面存不了。先发 page"; exit 1; }; [[ -d $K ]] || { echo "没有清过，不用放回"; exit 0; };;
  *) exit 2;; esac
cd "$D"; php "$X/page-scope.php" "$1" "$K" </dev/null
