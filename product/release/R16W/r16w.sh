#!/usr/bin/env bash
# R16 热修：把在线文档编辑器文件补进正式站前端。只换前端静态文件，不动后端、数据库、配置、手机端。在用户这台电脑上跑。
#   只读：r16w.sh ready（核对包；要先 upload）   r16w.sh final（四台机逐个文件核对 + 公网真去取编辑器文件）
#   会写（要先 export R16W_GO=正式站）：  upload → ready → go     退回：back
set -uo pipefail; cd "$(dirname "$0")"; W=${R16W_WORK:-$HOME/.jdy2-r16w}; PK=$W/r16w.tgz; B=/root/r16w-20261216; E0=root@110.42.0.134; PUB=${R16W_PUB-https://jdy.jdyclouds.com}
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ControlPath=none -o ServerAliveInterval=10); HS="9 6 7 edge"
die() { echo "停：$*" >&2; exit 1; }
al() { perl -e 'alarm shift; exec @ARGV' "$@"; }
on() { local h=$1 s=$2; shift 2; if [[ $h == edge ]]; then al "$s" ssh "${O[@]}" $E0 "$@"; else al "$s" ssh "${O[@]}" -o "ProxyCommand=ssh -o BatchMode=yes -o ControlPath=none -W %h:%p $E0" root@172.16.0.$h "$@"; fi; }
try() { local i r; for i in 1 2 3 4; do on "$@" </dev/null; r=$?; [[ $r == 255 ]] || return $r; sleep 4; done; return 255; }   # 只重试连不上的
go() { [[ "${R16W_GO:-}" == 正式站 ]] || die "这一步会改正式站。确认后先 export R16W_GO=正式站"; }
w() { [[ $1 != 9 ]] || echo w; }
each() { local h f=0; for h in $HS; do try $h 150 "bash $B/x/fe.sh $1 $(w $h)" || { echo "$h 失败"; f=1; }; done; return $f; }
send() { local h=$1 d m c n i r; d=$(mktemp -d "$W/ck.XXXXXX"); split -b 200000 "$PK" "$d/p."; m=$(md5 -q "$PK"); try $h 40 "mkdir -p -m 700 $B/ck; find $B/ck -type f -delete" || return 1
  for c in "$d"/p.*; do n=${c##*/}; for i in 1 2 3 4 5 6 7 8; do r=$(on $h 60 "cat > $B/ck/$n; md5sum < $B/ck/$n" < "$c" 2>/dev/null); [[ "${r%% *}" == "$(md5 -q "$c")" ]] && continue 2; done; return 1; done
  try $h 60 "cd $B && cat ck/p.* > r16w.tgz && [ \"\$(md5sum < r16w.tgz | cut -d' ' -f1)\" = $m ] && { [ ! -e x ] || mv x x.\$(date +%s); } && mkdir x && tar xzf r16w.tgz -C x && echo $h 已收到"; }
pub() { local f=0 i p s n c d; i=$(tar xOzf "$PK" ./index.new); p=$(curl -s -m 20 "$PUB/weboffice"); grep -qF "$i" <<< "$p" || { echo "  公网首页不是热修版"; f=1; }
  n=$(tar xOzf "$PK" ./sdkname); d=$(tar xOzf "$PK" ./pagename); for s in "$i" "$d" "$n"; do c=$(curl -s -m 60 --compressed "$PUB/assets/$s" | md5); [[ "$c" == "$(tar xOzf "$PK" ./new.md5 | awk -v n="./assets/$s" '$2==n{print $1}')" ]] || { echo "  公网取到的 $s 不对"; f=1; }; done
  curl -s -m 60 --compressed "$PUB/assets/$d" | grep -F "$n" >/dev/null || { echo "  在线文档页没有指向编辑器文件"; f=1; }; [[ $f == 0 ]] && echo "公网：首页、主脚本、在线文档页、编辑器文件 $n 都对"; return $f; }
[[ -f $PK && "$(md5 -q "$PK")" == "$(cat 包.md5)" ]] || die "没有包，或包被改过"
case "${1:-}" in
  upload) go; for h in $HS; do send $h || echo "$h 传输失败"; done;;   # 一台一台传：上行慢，并发会全部超时
  ready) each before || die "有机器对不上，不要继续";;
  go) go; each before || die "有机器对不上，线上没动"; each stage || die "没铺好，线上还是旧版"
    for h in $HS; do try $h 60 "bash $B/x/fe.sh go $(w $h)" || die "$h 切换失败：执行 r16w.sh back"; done; pub || die "公网没过：执行 r16w.sh back";;
  back) go; f=0; for h in edge 7 6 9; do try $h 60 "bash $B/x/fe.sh back" || { echo "$h 没退成"; f=1; }; done; [[ $f == 0 ]] || die "有机器没退成，逐台看";;
  final) each after && pub && echo 总核对通过 || die 总核对没过;;
  *) sed -n '2,5p' "$0";; esac
