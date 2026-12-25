#!/usr/bin/env bash
# 42：给选定的 Laravel 服务建配置缓存（config:cache）和路由缓存（route:cache）。幂等。2026-12-21 正式站调优加入。
#
#   bash 42-artisan-cache.sh apply    按清单重建缓存（发布最后一步、改了 .env 之后都要跑）
#   bash 42-artisan-cache.sh clear    清掉清单里各服务的配置缓存和路由缓存（回退用；本来就有配置缓存的 billing 等不在清单里，不受影响）
#   bash 42-artisan-cache.sh status   每个服务现在有没有 config.php / routes-v7.php
#
# 为什么要有这一步：部署脚本（03、apply-overlay、08、09、11、12、13、17、21、22 …）改完代码或 .env 都会 optimize:clear / config:clear，
# composer dump-autoload 也会删配置缓存。所以缓存被清只会让服务退回「不缓存」（慢一点，行为不变），不会读到旧值；
# 但不重建就一直是慢的。这个脚本放在 cluster.steps 的 [finish] 和 update.sh 末尾，发布完统一重建。
#
# 清单（JDY2_ARTISAN_CACHE 可覆盖，写 off 表示不做；格式 名字:cr / 名字:r，cr = 配置 + 路由，r = 只做路由）：
#   配置 + 路由：users company rules forms workflow oss print bridge survey weboffice page
#   只做路由：   backend（网关）ai datafactory docgen —— 这几个在 config/ 以外直接读 env()，开了配置缓存会读不到 .env：
#     · 网关 bootstrap/app.php 读 JDY2_GW_TRUSTED_PROXIES（正式站是 127.0.0.1,::1,172.16.0.5，缓存后会退回缺省，客户端 IP 全错）；
#       另外有 18 个部署脚本和配置执行器直接改网关 .env 并要求「下一个请求就生效」（31、32、37 里都写明网关不开 config:cache）
#     · ai-service app/Market/MarketConfig.php 读 AI_MARKET_TOKEN / MARKET_URL / MARKET_INTERNAL_TOKEN（没有 config/market.php）
#     · datafactory app/Services/Mongo/DataFactoryMongoClient.php 读 MONGODB_DF_DATABASE（正式站不是缺省值，缓存后会连错库）
#     · docgen app/Market/Http/RequireMarketToken.php 读 DOCGEN_MARKET_TOKEN（config/docgen.php 里没有 market_token）
#   这些改成 config() 读取以后才能把它们升到 cr。
#
# 一律以运行账号（nginx）执行，缓存文件不会是 root 的；失败的服务清掉它的缓存（退回不缓存）并告警，不让整个发布停下。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host
[[ "$(id -u)" == 0 ]] || die "要 root"
[[ -f "$JDY2_CONF" ]] && source "$JDY2_CONF" || true
CMD="${1:-status}"

DEFAULT_LIST="users:cr company:cr rules:cr forms:cr workflow:cr oss:cr print:cr bridge:cr survey:cr weboffice:cr page:cr backend:r ai:r datafactory:r docgen:r"
LIST="${JDY2_ARTISAN_CACHE:-$DEFAULT_LIST}"
[[ "$LIST" == off ]] && { log "JDY2_ARTISAN_CACHE=off：不做"; echo JDY2_42_DONE; exit 0; }

svc_root() {
  case "$1" in
    backend) printf '%s' "$JDY2_BE/backend" ;;
    users|company|rules|forms|workflow|oss|print|datafactory) printf '%s' "$JDY2_BE/services/$1-service" ;;
    ai|bridge|survey|weboffice|docgen|page) printf '%s' "$JDY2_ROOT/$1-service" ;;
    *) return 1 ;;
  esac
}
as_run() {   # as_run <app_root> <artisan 参数…>：以运行账号跑 artisan
  local root="$1"; shift
  guard_path "$root"
  (cd "$root" && runuser -u "$RUN_USER" -- php artisan "$@" --no-interaction </dev/null)
}
own_cache() {   # bootstrap/cache 里 root 的文件交给运行账号（组和权限位不动），否则运行账号覆盖不了
  find "$1/bootstrap/cache" -maxdepth 1 -user root -type f -exec chown "$RUN_USER" {} + 2>/dev/null || true
}

WARN=0
for item in $LIST; do
  name="${item%%:*}"; mode="${item#*:}"
  [[ "$mode" == cr || "$mode" == r ]] || { warn "清单里 $item 写法不对（要 名字:cr 或 名字:r）"; WARN=1; continue; }
  root=$(svc_root "$name") || { warn "清单里不认识的服务：$name"; WARN=1; continue; }
  # 只处理本机真装好了的（多机时 .6/.7 上 docgen、page 只有 .env，没有 vendor 和 bootstrap/cache）
  [[ -f "$root/artisan" && -f "$root/.env" && -f "$root/vendor/autoload.php" && -d "$root/bootstrap/cache" ]] || continue
  case "$CMD" in
    status)
      printf '   %-12s %-3s config=%s route=%s root文件=%s\n' "$name" "$mode" \
        "$([[ -f $root/bootstrap/cache/config.php ]] && echo 有 || echo 无)" \
        "$([[ -f $root/bootstrap/cache/routes-v7.php ]] && echo 有 || echo 无)" \
        "$(find "$root/storage" "$root/bootstrap/cache" -user root 2>/dev/null | wc -l)" ;;
    clear)
      [[ "$mode" == cr ]] && { as_run "$root" config:clear >/dev/null 2>&1 || { warn "$name config:clear 失败"; WARN=1; }; }
      as_run "$root" route:clear >/dev/null 2>&1 || { warn "$name route:clear 失败"; WARN=1; }
      log "$name：缓存已清" ;;
    apply)
      own_cache "$root"
      ok=1
      if [[ "$mode" == cr ]]; then as_run "$root" config:cache >/dev/null 2>&1 || ok=0; fi
      (( ok )) && { as_run "$root" route:cache >/dev/null 2>&1 || ok=0; }
      # 自检：缓存后框架还能起来，路由表读得出
      (( ok )) && { as_run "$root" route:list --json >/dev/null 2>&1 || ok=0; }
      if (( ok )); then
        log "$name：$([[ "$mode" == cr ]] && echo '配置 + 路由' || echo '路由')缓存已重建"
      else
        warn "$name 建缓存失败，已清掉它的缓存（退回不缓存）。手动看：cd $root && runuser -u $RUN_USER -- php artisan $([[ "$mode" == cr ]] && echo config:cache || echo route:cache)"
        [[ "$mode" == cr ]] && as_run "$root" config:clear >/dev/null 2>&1
        as_run "$root" route:clear >/dev/null 2>&1
        WARN=1
      fi ;;
    *) die "用法：42-artisan-cache.sh apply | clear | status" ;;
  esac
done
(( WARN )) && echo JDY2_42_DONE_WITH_WARNINGS || echo JDY2_42_DONE
