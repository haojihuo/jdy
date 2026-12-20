#!/usr/bin/env bash
# DV：AI 鼠标搭建精简集上开发服（只开发服，严禁正式站）。在开发服以 root 跑：
#   本机先推：rsync -a tree server deploy.sh root@64.83.33.218:/root/jdy2-preaimouse-20261216/x/
#   bash /root/jdy2-preaimouse-20261216/x/deploy.sh <命令>
#     snap      抓开发服现版的指纹（只读，隔离验证开始时跑一次）
#     check     放文件前核对：要覆盖的线上文件和 snap 时一字不差；新文件线上还没有
#     backup    完整备份到 /root/jdy2-preaimouse-20261216/bak（做过就不覆盖）
#     put       放文件：ai-service → /opt/jdy2/ai-service；overlay → /opt/jdy2/overlay 和 /opt/jdy2/src/overlay；两个脚本 → /opt/jdy2/bin 和 /opt/jdy2/src/server
#     on | off  打开 / 关闭开关（jdy2.conf + ai-service、网关两边 .env，立即生效；开发服没有配置缓存）
#     （第二次及以后推送：ROUND=2 bash deploy.sh snap / check / backup / put）
#     rollback  全部回退到装 AI 鼠标之前（不管推过几次）：开关关、代码和脚本放回、新文件挪走、定时任务放回、前端产物换回、删 8 张表
# 部署顺序：check → backup → put → bash /opt/jdy2/bin/08-ai-service.sh → bash /opt/jdy2/bin/apply-overlay.sh → bash /opt/jdy2/bin/05-frontend.sh → 冒烟 → on
set -euo pipefail; export LC_ALL=C.UTF-8
B=/root/jdy2-preaimouse-20261216; X=$B/x; R=${ROUND:-}; K=$B/bak$R; L=$X/live$R.md5; J=/opt/jdy2; umask 077
# ROUND=2 等：第二次往上推时用，指纹记在 live2.md5、备份放 bak2（第一次的 bak 不动）。rollback 不看 ROUND，总是回到装 AI 鼠标之前
[[ -d $X/tree && -d $X/server ]] || { echo "没有 $X/tree 或 $X/server"; exit 1; }
# 精简集里的文件 → 线上路径（测试文件不放线上）
targets() { (cd $X/tree && find . -type f | sed 's#^\./##' | sort) | while read -r p; do
    case $p in */tests/*) continue ;; ai-service/*) echo "$p $J/$p" ;; overlay/*) echo "$p $J/$p"; echo "$p $J/src/$p" ;; esac; done
  for s in 08-ai-service.sh apply-overlay.sh; do echo "server/$s $J/bin/$s"; echo "server/$s $J/src/server/$s"; done; }
src() { [[ $1 == server/* ]] && echo "$X/$1" || echo "$X/tree/$1"; }
put1() { install -D -o root -g root -m "$3" "$1" "$2.dvtmp" && mv -f "$2.dvtmp" "$2"; }   # 先写临时名再改名，跑着的请求不会读到半个文件
conf_set() { local v=$1; if grep -q '^JDY2_AI_CUBE_BUILDER_ENABLED=' $J/jdy2.conf; then sed -i "s/^JDY2_AI_CUBE_BUILDER_ENABLED=.*/JDY2_AI_CUBE_BUILDER_ENABLED=$v/" $J/jdy2.conf; else echo "JDY2_AI_CUBE_BUILDER_ENABLED=$v" >> $J/jdy2.conf; fi
  source $J/bin/lib.sh; set_env $J/ai-service/.env JDY2_AI_CUBE_BUILDER_ENABLED $v; set_env $J/newcube/backend/.env JDY2_AI_CUBE_BUILDER_ENABLED $v
  echo "开关：jdy2.conf、ai-service、网关 都是 $(grep -h '^JDY2_AI_CUBE_BUILDER_ENABLED=' $J/jdy2.conf $J/ai-service/.env $J/newcube/backend/.env | cut -d= -f2 | sort -u | tr '\n' ' ')"; }
case "${1:-}" in
 check)
  # live.md5 是开发服现版的指纹（ws-dev.sh 取 ws 的同一时刻抓的，隔离验证就是对着它做的）：「指纹  线上路径」
  bad=0; while read -r p t; do
    if [[ -e $t ]]; then w=$(awk -v t="$t" '$2==t{print $1}' $L); [[ -n $w ]] || { echo "线上已有、但不在核对清单：$t"; bad=1; continue; }
      [[ $(md5sum < "$t" | cut -d' ' -f1) == "$w" ]] || { echo "线上文件和验证时不同：$t"; bad=1; }
    elif awk -v t="$t" '$2==t{f=1} END{exit !f}' $L; then echo "线上少了文件：$t"; bad=1; fi
  done < <(targets); [[ $bad == 0 ]] && echo "核对通过：$(targets | wc -l) 个目标，其中线上已有 $(wc -l < $L) 个" || exit 1 ;;
 snap)
  # 抓开发服现版指纹（只读）。只在开始隔离验证时跑一次
  [[ ! -f $L ]] || { echo "已经有 $L，不覆盖"; exit 1; }
  targets | awk '{print $2}' | sort -u | while read -r t; do [[ -e $t ]] && echo "$(md5sum < "$t" | cut -d' ' -f1)  $t"; done > $L || true; echo "已记 $(wc -l < $L) 个线上文件的指纹" ;;
 backup)
  [[ ! -f $K/done ]] || { echo "备份早已完成（$K），不覆盖"; exit 0; }
  rm -rf "${K:?}"; mkdir -p $K; cd /
  targets | awk '{print $2}' | sort -u | while read -r t; do if [[ -e $t ]]; then echo "${t#/}" >> $K/had; else echo "$t" >> $K/new; fi; done; touch $K/had $K/new
  tar czf $K/code.tgz -T $K/had
  tar czf $K/dirs.tgz --exclude=vendor --exclude=node_modules --exclude='storage/logs' --exclude='storage/app' --exclude='storage/framework' --exclude='hardsys*' --exclude='hs-*' \
    opt/jdy2/ai-service opt/jdy2/overlay opt/jdy2/src/overlay opt/jdy2/bin opt/jdy2/src/server opt/jdy2/newcube/backend opt/jdy2/vueweb/src
  cp -a $J/vueweb/dist $K/dist
  (cd $J && find . -name .env -not -path '*/node_modules/*' -not -path '*/vendor/*' -not -path './src/*' -not -path './hardsys/*' -not -path './backup*' > $K/envs); tar czf $K/env.tgz -C $J jdy2.conf -T $K/envs
  tar czf $K/etc.tgz --exclude='jdy2-hs*' etc/nginx etc/cron.d etc/php
  for d in jdy2_newcube_ai jdy2_newcube; do mysqldump --single-transaction --skip-lock-tables --no-tablespaces --routines=false --events=false $d | gzip > $K/$d.sql.gz; done
  for d in jdy2_newcube_ai jdy2_newcube; do a=$(mysql -N -e "select count(*) from information_schema.tables where table_schema='$d' and table_type='BASE TABLE'"); b=$(zcat $K/$d.sql.gz | grep -c '^CREATE TABLE' || true); e=$(zcat $K/$d.sql.gz | tail -1 | grep -c 'Dump completed' || true); [[ $a == $b && $e == 1 ]] || { echo "库备份不对 $d 线上 $a 备份 $b 结尾 $e"; exit 1; }; echo "$d：$a 张表"; done
  for t in code dirs env etc; do gzip -t $K/$t.tgz; done; [[ $(tar tzf $K/code.tgz | wc -l) == $(wc -l < $K/had) ]] || { echo "备份文件数不对"; exit 1; }
  grep -h '^JDY2_AI_CUBE_BUILDER_ENABLED=' $J/jdy2.conf > $K/switch.before || echo "（原来没有这个键）" > $K/switch.before
  date > $K/done; echo "已备份到 $K：覆盖 $(wc -l < $K/had) 个旧文件，新增 $(wc -l < $K/new) 个，.env $(wc -l < $K/envs) 份，$(du -sh $K | cut -f1)" ;;
 put)
  [[ -f $K/done ]] || { echo "还没备份"; exit 1; }
  n=0; while read -r p t; do m=644; [[ $t == $J/bin/* ]] && m=755; put1 "$(src "$p")" "$t" $m; n=$((n+1)); done < <(targets)
  chown -R root:root $J/ai-service/app/Domain/CubeBuild; echo "已放 $n 个文件" ;;
 on) conf_set true ;;
 off) conf_set false ;;
 rollback)
  [[ -f $B/bak/done ]] || { echo "没有第一次的备份，不能回退"; exit 1; }
  conf_set false
  (cd $J/ai-service && runuser -u nginx -- php artisan migrate:rollback --force --path=database/migrations/2026_12_28_100001_create_ai_cube_tables.php) || echo "删表没成功，看上面"
  mkdir -p $B/挪走的; cat $B/bak*/new | sort -u | while read -r t; do [[ -e $t && $t == $J/?*/?* ]] && mv -f "$t" "$B/挪走的/$(echo "$t" | tr / _)"; done
  [[ -d $J/ai-service/app/Domain/CubeBuild ]] && mv $J/ai-service/app/Domain/CubeBuild "$B/挪走的/CubeBuild-$(date +%s)"
  # 旧文件：先放后几次备份里的（那些是第一次没碰过的文件，备份时还是原样），最后放第一次的，第一次碰过的以第一次为准
  for k in $(ls -d $B/bak?* 2>/dev/null | sort -r) $B/bak; do [[ -f $k/done ]] && tar xzf $k/code.tgz -C /; done
  K=$B/bak
  rm -f /etc/cron.d/jdy2-ai-cube-prune; tar xzf $K/etc.tgz -C / etc/cron.d/jdy2-ai-worker
  tar xzf $K/env.tgz -C $J
  mv $J/vueweb/dist $J/vueweb/dist.dv-bad-$(date +%s) && cp -a $K/dist $J/vueweb/dist
  tar xzf $K/dirs.tgz -C / opt/jdy2/vueweb/src opt/jdy2/newcube/backend opt/jdy2/bin/ai-worker.sh
  rm -f $J/newcube/backend/app/Http/Middleware/Jdy2CubeActorGuard.php $J/newcube/backend/app/Providers/Jdy2CubeServiceProvider.php $J/newcube/backend/config/jdy2_cube.php $J/newcube/backend/tests/Feature/Jdy2CubeActorGuardTest.php
  rm -rf $J/vueweb/src/jdy2/cube-ai $J/overlay/vueweb/src/jdy2/cube-ai $J/src/overlay/vueweb/src/jdy2/cube-ai
  (cd $J/ai-service && runuser -u nginx -- php artisan optimize:clear >/dev/null); (cd $J/newcube/backend && runuser -u nginx -- php artisan optimize:clear >/dev/null); systemctl reload php8.3-fpm || true
  echo "已回退到装 AI 鼠标之前。对话处理进程 chat 一分钟内自己退出；挪走的新文件在 $B/挪走的" ;;
 *) sed -n 2,11p "$0"; exit 2 ;;
esac
