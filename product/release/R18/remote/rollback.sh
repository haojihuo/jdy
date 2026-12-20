# 代码、.env、定时任务回到备份时的样子。库不退（迁移都是只加不减，旧代码能用）。rollback.sh [只回退的服务目录前缀…]，不带参数 = 全部；R18_KEEP=billing 时整体回退但留下 billing，以及它离不开的共用包和员工服务（新 billing 调用新共用包里的函数，旧员工服务不写停用名单）
source "$(dirname "$0")/common.sh"; K=$B/bak; [[ -f $K/done ]] || { echo "没有备份，不能回退"; exit 1; }; cd $J
hit() { if [[ -n "${R18_KEEP:-}" ]]; then case $1 in $R18_KEEP-service/*|ops-service/*|packages/*) return 1;; esac; fi; [[ $# == 1 ]] && return 0; local p=$1 x; shift; for x in "$@"; do [[ $p != $x/* ]] || return 0; done; return 1; }
# 有了新的订单退款，billing 就不能退旧代码。这里再拦一次，免得有人绕过 r18.sh 直接跑
if hit billing-service/x "$@"; then r=$(cd billing-service; php "$X/guard.php" refunds </dev/null) || { echo "$ME 查不出有没有新的订单退款，billing 不能退，停（什么都没动）"; exit 3; }
  [[ $r == "0 0" ]] || { read -r w d <<< "$r"; echo "$ME 已有订单退款：待审 $w 笔，已成功 $d 笔。billing 不能退旧代码，停（什么都没动）"; exit 3; }; fi
if hit newcube/services/oss-service/x "$@" && [[ -f $B/ngx/on ]]; then echo "$ME nginx 还是新版：先退 nginx 再退 oss，否则附件全打不开。停（什么都没动）"; exit 3; fi
# XF：员工服务或共享包退了，「两位超管已登记、自动登记已关」的确认就不算数了，重发时要重新跑 r18.sh people（证件密钥留底在 ops-id.key，不丢）
if hit ops-service/x "$@" || hit packages/x "$@"; then rm -f "$B/people-ok"; fi
while read -r p; do if hit "$p" "$@"; then echo "$p"; fi; done < $K/had > $B/rb; [[ ! -s $B/rb ]] || tar xzf $K/code.tgz -C $J -T $B/rb
while read -r p; do if hit "$p" "$@" && [[ $p != */database/migrations/* ]]; then drop "$J/$p"; [[ ! -d $J/src ]] || drop "$J/src/$p"; fi; done < $K/new   # src 是代码副本，以后重铺从那里取，也要退干净
if [[ $# == 0 ]]; then
  # 备份 dirs.tgz 不收 hardsys*、node_modules（不碰硬件系统），所以带 --delete 换回时也要跳过它们，否则会把线上的 hardsys 前端源码删掉（12-17 演练查出）
  aside $B/dirs; mkdir $B/dirs; tar xzf $K/dirs.tgz -C $B/dirs; rsync -a --delete --exclude '/vueweb/src/vendor/wps/' --exclude 'hardsys*' --exclude node_modules $B/dirs/overlay/ $J/overlay/; rsync -a $B/dirs/bin/ $J/bin/; [[ -n "${R18_KEEP:-}" ]] || rsync -a $B/dirs/packages/ $J/packages/; rsync -a ${R18_KEEP:+--exclude=/packages/ --exclude=/ops-service/ --exclude=/$R18_KEEP-service/} $B/dirs/src/ $J/src/; [[ ! -d $B/dirs/src/overlay ]] || rsync -a --delete --exclude '/vueweb/src/vendor/wps/' --exclude 'hardsys*' --exclude node_modules $B/dirs/src/overlay/ $J/src/overlay/; while read -r p; do drop "$J/bin/${p#server/}"; drop "$J/src/$p"; done < <(list server/ | awk -F'\t' '$1=="A"{print $2}'); tar xzf $K/env.tgz -C $J ${R18_KEEP:+--exclude=./$R18_KEEP-service/.env --exclude=./ops-service/.env}; tar xzf $K/cron.tgz -C "$(dirname $CR)"
  if (( WORKER )); then for t in "vueweb/dist dist" "mobile-h5/dist h5dist" "survey-service/h5/dist svdist"; do read -r s n <<< "$t"; D=$J/$s; aside $D.bad; aside $D.rb; cp -a $K/$n $D.rb; cp -a --update=none $D/assets/. $D.rb/assets/; mv $D $D.bad; mv $D.rb $D; done; fi
fi
for d in {ops,installer,ai,billing,market,partner,docgen,page,custops,log,survey,site,weboffice}-service newcube/services/{company,users,forms,workflow,print,rules,datafactory,oss}-service newcube/backend; do [[ -f $d/artisan && -f $d/vendor/autoload.php ]] || continue; hit "$d/x" "$@" || continue   # 没有 vendor 的（6、7 号机的 page、docgen，不在那里跑）文件照样由上面换回，这里不清缓存
  (cd $d; COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet || true; php artisan optimize:clear --except=cache </dev/null >/dev/null; case $d in ai-service|newcube/*) ;; *) php artisan config:cache </dev/null >/dev/null;; esac)
  bash -c 'source '"$J"'/bin/lib.sh; fix_runtime_perms "$1"' r18 $J/$d; done
systemctl reload php8.3-fpm; [[ $# != 0 ]] || R18_SKIP="${R18_KEEP:+$R18_KEEP-service ops-service packages}" bash "$X/check.sh" rolled
