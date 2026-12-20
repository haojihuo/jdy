# switch.sh go | back：产物目录改名，瞬间完成
set -euo pipefail; B=${R18_B:-/root/r18}; J=${R18_J:-/opt/jdy2}; T=$(date +%s)
for n in vueweb mobile-h5 survey-service/h5; do D=$J/$n/dist; k=${n//\//-}; m=h5dist; [[ $n != survey* ]] || { m=svdist; [[ -d $J/billing-service ]] || continue; }   # 问卷页面入口机没有
  case "${1:?}" in
    go)   if [[ ! -d $D.new && -d $D.r18old && $n == vueweb ]] && grep -qF "$(cat $B/o/index)" $D/index.html; then echo "$n 已经切过"; continue; fi
          if [[ ! -d $D.new && -d $D.r18old && $n != vueweb ]] && (cd $D; md5sum -c --quiet --ignore-missing $B/o/$m.md5 >/dev/null 2>&1); then echo "$n 已经切过"; continue; fi   # 断线重连会再跑一遍
          [[ -d $D.new ]] || { echo "$n 没有待切换的产物"; exit 1; }; [[ ! -e $D.r18old ]] || mv $D.r18old $B/old-$k.$T; mv $D $D.r18old; mv $D.new $D;;
    back) [[ -d $D.r18old ]] || { echo "$n 没切换过"; continue; }; cp -a --update=none $D/assets/. $D.r18old/assets/; mv $D $B/bad-$k.$T; mv $D.r18old $D;;
    *) exit 2;; esac; done
echo "$(hostname -I | cut -d' ' -f1) 前端 $(grep -o 'index-[A-Za-z0-9_-]*\.js' $J/vueweb/dist/index.html | head -1)"
