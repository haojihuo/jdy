# 只读：发布前（before）确认线上还是生成清单时的样子；发布后（after）确认已是新版
source "$(dirname "$0")/common.sh"; W=${1:-before}; n=0; bad=0
chk() { n=$((n+1)); [[ "$(sum "$1")" == "$2" ]] || { bad=$((bad+1)); (( bad > 15 )) || echo "  不符 $1"; }; }
while IFS=$'\t' read -r a p o w _; do
  if skip "$p"; then continue; fi
  case "$p" in overlay/*) continue;; server/*) f=$J/bin/${p#server/};; mobile-h5/*) (( WORKER )) || continue; f=$J/$p;; *) f=$J/$p;; esac
  if [[ $W == rolled && $p == */database/migrations/* ]]; then continue; fi   # 回退后迁移文件留着，表不退
  if [[ $W != after ]]; then chk "$f" "$o"; elif [[ $a == D ]]; then chk "$f" -; else chk "$f" "$w"; fi
  v=$(kit "$p"); if [[ -n $v ]]; then if [[ $W != after ]]; then chk "$J/$v" "$o"; elif [[ $a == D ]]; then chk "$J/$v" -; else chk "$J/$v" "$w"; fi; fi
done < <(list "")
t="newcube"; (( ! WORKER )) || t="newcube vueweb"
[[ $W == after ]] && L=after || L=before
for d in $t; do while read -r m p; do [[ $W == rolled && $p == */database/migrations/* ]] || chk "$J/$p" "$m"; done < "$X/$d.$L.md5"; done
echo "$ME 核对（$W）：$n 个文件，不符 $bad 个"; (( bad == 0 ))
