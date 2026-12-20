# 每台代码机：代码 + 全部 .env + 定时任务 → bak。做完过就不覆盖（保住真正的旧版）。
source "$(dirname "$0")/common.sh"; umask 077; K=$B/bak
if [[ -f $K/done ]]; then echo "$ME 备份早已完成，不覆盖"; exit 0; fi
aside "$K"; mkdir -p "$K"; cd $J
{ list "" | cut -f2 | grep -vE '^(overlay|server)/'; list overlay/ | cut -f2 | grep '/hardsys' | while read -r p; do echo "$p"; [[ ! -d src ]] || echo "src/$p"; done; list $KIT | cut -f2 | while read -r p; do kit "$p"; done; cut -d' ' -f3- "$X/newcube.before.md5"; if (( WORKER )); then cut -d' ' -f3- "$X/vueweb.before.md5"; fi; } | sort -u > $K/all
while read -r p; do if [[ -f $p ]]; then echo "$p" >> $K/had; else echo "$p" >> $K/new; fi; done < $K/all; touch $K/had $K/new
# 本包改到的 hardsys* 前端源码（XA 富文本改了 hardsys-studio 的 plan-tab.vue）单独进 code.tgz：dirs.tgz 不收 hardsys*，回退时 rsync 也跳过它们，只能靠这里换回
tar czf $K/code.tgz -T $K/had; tar czf $K/dirs.tgz --exclude=node_modules --exclude=vendor --exclude='hardsys*' --exclude=hs-worker.sh bin overlay packages src
find . -name .env -not -path '*/node_modules/*' -not -path '*/vendor/*' -not -path './src/*' -not -path './hardsys/*' > $K/envs; tar czf $K/env.tgz jdy2.conf -T $K/envs; tar czf $K/cron.tgz --exclude='jdy2-hs*' -C "$(dirname $CR)" "$(basename $CR)"
if (( WORKER )); then cp -a vueweb/dist $K/dist; cp -a mobile-h5/dist $K/h5dist; cp -a survey-service/h5/dist $K/svdist; fi
for t in code dirs env cron; do gzip -t $K/$t.tgz; done
[[ $(tar tzf $K/code.tgz | wc -l) == $(wc -l < $K/had) ]] || { echo "备份文件数不对"; exit 1; }
date > $K/done; echo "$ME 已备份：$(wc -l < $K/had) 个旧文件，$(wc -l < $K/new) 个是新增，.env $(wc -l < $K/envs) 份，$(du -sh $K | cut -f1)"
