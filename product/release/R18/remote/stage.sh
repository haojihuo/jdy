# 入口机、应用机：fe.tar 已放好。新产物铺到 dist.new，并提前把新文件补进现用目录。还没切换
set -euo pipefail; export LC_ALL=C; B=${R18_B:-/root/r18}; cd $B; [[ "$(md5sum < fe.tar | cut -d' ' -f1)" == "$1" ]] || { echo "产物包不完整"; exit 1; }
[[ ! -e o ]] || mv o o.$(date +%s); mkdir o; tar xf fe.tar -C o
J=${R18_J:-/opt/jdy2}
for t in "vueweb/dist dist" "mobile-h5/dist h5dist" "survey-service/h5/dist svdist"; do read -r s n <<< "$t"; D=$J/$s; [[ $n != svdist || -d $J/billing-service ]] || continue;   # 问卷页面由应用机出，入口机没有
  [[ -f $D/index.html ]] || { echo "没有 $D"; exit 1; }
  [[ -d bak-$n ]] || cp -a $D bak-$n
  [[ ! -e $D.new ]] || mv $D.new $B/new-$n.$(date +%s)
  cp -a bak-$n $D.new; find $D.new/assets -name 'pin-*' -delete; tar xzf o/$n.tgz --no-same-owner -C $D.new; chmod -R a+rX,go-w $D.new
  (cd $D.new; md5sum -c --quiet $B/o/$n.md5); cp -a --update=none $D.new/assets/. $D/assets/; done
echo "$(hostname -I | cut -d' ' -f1) 产物就位"
