# switch.sh go | back：产物目录改名，瞬间完成
set -euo pipefail; B=/root/r16-20261216; T=$(date +%s)
for n in vueweb mobile-h5; do D=/opt/jdy2/$n/dist
  case "${1:?}" in
    go)   if [[ ! -d $D.new && -d $D.r16old && $n == vueweb ]] && grep -qF "$(cat $B/o/index)" $D/index.html; then echo "$n 已经切过"; continue; fi
          if [[ ! -d $D.new && -d $D.r16old && $n == mobile-h5 ]] && (cd $D; md5sum -c --quiet --ignore-missing $B/o/h5dist.md5 >/dev/null 2>&1); then echo "$n 已经切过"; continue; fi   # 断线重连会再跑一遍
          [[ -d $D.new ]] || { echo "$n 没有待切换的产物"; exit 1; }; [[ ! -e $D.r16old ]] || mv $D.r16old $B/old-$n.$T; mv $D $D.r16old; mv $D.new $D;;
    back) [[ -d $D.r16old ]] || { echo "$n 没切换过"; continue; }; cp -a --update=none $D/assets/. $D.r16old/assets/; mv $D $B/bad-$n.$T; mv $D.r16old $D;;
    *) exit 2;; esac; done
echo "$(hostname -I | cut -d' ' -f1) 前端 $(grep -o 'index-[A-Za-z0-9_-]*\.js' /opt/jdy2/vueweb/dist/index.html | head -1)"
