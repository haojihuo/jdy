#!/usr/bin/env bash
# 收紧开发服上的目录权限：只改权限位，不改属主、不读内容、不重启任何服务。
#   tighten-perms.sh dry | go | rollback      （R=<假根目录> 用来演练）
set -Eeuo pipefail
R=${R:-}; O=$R/opt/jdy2; BK=$R/root/jdy2-rel/xhd-perm; CMD=${1:?dry|go|rollback}
# page-service 顶层是 777：本机任何用户都能把里面的 app、public 换掉，等于能以 nginx 的身份跑代码；
# 它的配置缓存（里面有全部口令）也因此谁都能读。其他服务的 bootstrap/cache 都是 2770，照它们改。
RUN="$O/page-service/bootstrap/cache $O/page-service/storage/logs $O/page-service/storage/framework"
WIDE="$O/page-service $O/hardsys/tools $O/hardsys/build $O/hardsys/evals"
list() { # 旧权限<TAB>新权限<TAB>路径；符号链接不碰
  local p m n
  { for d in $RUN; do if [[ -d $d ]]; then stat -c $'%a\t2770\t%n' "$d"; fi; done   # 只改最上面一层就够：外人进不去，里面不用逐个改（缓存目录随时在增删）
    for d in $WIDE; do if [[ -d $d ]]; then find "$d" -xdev \( -path "$O/page-service/bootstrap/cache" -o -path "$O/page-service/storage/logs" -o -path "$O/page-service/storage/framework" \) -prune -o ! -type l -perm /002 -printf '%m\t-\t%p\n'; fi; done
    for f in "$O"/page-service/bootstrap/cache/*.php; do if [[ -f $f ]]; then stat -c $'%a\t640\t%n' "$f"; fi; done
  } | while IFS=$'\t' read -r m n p; do
    [[ $n != - ]] || n=$(printf '%o' $(( 8#$m & ~8#022 )))   # 去掉「其他人可写」和「同组可写」，属主不变
    [[ $m == "$n" ]] || printf '%s\t%s\t%s\n' "$m" "$n" "$p"; done; }
case $CMD in
dry) list | awk -F'\t' '{print $1" → "$2}' | sort | uniq -c; echo "其中："; list | awk -F'\t' -v o="$O/" '{sub(o,"",$3); print "  "$1" → "$2"  "$3}' | sed -n '1,45p';;
go) [[ ! -e $BK ]] || { echo "已经做过：$BK"; exit 1; }
  [[ -z $(find $WIDE -xdev -name $'*\n*' -print -quit 2>/dev/null) ]] || { echo "有带换行的文件名，停"; exit 1; }
  install -d -m 700 "$BK"; list > "$BK/modes.tsv"; [[ -s $BK/modes.tsv ]] || { echo "没有要改的"; rm -r "$BK"; exit 0; }
  while IFS=$'\t' read -r m n p; do chmod "$n" "$p"; done < "$BK/modes.tsv"
  left=$(list | wc -l); echo "改了 $(wc -l < "$BK/modes.tsv") 处，还剩 $left 处"; [[ $left == 0 ]];;
rollback) [[ -f $BK/modes.tsv ]] || { echo "没做过，不用退"; exit 0; }
  while IFS=$'\t' read -r m n p; do [[ ! -e $p ]] || chmod "00$m" "$p"; done < "$BK/modes.tsv"   # 前面补 00：不补的话 chmod 不会去掉目录上的 2（继承组）位
  mv "$BK" "$BK.rolled-$(date +%s)"; echo "权限已放回";;
*) echo "用法 dry|go|rollback"; exit 1;;
esac
