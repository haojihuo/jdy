# 代码、.env、定时任务回到备份时的样子。库不退（迁移都是只加不减，旧代码能用）。rollback.sh [只回退的服务目录前缀…]，不带参数 = 全部
source "$(dirname "$0")/common.sh"; K=$B/bak; [[ -f $K/done ]] || { echo "没有备份，不能回退"; exit 1; }; cd $J
hit() { [[ $# == 1 ]] && return 0; local p=$1 x; shift; for x in "$@"; do [[ $p != $x/* ]] || return 0; done; return 1; }
while read -r p; do if hit "$p" "$@"; then echo "$p"; fi; done < $K/had > $B/rb; [[ ! -s $B/rb ]] || tar xzf $K/code.tgz -C $J -T $B/rb
while read -r p; do if hit "$p" "$@" && [[ $p != */database/migrations/* ]]; then drop "$J/$p"; fi; done < $K/new
if [[ $# == 0 ]]; then
  aside $B/dirs; mkdir $B/dirs; tar xzf $K/dirs.tgz -C $B/dirs; rsync -a --delete $B/dirs/overlay/ $J/overlay/; rsync -a $B/dirs/bin/ $J/bin/; rsync -a $B/dirs/packages/ $J/packages/; rsync -a $B/dirs/src/ $J/src/; tar xzf $K/env.tgz -C $J; tar xzf $K/cron.tgz -C "$(dirname $CR)"
  if (( WORKER )); then for t in "vueweb/dist dist" "mobile-h5/dist h5dist"; do read -r s n <<< "$t"; D=$J/$s; aside $D.bad; aside $D.rb; cp -a $K/$n $D.rb; cp -a --update=none $D/assets/. $D.rb/assets/; mv $D $D.bad; mv $D.rb $D; done; fi
fi
if (( WORKER )) && hit billing-service/x "$@"; then   # 旧代码没有「在线付款补查」命令，定时任务和它的启动脚本一起退，否则每 2 分钟报一次错
  tar xzf $K/cron.tgz -C "$(dirname $CR)" "$(basename $CR)/jdy2-billing"; tar xzf $K/dirs.tgz -C $J bin/billing-task.sh
fi
for d in billing-service installer-service market-service partner-service ops-service ai-service newcube/backend newcube/services/{company,users,forms,workflow}-service custops-service log-service; do case $d in custops-service|log-service) grep -q "^$d/" $K/had || continue;; esac; [[ -f $d/artisan ]] || continue; hit "$d/x" "$@" || continue
  (cd $d; COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet || true; php artisan optimize:clear --except=cache </dev/null >/dev/null; case $d in ai-service|newcube/*) ;; *) php artisan config:cache </dev/null >/dev/null;; esac)
  bash -c 'source '"$J"'/bin/lib.sh; fix_runtime_perms "$1"' r16 $J/$d; done
if (( WORKER )); then (cd ai-service; runuser -u nginx -- php artisan queue:restart </dev/null | tail -1); fi
systemctl reload php8.3-fpm; [[ $# != 0 ]] || bash "$X/check.sh" rolled
