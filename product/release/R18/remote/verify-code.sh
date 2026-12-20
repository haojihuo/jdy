# 打开代码备份核实：逐个解开和线上比。备份刚做完、还没换代码时跑
source "$(dirname "$0")/common.sh"; K=$B/bak; ls -la $K | awk '{print $5,$9}'; for t in code dirs env cron; do echo "$t.tgz $(tar tzf $K/$t.tgz | wc -l) 项"; done
if [[ -d $J/hardsys ]]; then { tar tzf $K/env.tgz; tar tzf $K/dirs.tgz; tar tzf $K/cron.tgz; tar tzf $K/code.tgz; } | grep -iE '(^|/)hardsys(/|$)|jdy2-hs|hs-worker' && { echo 含写死系统; exit 1; }; fi   # 只有开发服有
[[ -s $K/had && -s $K/envs ]] || { echo "备份清单是空的"; exit 1; }
T=$(mktemp -d $B/v.XXXX); tar xzf $K/code.tgz -C $T; n=0; while read -r p; do cmp -s $T/$p $J/$p || { echo "和线上不同 $p"; n=1; }; done < $K/had; [[ $n == 0 ]] && echo "代码备份逐个解开比对，和线上一致 $(wc -l < $K/had)"
tar xzf $K/env.tgz -C $T; for f in jdy2.conf $(cat $K/envs); do cmp -s $T/$f $J/$f || { echo "配置不同 $f"; n=1; }; done
mkdir $T/c; tar xzf $K/cron.tgz -C $T/c; diff -rq $T/c/cron.d $CR -x 'jdy2-hs*' || n=1
tar xzf $K/dirs.tgz -C $T/c; for d in bin overlay packages; do diff -rq $T/c/$d $J/$d -x node_modules -x vendor -x 'hardsys*' -x hs-worker.sh -x '10-hardsys*' > $T/d || { echo "目录备份不同 $d"; head -3 $T/d; n=1; }; done
if (( WORKER )); then diff -rq $K/dist $J/vueweb/dist && diff -rq $K/h5dist $J/mobile-h5/dist && diff -rq $K/svdist $J/survey-service/h5/dist && echo "前端产物一致 $(find $K/dist $K/h5dist -type f | wc -l) 个" || n=1; fi
aside $T; [[ $n == 0 ]] || { echo "$ME 备份核实没过"; exit 1; }; echo "$ME 备份已打开核实：旧代码 $(wc -l < $K/had) 个、配置 $(( $(wc -l < $K/envs) + 1 )) 份、定时任务 $(ls $CR | wc -l) 个，都和线上一致" 
