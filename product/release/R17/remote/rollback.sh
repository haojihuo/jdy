# 代码、.env、定时任务回到备份时的样子。库不退（迁移都是只加不减，旧代码能用）。rollback.sh [只回退的服务目录前缀…]，不带参数 = 全部；R17_KEEP=billing 时整体回退但留下 billing
source "$(dirname "$0")/common.sh"; K=$B/bak; [[ -f $K/done ]] || { echo "没有备份，不能回退"; exit 1; }; cd $J
hit() { [[ -z "${R17_KEEP:-}" || $1 != $R17_KEEP-service/* ]] || return 1; [[ $# == 1 ]] && return 0; local p=$1 x; shift; for x in "$@"; do [[ $p != $x/* ]] || return 0; done; return 1; }
# 有了新的订单退款，billing 就不能退旧代码。这里再拦一次，免得有人绕过 r17.sh 直接跑
if hit billing-service/x "$@"; then r=$(cd billing-service; php "$X/guard.php" refunds </dev/null) || { echo "$ME 查不出有没有新的订单退款，billing 不能退，停（什么都没动）"; exit 3; }
  [[ $r == "0 0" ]] || { read -r w d <<< "$r"; echo "$ME 已有订单退款：待审 $w 笔，已成功 $d 笔。billing 不能退旧代码，停（什么都没动）"; exit 3; }; fi
if hit newcube/services/oss-service/x "$@" && [[ -f $B/ngx/on ]]; then echo "$ME nginx 还是新版：先退 nginx 再退 oss，否则附件全打不开。停（什么都没动）"; exit 3; fi
while read -r p; do if hit "$p" "$@"; then echo "$p"; fi; done < $K/had > $B/rb; [[ ! -s $B/rb ]] || tar xzf $K/code.tgz -C $J -T $B/rb
while read -r p; do if hit "$p" "$@" && [[ $p != */database/migrations/* ]]; then drop "$J/$p"; [[ ! -d $J/src ]] || drop "$J/src/$p"; fi; done < $K/new   # src 是代码副本，以后重铺从那里取，也要退干净
if [[ $# == 0 ]]; then
  aside $B/dirs; mkdir $B/dirs; tar xzf $K/dirs.tgz -C $B/dirs; rsync -a --delete $B/dirs/overlay/ $J/overlay/; rsync -a $B/dirs/bin/ $J/bin/; rsync -a $B/dirs/packages/ $J/packages/; rsync -a $B/dirs/src/ $J/src/; [[ ! -d $B/dirs/src/overlay ]] || rsync -a --delete $B/dirs/src/overlay/ $J/src/overlay/; while read -r p; do drop "$J/bin/${p#server/}"; drop "$J/src/$p"; done < <(list server/ | awk -F'\t' '$1=="A"{print $2}'); tar xzf $K/env.tgz -C $J ${R17_KEEP:+--exclude=./$R17_KEEP-service/.env}; tar xzf $K/cron.tgz -C "$(dirname $CR)"
  if (( WORKER )); then for t in "vueweb/dist dist" "mobile-h5/dist h5dist"; do read -r s n <<< "$t"; D=$J/$s; aside $D.bad; aside $D.rb; cp -a $K/$n $D.rb; cp -a --update=none $D/assets/. $D.rb/assets/; mv $D $D.bad; mv $D.rb $D; done; fi
fi
for d in {billing,market,partner,docgen,page,custops,log,survey,site,weboffice}-service newcube/services/{company,users,forms,workflow,print,rules,oss}-service newcube/backend; do [[ -f $d/artisan ]] || continue; hit "$d/x" "$@" || continue
  (cd $d; COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet || true; php artisan optimize:clear --except=cache </dev/null >/dev/null; case $d in ai-service|newcube/*) ;; *) php artisan config:cache </dev/null >/dev/null;; esac)
  bash -c 'source '"$J"'/bin/lib.sh; fix_runtime_perms "$1"' r17 $J/$d; done
systemctl reload php8.3-fpm; [[ $# != 0 ]] || R17_SKIP="${R17_KEEP:+$R17_KEEP-service}" bash "$X/check.sh" rolled
