# 只读：这台机器上每个部分现在是新版、旧版还是只换了一半。发布或回退中途失败时用它看清楚每台停在哪
source "$(dirname "$0")/common.sh"; declare -A nw od; keys=""
note() { local k=$1 f=$2 o=$3 w=$4 s; s=$(sum "$f"); [[ " $keys " == *" $k "* ]] || keys+=" $k"; if [[ $s == "$w" ]]; then nw[$k]=$(( ${nw[$k]:-0} + 1 )); elif [[ $s == "$o" ]]; then od[$k]=$(( ${od[$k]:-0} + 1 )); else od[$k]=$(( ${od[$k]:-0} + 1 )); bad="${bad:-} ${f#$J/}"; fi; }
while IFS=$'\t' read -r a p o w _; do case $p in overlay/*|server/*|mobile-h5/*|*/database/migrations/*) continue;; esac; [[ $a != D ]] || w=-; note "${p%%/*}" "$J/$p" "$o" "$w"; done < <(list "")
declare -A b4; while read -r m p; do b4[$p]=$m; done < "$X/newcube.before.md5"
while read -r m p; do [[ $p == */database/migrations/* ]] || { k=$(cut -d/ -f2-3 <<< "$p"); [[ $k == services/* ]] || k=backend; note "${k#services/}" "$J/$p" "${b4[$p]:--}" "$m"; }; done < "$X/newcube.after.md5"
n=""; o=""; h=""; for k in $keys; do if [[ ${od[$k]:-0} == 0 ]]; then n+=" $k"; elif [[ ${nw[$k]:-0} == 0 ]]; then o+=" $k"; else h+=" $k(${nw[$k]}新/${od[$k]}旧)"; fi; done
echo "== $ME 新版：${n:- 无}"; echo "   旧版：${o:- 无}"; [[ -z $h ]] || echo "   只换了一半：$h"; [[ -z ${bad:-} ]] || echo "   既不是新也不是旧：$bad"; echo "   $(bash "$X/nginx.sh" state)"
