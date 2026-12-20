#!/usr/bin/env bash
# 在 jdy-safe-run 里跑（nobody）：env 生成配置 | migrate 建表和种子 | seed 造数据并存快照 | restore 回到快照 | wipe | reload | status
. "$(dirname "$0")/lib.sh"; H=$(cd "$(dirname "$0")" && pwd); export R
art() { local d=$1; shift; (cd "$A/$d" && php -d memory_limit=1G artisan "$@"); }
# 只有这 8 个服务在正式站部署脚本里做配置缓存；网关、ai、docgen 等直接读环境变量，缓存了会读成空。合并后的配置另存一份在 run/cfg，给隔离自检看
cfg1() { rm -f "$A/$3"/bootstrap/cache/{config,routes-v7,events}.php; art "$3" config:cache > "$LOGS/cfg-$1.log" 2>&1 || { echo "$1 配置缓存失败"; tail -3 "$LOGS/cfg-$1.log"; return 0; }; mkdir -p "$RUN/cfg"; cp "$A/$3/bootstrap/cache/config.php" "$RUN/cfg/$1.php"; case "$1" in billing|custops|installer|log|market|ops|partner|site) ;; *) rm -f "$A/$3/bootstrap/cache/config.php" ;; esac; }
case "${1:-}" in
 env) python3 -I "$H/gen.py" && CB=cfg1 && each ;;
 reload) [[ -s $RUN/fpm.pid ]] && kill -USR2 "$(cat "$RUN/fpm.pid")" && kill -HUP "$(cat "$RUN/nginx.pid")" && touch "$RUN/ngx.reloaded" && php "$H/gate.php" ;;
 migrate)
  only=${2:-}
  php "$H/bootdb.php" || exit 1                       # 企业库先灌表结构（上游空库迁移会失败，同 03b）；消息中心两张平台表
  mig() { [[ -z "$only" || "$only" == "$1" ]] || return 0; local t=$SECONDS; art "$3" migrate --force --no-interaction > "$LOGS/mig-$1.log" 2>&1; local rc=$?; echo "$1 rc=$rc 新跑 $(grep -c DONE "$LOGS/mig-$1.log") 个 $((SECONDS-t))s"; [[ $rc == 0 ]] || tail -4 "$LOGS/mig-$1.log" | cut -c1-400; }
  CB=mig; each
  sd() { [[ -z "$only" || "$only" == seeds ]] || return 0; local x=${2:-all}; art "$1" db:seed --force "${@:2}" > "$LOGS/seed-$(basename "$1")-${x##*=}.log" 2>&1 && echo "种子 $* 好" || { echo "种子 $* 失败"; tail -3 "$LOGS/seed-$(basename "$1")-${x##*=}.log" | cut -c1-300; }; }
  sd newcube/backend --class=PlatformMenuTemplateSeeder; sd newcube/backend --class=PlatformPermDomainSeeder; sd $NC/rules-service --class=PlanSeeder; sd $NC/print-service --class=PrintTemplatePresetSeeder
  for s in billing market partner survey; do sd $s-service; done; sd ai-service --class=AiExpertSeeder; sd ai-service --class=AiPatternSeeder; sd billing-service --class=PartnerBillingSeeder ;;
 seed) shift; bash "$H/seed.sh" "$@" ;;
 snap|restore) touch "$RUN/pause-workers"; trap 'rm -f "$RUN/pause-workers"' EXIT; for i in $(seq 20); do pgrep -f "$R.*artisan|artisan .*(flush|queue|run|sync|work)" >/dev/null || break; sleep 1; done   # 等后台任务停下再动库
  php -d memory_limit=1G "$H/snap.php" "$1" ;;
 wipe) rm -rf "${RUN:?}"/{manifest.json,tokens.json,snap,spool,pkg,deleg,tmp}; CB=wp; wp() { rm -rf "${A:?}/$3"/storage/framework/cache/data/* "${A:?}/$3"/storage/app/{public,private}/*; }; each ;;
 status) php "$H/status.php" ;;
 *) echo "setup.sh env|migrate|seed|snap|restore|wipe|reload|status"; exit 2 ;;
esac
