#!/usr/bin/env bash
# 在 jdy-safe-run DX 里跑：ai-service、网关全量单元测试。被测代码取 src_in（已打补丁的工作区），测试依赖从 R18 的测试目录按文件复制（只读那边）
set -uo pipefail; D=/srv/jdy-work/DX; C=$D/ct; S=$D/src_in; mkdir -p "$C"
prep() { local n=$1 src=$2 vend=$3; mkdir -p "$C/$n" "$C/newcube"; rsync -a --delete $S/packages/ $C/packages/; rsync -a --delete $S/newcube/packages/ $C/newcube/packages/; rsync -a --delete --exclude vendor --exclude .env --exclude 'storage/logs/*' --exclude 'bootstrap/cache/*.php' "$src/" "$C/$n/"; [ -d "$C/$n/vendor" ] || cp -a "$vend" "$C/$n/vendor"
  if [ -e "$C/$n/vendor/newcube/nacos-laravel-support" ]; then rm -rf "${C:?}/$n/vendor/newcube/nacos-laravel-support"; ln -s "$([ $n = ai-service ] && echo $C/ai-service/packages || echo $C/newcube/packages)/nacos-laravel-support" "$C/$n/vendor/newcube/nacos-laravel-support"; fi
  [ ! -d "$C/$n/vendor/jdy2/tenant-kit" ] || { rm -rf "${C:?}/$n/vendor/jdy2/tenant-kit"; cp -a $S/packages/jdy-tenant-kit "$C/$n/vendor/jdy2/tenant-kit"; }
  mkdir -p "$C/$n"/storage/{logs,app,framework/{cache/data,views,sessions}} "$C/$n/bootstrap/cache"; rm -f "$C/$n"/bootstrap/cache/*.php; }
case "$1" in
 ai) prep ai-service $S/ai-service /srv/jdy-work/R18/ct/new/ai-service/vendor; cd $C/ai-service; php -d memory_limit=2G vendor/bin/phpunit ${2:-} > $C/ai.log 2>&1; tail -6 $C/ai.log ;;
 gw) prep newcube/backend $S/newcube/backend /srv/jdy-work/R18/ct/new/newcube/backend/vendor; cd $C/newcube/backend; touch database/database.sqlite; php -d memory_limit=2G vendor/bin/phpunit ${2:-} > $C/gw.log 2>&1; tail -6 $C/gw.log; grep -E '^[0-9]+\) ' $C/gw.log | sed 's/ with data set.*//' | sort -u > $C/gw-fail.txt ;;
esac
