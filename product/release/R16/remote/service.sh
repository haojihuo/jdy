# 换后端代码：service.sh <billing|installer|market|partner|ops|ai|gateway> …
source "$(dirname "$0")/common.sh"; [[ -f $B/bak/done ]] || { echo "还没备份"; exit 1; }
export COMPOSER_ALLOW_SUPERUSER=1
# 用 lib.sh 的函数时开子进程，避免它的变量和本脚本互相影响
lib() { bash -c 'source '"$J"'/bin/lib.sh; load_conf; '"$1" r16 "${@:2}"; }
both() { put "$X/tree/$1" "$J/$1"; [[ ! -d $J/src ]] || put "$X/tree/$1" "$J/src/$1"; }
auto() { (cd "$1"; composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -2 || true); }
# 不清缓存库：正式站三台机、全部服务共用一个 Redis，清一次就把防重复锁、运行进度、后台进程重启标记全清掉。缓存最长 5 分钟自己过期
cfg() { (cd "$1"; php artisan optimize:clear --except=cache </dev/null >/dev/null; [[ $2 != cache ]] || php artisan config:cache </dev/null >/dev/null); lib 'fix_runtime_perms "$1"' "$1"; }
lint() { (cd $J; xargs -r -n1 php -l 2>&1 | grep -v '^No syntax' || true); }
while IFS=$'\t' read -r a p _; do both "$p"; done < <(list packages/)
while IFS=$'\t' read -r a p _; do m=$(stat -c %a "$J/bin/${p#server/}"); put "$X/tree/$p" "$J/bin/${p#server/}"; chmod "$m" "$J/bin/${p#server/}"; [[ ! -d $J/src/server ]] || put "$X/tree/$p" "$J/src/$p"; done < <(list server/)
for s in "$@"; do
  if [[ $s == gateway ]]; then
    for t in $J $J/src; do [[ -d $t/overlay ]] || continue
      rsync -a --delete "$X/tree/overlay/newcube/" "$t/overlay/newcube/"; rsync -a --delete "$X/tree/overlay/patches.d/" "$t/overlay/patches.d/"; put "$X/tree/overlay/patch-upstream.mjs" "$t/overlay/patch-upstream.mjs"; done
    grep -q '^JDY2_WEIXIN_EGRESS_IPS=' $J/jdy2.conf || echo 'JDY2_WEIXIN_EGRESS_IPS=110.42.0.133' >> $J/jdy2.conf
    lib 'C=$JDY2_BE/services/company-service/.env; weixin_write_env $C; set_env $C WEIXIN_DOMAIN_VERIFY_BASE_URL "$PUBLIC_BASE"; set_env $C WEIXIN_CALLBACK_BASE_URL "$PUBLIC_BASE"; set_env $JDY2_BE/backend/.env JDY2_WEIXIN_EGRESS_IPS "$JDY2_WEIXIN_EGRESS_IPS"'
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
    while IFS=$'\t' read -r a p _; do [[ $a != A ]] || both "$p"; done < <(list $d/)
    if [[ $s == installer ]]; then while IFS=$'\t' read -r a p _; do v=$(kit "$p"); if [[ $a == D ]]; then drop "$J/$v"; else put "$X/tree/$p" "$J/$v"; fi; done < <(list $KIT); fi
    auto $J/$d
    while IFS=$'\t' read -r a p _; do [[ $a != M ]] || both "$p"; done < <(list $d/)
    if [[ $s == billing ]]; then lib 'f=$JDY2_ROOT/billing-service/.env; set_env $f BILLING_PUBLIC_BASE_URL "$PUBLIC_BASE"; p=""; is_single_host || for h in $(app_hosts); do p="${p:+$p,}http://$h:${JDY2_BILLING_PORT:-9225}"; done; set_env $f BILLING_LAUNCH_PEERS "$p"'; fi
    if [[ $s == ai ]]; then lib 'f=$JDY2_ROOT/ai-service/.env; set_env $f AI_GUIDE_GATEWAY_URL "$(svc_url gateway 8081)"; set_env $f AI_GUIDE_CONFIG_ENABLED false'; fi
    while IFS=$'\t' read -r a p _; do [[ $a != D ]] || { drop "$J/$p"; drop "$J/src/$p"; }; done < <(list $d/)
    if [[ $s == ai ]]; then cfg $J/$d no; else auto $J/$d; cfg $J/$d cache; fi
    list $d/ | awk -F'\t' '$1!="D"{print $2}' | grep '\.php$' | lint
    (cd $J/$d; php artisan route:list </dev/null >/dev/null) || { echo "$ME $d 起不来"; exit 1; }
    if (( WORKER )); then
      if [[ $s == ops ]]; then (cd $J/$d; php artisan ops:sync-permissions </dev/null | tail -2); lib 'fix_runtime_perms "$1"' $J/$d; fi
      if [[ $s == ai ]]; then (cd $J/$d; runuser -u nginx -- php artisan queue:restart </dev/null | tail -1); fi
      if [[ $s == billing && -f $CR/jdy2-billing ]]; then   # 在线付款补查，每 2 分钟
        lib 'ensure_run_lock billing-pay-sync.lock'
        sed -i 's/^  settle|pay-timeout) lim=600/  settle|pay-timeout|pay-sync) lim=600/' $J/bin/billing-task.sh; bash -n $J/bin/billing-task.sh; grep -q 'pay-sync) lim' $J/bin/billing-task.sh
        grep -q 'billing-task.sh pay-sync' $CR/jdy2-billing || printf '# 在线付款补查、原路退款推进：每 2 分钟\n*/2 * * * * nginx /opt/jdy2/bin/jdy2-cronwrap.sh billing-pay-sync -- /opt/jdy2/bin/billing-task.sh pay-sync\n' >> $CR/jdy2-billing
      fi
    fi
  fi
  php-fpm8.3 -t >/dev/null 2>&1 || { echo "$ME php 配置校验不过，没有重载"; exit 1; }; systemctl reload php8.3-fpm
  echo "$ME $s 已更新并重载"
done
