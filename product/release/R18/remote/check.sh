# 只读：发布前（before）确认线上还是生成清单时的样子；发布后（after）确认已是新版
source "$(dirname "$0")/common.sh"; W=${1:-before}; n=0; bad=0
chk() { n=$((n+1)); [[ "$(sum "$1")" == "$2" ]] || { bad=$((bad+1)); (( bad > 15 )) || echo "  不符 $1"; }; }
while IFS=$'\t' read -r a p o w _; do
  if skip "$p"; then continue; fi
  t=${p%%/*}; if [[ $t == *-service && ! -f $J/$t/artisan && ! -f $J/$t/package.json ]]; then continue; fi   # 这台没装这个服务（正式站 6、7 号机没有 site-service），和 service.sh 一样跳过（12-17 上线时查出，下一包带）
  case "$p" in overlay/*) continue;; server/*) f=$J/bin/${p#server/};; mobile-h5/*) (( WORKER )) || continue; f=$J/$p;; *) f=$J/$p;; esac
  if [[ $W == rolled && $p == */database/migrations/* ]]; then continue; fi   # 回退后迁移文件留着，表不退
  if [[ $W == before && $p == */database/migrations/* && -n $w && "$(sum "$f")" == "$w" ]]; then n=$((n+1)); continue; fi   # 整体回退后再发：迁移文件是回退时故意留下的新版，算对
  if [[ $W != after ]]; then chk "$f" "$o"; elif [[ $a == D ]]; then chk "$f" -; else chk "$f" "$w"; fi
  v=$(kit "$p"); if [[ -n $v ]]; then if [[ $W != after ]]; then chk "$J/$v" "$o"; elif [[ $a == D ]]; then chk "$J/$v" -; else chk "$J/$v" "$w"; fi; fi
done < <(list "")
if ! skip log-service; then r=$(list log-service/ops/log-digest.php | cut -f3,4); if [[ -n $r ]]; then [[ $W == after ]] && r=${r#*$'\t'} || r=${r%$'\t'*}; chk $J/bin/log-digest.php "$r"; fi; fi
t="newcube"; (( ! WORKER )) || t="newcube vueweb"
[[ $W == after ]] && L=after || L=before
for d in $t; do while read -r m p; do [[ $W == rolled && $p == */database/migrations/* ]] && continue
  if [[ $W == before && $p == */database/migrations/* ]] && grep -qxF -e "$(sum "$J/$p")  $p" "$X/$d.after.md5"; then n=$((n+1)); continue; fi   # 同上：回退留下的新版迁移
  chk "$J/$p" "$m"; done < "$X/$d.$L.md5"; done
echo "$ME 核对（$W）：$n 个文件，不符 $bad 个"; (( bad == 0 ))
