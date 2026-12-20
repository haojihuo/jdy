# 换后端代码：service.sh <ops|billing|installer|ai|market|partner|docgen|page|custops|log|survey|site|weboffice|gateway> …
source "$(dirname "$0")/common.sh"; [[ -f $B/bak/done ]] || { echo "还没备份"; exit 1; }
export COMPOSER_ALLOW_SUPERUSER=1
# 用 lib.sh 的函数时开子进程，避免它的变量和本脚本互相影响
lib() { bash -c 'source '"$J"'/bin/lib.sh; load_conf; '"$1" r18 "${@:2}"; }
both() { put "$X/tree/$1" "$J/$1"; [[ ! -d $J/src ]] || put "$X/tree/$1" "$J/src/$1"; }
auto() { (cd "$1"; composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -2 || true); }
# 不清缓存库：正式站三台机、全部服务共用一个 Redis，清一次就把防重复锁、运行进度、后台进程重启标记全清掉。缓存最长 5 分钟自己过期
cfg() { (cd "$1"; php artisan optimize:clear --except=cache </dev/null >/dev/null; [[ $2 != cache ]] || php artisan config:cache </dev/null >/dev/null); lib 'fix_runtime_perms "$1"' "$1"; }
lint() { (cd $J; xargs -r -n1 php -l 2>&1 | grep -v '^No syntax' || true); }
# XF：按「人」判断的 SameStaff 在 r18.sh people 通过（三台有 people-ok）以后才放，第一批 ops 用旧的
while IFS=$'\t' read -r a p _; do [[ $p != "$SAMESTAFF" || -f $B/people-ok ]] || continue; both "$p"; done < <(list packages/)
# 04 跟着 nginx 一起换（nginx.sh go），免得中间有人跑一次 04 就把新 nginx 配到旧代码上
while IFS=$'\t' read -r a p _; do [[ $p != server/04-fpm-nginx.sh || -f $B/ngx/on ]] || continue; m=$(stat -c %a "$J/bin/${p#server/}" 2>/dev/null || echo 644); put "$X/tree/$p" "$J/bin/${p#server/}"; chmod "$m" "$J/bin/${p#server/}"; [[ ! -d $J/src/server ]] || put "$X/tree/$p" "$J/src/$p"; done < <(list server/)
for s in "$@"; do
  if [[ $s == gateway ]]; then
    for t in $J $J/src; do [[ -d $t/overlay ]] || continue
      rsync -a --delete "$X/tree/overlay/newcube/" "$t/overlay/newcube/"; rsync -a --delete "$X/tree/overlay/patches.d/" "$t/overlay/patches.d/"; put "$X/tree/overlay/patch-upstream.mjs" "$t/overlay/patch-upstream.mjs"; done
    apps="backend $(cut -d' ' -f3- "$X/newcube.after.md5" | grep -oE 'services/[a-z-]+' | sort -u | tr '\n' ' ')"
    # 先放新文件（还没人引用）→ 自动加载 → 改动的旧文件 → 最后放注册表 providers.php
    while read -r m p; do [[ $m != - ]] || put "$X/tree/$p" "$J/$p"; done < "$X/newcube.before.md5"
    for d in $apps; do auto $J/newcube/$d; done
    for k in services backend; do   # 上游服务先换，网关最后换
      while read -r m p; do [[ $p != newcube/$k/* || $m == - || $p == */providers.php ]] || put "$X/tree/$p" "$J/$p"; done < "$X/newcube.before.md5"
      while read -r m p; do [[ $p != newcube/$k/*/providers.php && $p != newcube/$k/providers.php ]] || put "$X/tree/$p" "$J/$p"; done < "$X/newcube.before.md5"
    done
    for d in $apps; do cfg $J/newcube/$d no; done
    cut -d' ' -f3- "$X/newcube.after.md5" | grep '\.php$' | lint
    (cd $J && md5sum -c --quiet "$X/newcube.after.md5") || { echo "$ME 网关文件不符"; exit 1; }
    for d in $apps; do (cd $J/newcube/$d; php artisan route:list </dev/null >/dev/null) || { echo "$ME $d 起不来"; exit 1; }; done
  else
    d=$s-service; [[ -f $J/$d/artisan ]] || { echo "$ME 没有 $d，跳过"; continue; }
    # 正式站 6、7 号机上 page、docgen 只有代码和 .env、没有 vendor（这两个服务只在 9 号机跑，2026-12-17 只读核对）。照样换文件，保持三台代码一致；装依赖、清缓存、起服务自检都跳过
    if [[ ! -f $J/$d/vendor/autoload.php ]]; then
      while IFS=$'\t' read -r a p _; do [[ $a != A && $a != M ]] || both "$p"; done < <(list $d/)
      while IFS=$'\t' read -r a p _; do [[ $a != D ]] || { drop "$J/$p"; drop "$J/src/$p"; }; done < <(list $d/)
      list $d/ | awk -F'\t' '$1!="D"{print $2}' | grep '\.php$' | lint
      echo "$ME $d 这台没装依赖（不在这台跑），只换了文件"; continue
    fi
    while IFS=$'\t' read -r a p _; do [[ $a != A ]] || both "$p"; done < <(list $d/)
    auto $J/$d
    while IFS=$'\t' read -r a p _; do [[ $a != M ]] || both "$p"; done < <(list $d/)
    # 官网页面里的附件图片要带不过期的签名：钥匙和网关、oss 用同一个办法从 OSS_RAW_TOKEN 推出来。值不打印
    if [[ $s == site ]]; then lib 'f=$JDY2_ROOT/site-service/.env; [[ -n "${JDY2_OSS_RAW_TOKEN:-}" ]] || { echo "没有 JDY2_OSS_RAW_TOKEN"; exit 1; }; set_env "$f" JDY2_OSS_LINK_KEY "$(JDY2_K="$JDY2_OSS_RAW_TOKEN" php -r '"'"'echo hash_hmac("sha256", "jdy2-oss-link", (string) getenv("JDY2_K"));'"'"')"'; fi
    while IFS=$'\t' read -r a p _; do [[ $a != D ]] || { drop "$J/$p"; drop "$J/src/$p"; }; done < <(list $d/)
    # 巡检程序平时从 bin 里跑，和 log-service 里的是同一份，要一起换
    if [[ $s == log && -f $J/bin/log-digest.php ]]; then o=$J/bin/log-digest.php; cp -a "$o" "$o.r18tmp"; cat "$J/log-service/ops/log-digest.php" > "$o.r18tmp"; mv -f "$o.r18tmp" "$o"; fi
    auto $J/$d; cfg $J/$d cache
    list $d/ | awk -F'\t' '$1!="D"{print $2}' | grep '\.php$' | lint
    (cd $J/$d; php artisan route:list </dev/null >/dev/null) || { echo "$ME $d 起不来"; exit 1; }
  fi
  php-fpm8.3 -t >/dev/null 2>&1 || { echo "$ME php 配置校验不过，没有重载"; exit 1; }; systemctl reload php8.3-fpm
  # 共用包一换，这台机器上所有服务立刻改认带停用名单的新表：不等下一分钟的定时任务，马上用服务账号写一次
  # XF：过渡平台管理员收回动钱的点。要新版角色表，所以换完代码才跑；库是共用的，只在任务机跑一次；跑完同步权限点
  if [[ $s == ops ]] && (( WORKER )) && ! skip ops-service; then f=database/migrations/2026_12_28_000002_revoke_money_from_platform_admin.php
    (cd $J/ops-service; php "$X/migrate-one.php" $f </dev/null 2>&1 | tail -2; php artisan migrate:status --no-interaction --path=$f </dev/null | grep 2026_12_28_000002 | grep -q Ran && php artisan ops:sync-permissions --no-interaction </dev/null | tail -2) || { echo "$ME 收回过渡角色动钱的点没做成，停"; exit 1; }; fi
  if [[ $s == ops ]]; then u=$(stat -c %U "$J/ops-service/storage"); (cd $J/ops-service; runuser -u "$u" -- php artisan ops:write-staff-map --no-interaction </dev/null >/dev/null) || { echo "$ME 员工对照表没写出来，停：马上查 ops 库，或整体回退"; exit 1; }; fi
  echo "$ME $s 已更新并重载"
done
