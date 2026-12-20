#!/usr/bin/env bash
# 在 jdy-safe-run DV 里跑：ai-service、网关单元测试。被测代码取 src_in（开发服现版 + 精简集，已打补丁）。测试依赖在本目录里 composer install（带 dev），不借别人的目录
set -uo pipefail; D=/srv/jdy-work/DV; C=$D/ct; S=$D/src_in; mkdir -p "$C"; export COMPOSER_HOME=$D/.home/.composer
prep() { local n=$1 src=$2; mkdir -p "$C/$n" "$C/newcube"; rsync -a --delete $S/packages/ $C/packages/; rsync -a --delete $S/newcube/packages/ $C/newcube/packages/ 2>/dev/null; rsync -a --delete --exclude vendor --exclude .env --exclude 'storage/logs/*' --exclude 'bootstrap/cache/*.php' "$src/" "$C/$n/"
  mkdir -p "$C/$n"/storage/{logs,app,framework/{cache/data,views,sessions}} "$C/$n/bootstrap/cache"; rm -f "$C/$n"/bootstrap/cache/*.php
  [ -f "$C/$n/vendor/bin/phpunit" ] || (cd "$C/$n" && composer install --no-interaction --no-progress --quiet --no-scripts 2>&1 | tail -5; php artisan package:discover -q 2>&1 | tail -3); }
case "$1" in
 ai) prep ai-service $S/ai-service; cd $C/ai-service; php -d memory_limit=2G vendor/bin/phpunit ${2:-} > $C/ai.log 2>&1; tail -6 $C/ai.log ;;
 gw) prep newcube/backend $S/newcube/backend; cd $C/newcube/backend; touch database/database.sqlite; php -d memory_limit=2G vendor/bin/phpunit ${2:-} > $C/gw.log 2>&1; tail -6 $C/gw.log; grep -E '^[0-9]+\) ' $C/gw.log | sed 's/ with data set.*//' | sort -u > $C/gw-fail.txt ;;
esac
