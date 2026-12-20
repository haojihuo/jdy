#!/usr/bin/env bash
# R16 正式站发布。在用户这台电脑上跑。每一步单独执行，看完输出再走下一步。
#   只读：  r16.sh ready（连通、磁盘、线上现状、上传包）  r16.sh check before|after   r16.sh smoke
#          r16.sh gate（历史付款关口：已付款未开通、充值单、公众号、审批兜底；只出编号和数量）
#          r16.sh final（发布后总核对：五台机版本一致、登录页、健康检查、错误日志）
#   会写：  要先 export R16_GO=正式站 ，否则拒绝
#     upload → backup → fe-build → migrate → billing → installer → market → partner → ops → ai → gateway → fe-pull → fe-stage → fe-switch → clean
#     hold / unhold：暂停、恢复合作伙伴的定时任务（历史单没决定前不让轮询碰）
#     回退：fe-back（只退前端）   rollback [服务目录…]（代码和配置）
set -uo pipefail; cd "$(dirname "$0")"; W=${R16_WORK:-$HOME/.jdy2-r16}/prod; PK=$W/r16.tgz; B=/root/r16-20261216; E0=root@110.42.0.134
PUB=${R16_PUB-https://jdy.jdyclouds.com}
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ControlPath=none -o ServerAliveInterval=10)
al() { perl -e 'alarm shift; exec @ARGV' "$@"; }
die() { echo "停：$*" >&2; exit 1; }
on() { local h=$1 s=$2; shift 2; if [[ $h == edge ]]; then al "$s" ssh "${O[@]}" $E0 "$@"; else al "$s" ssh "${O[@]}" -o "ProxyCommand=ssh -o BatchMode=yes -o ControlPath=none -W %h:%p $E0" root@172.16.0.$h "$@"; fi; }
try() { local i r; for i in 1 2 3 4; do on "$@"; r=$?; [[ $r == 255 ]] || return $r; sleep 4; done; return 255; }   # 只重试连不上，不重试执行失败
tryf() { local i r f=$1; shift; [[ -s $f ]] || { echo "缺 $f"; return 1; }; for i in 1 2 3 4; do on "$@" < "$f"; r=$?; [[ $r == 255 ]] || return $r; sleep 4; done; return 255; }   # 脚本从标准输入送时用它：重连必须重新打开文件，否则第二次送的是空的还显示成功
go() { [[ "${R16_GO:-}" == 正式站 ]] || die "这一步会改正式站。确认后先 export R16_GO=正式站"; }
send() {   # send <机器> <本机文件> <远端文件>：1MB 一块，逐块核对（时间主要花在握手，每次约 9 秒）
  local h=$1 f=$2 t=$3 d m c n i r; d=$(mktemp -d "$W/ck.XXXXXX"); split -b 1000000 "$f" "$d/p."; m=$(md5 -q "$f")
  try "$h" 40 "mkdir -p -m 700 $B/ck; find $B/ck -type f -delete" </dev/null || return 1
  for c in "$d"/p.*; do n=${c##*/}; for i in 1 2 3 4 5 6 7 8; do r=$(on "$h" 60 "cat > $B/ck/$n; md5sum < $B/ck/$n" < "$c" 2>/dev/null); [[ "${r%% *}" == "$(md5 -q "$c")" ]] && continue 2; done; echo "$h 传 $n 失败"; return 1; done
  try "$h" 60 "cat $B/ck/p.* > $t && md5sum $t" </dev/null | grep "$m" >/dev/null && echo "$h 已收到 $(basename "$t")"; }
all() { local h f=0; for h in "${@:3}"; do try "$h" "$1" "$2" </dev/null || { echo "$h 失败"; f=1; break; }; done; return $f; }
par() {   # par <秒> <命令> <机器…>：几台同时跑，输出按机器分开；只用于只读核对和备份，换代码仍逐台。PF=本机脚本 时从标准输入送脚本
  local s=$1 c=$2 h d f=0; shift 2; d=$(mktemp -d "$W/par.XXXXXX")
  for h in "$@"; do ( if [[ -n "${PF:-}" ]]; then tryf "$PF" "$h" "$s" "$c"; else try "$h" "$s" "$c" </dev/null; fi > "$d/$h" 2>&1; echo $? > "$d/$h.rc" ) & done; wait
  for h in "$@"; do cat "$d/$h"; [[ "$(cat "$d/$h.rc" 2>/dev/null)" == 0 ]] || { echo "$h 失败"; f=1; }; done; return $f; }
dep() {   # 顺序不许乱：后面的依赖前面的新接口
  local need; case $1 in market|partner) need='billing-service/app/Billing/Payments/OnlinePayments.php installer-service/app/Market/Services/MarketTasks.php';; ai|gateway) need='partner-service/app/Modules/Core/Services/LaunchService.php market-service/app/Modules/License/Services/InstallRecovery.php';; *) return 0;; esac
  par 60 "cd $B/x && for f in $need; do grep -q \"	\$f	\" list.tsv || continue; [ \"\$(md5sum < tree/\$f)\" = \"\$(md5sum < /opt/jdy2/\$f)\" ] || { echo \"\$f 还不是新版\"; exit 1; }; done" 6 7 9 || die "先发前面的服务，再发 $1"; }
gate() {
  local f=$W/gate.txt n r8 r9; : > "$f"
  r8=$(bash gate-db.sh | try 8 90 'bash -s') || die "核查没跑成，不能当成没有"; echo "$r8"
  grep -q '核查跑完' <<< "$r8" || die "核查没跑完，不能当成没有"
  n=$(awk '/^合计/{print $2}' <<< "$r8"); echo "$(date +%s) $n" > "$f"
  if [[ "$n" == 0 ]]; then echo "关口通过：没有会被自动处理的历史单"; else cat <<'T'
关口没过：上面这些单会被新版的轮询自动处理——第 1、4 段已付的会直接开通或入账，对不上的给平台建待办；第 5 段的会按原策略退款；
第 6、7 段没付的会补单号或关掉；新旧两张都付了的，后一张退回企业余额。列给用户看，由用户决定。
没决定前：先执行 hold（停掉合作伙伴定时任务），再发 partner；用户同意自动处理后执行 unhold。
T
  fi; }
gate_ok() { local t n; read -r t n < "$W/gate.txt" 2>/dev/null || die "先跑 r16.sh gate"; (( $(date +%s) - t < 7200 )) || die "关口结果超过 2 小时，重跑 r16.sh gate"
  [[ "$n" == 0 ]] || try 9 20 "! grep -qE '^\* .*partner-task' /etc/cron.d/jdy2-partner" </dev/null || die "有 $n 笔历史单会被自动处理：先 r16.sh hold，或等用户决定"; }
rs() { echo "bash $B/x/$1"; }
svc() { go; [[ $1 == billing || $1 == installer ]] || dep $1; try 9 400 "$(rs "service.sh $1")" </dev/null || die "$1 在任务机失败，应用机还没动"; all 400 "$(rs "service.sh $1")" 6 7 || die "$1 失败：看上面的输出，用 rollback 退这个服务"; smoke; }
smoke() { try 9 60 'for p in 8081/up 9213/up 9225/up 9226/up 9227/up 9229/up; do for h in 172.16.0.6 172.16.0.7; do c=$(curl -s -o /dev/null -m 8 -w "%{http_code}" http://$h:$p); [[ $c == 200 ]] || echo "  $h:$p = $c"; done; done; echo 应用机健康检查完' </dev/null
  for u in / /m/ /api/v1/auth/me /api/v1/market/products /api/v1/weixin/bind/status /api/v1/ops/launch; do echo "  公网 $u $(curl -s -o /dev/null -m 15 -w '%{http_code}' https://jdy.jdyclouds.com$u)"; done
  par 60 'cd /opt/jdy2; n=0; for f in $(find . -path "*/storage/logs/*.log" -mmin -10 -not -path "./src/*" 2>/dev/null); do c=$(awk -v t="$(TZ=Asia/Shanghai date -d "-10 min" "+[%F %T")" "substr(\$0,1,20)>=t" "$f" | grep -cE "\.(ERROR|CRITICAL|EMERGENCY):"); [ "$c" = 0 ] || echo "  $f 近 10 分钟错误 $c"; done; echo "$(hostname -I | cut -d" " -f1) 日志看完"' 6 7 9; }
case "${1:-}" in
  ready) [[ -f $PK ]] || die "没有发布包，先 python3 r16.py all"; [[ ! -f $W/bad.txt ]] || die "清单核对还有问题：$W/bad.txt"; [[ "$(md5 -q "$PK")" == "$(cat "$W/r16.tgz.md5")" ]] || die "包被改过"; ls -l "$PK"
    for h in 6 7 8 9 edge; do try $h 40 'echo "$(hostname -I | cut -d" " -f1) 空闲 $(df -h /opt | tail -1 | awk "{print \$4}") 负载 $(cut -d" " -f1 /proc/loadavg)"' </dev/null; done;;
  upload) go; for h in 6 7 9; do try $h 30 "mkdir -p -m 700 $B" </dev/null; send $h "$PK" $B/r16.tgz & done; wait
    par 60 "cd $B && [ \"\$(md5sum < r16.tgz | cut -d' ' -f1)\" = $(cat "$W/r16.tgz.md5") ] && { [ ! -e x ] || mv x x.\$(date +%s); } && mkdir x && tar xzf r16.tgz -C x && bash x/check.sh before" 6 7 9 || die "线上和清单对不上：有人动过线上，重新 python3 r16.py all";;
  check) par 120 "$(rs "check.sh ${2:-before}")" 6 7 9;;
  backup) go; par 400 "$(rs backup.sh)" 6 7 9 || die 备份失败; par 400 "$(rs verify-code.sh)" 6 7 9 || die "代码备份打开核对没过"; tryf remote/backup-db.sh 8 500 'bash -s' | tee /dev/stderr | grep 库备份完整 >/dev/null || die 库备份失败;;
  migrate) go; try 9 300 "$(rs migrate.sh)" </dev/null | tee /dev/stderr | grep R16_MIGRATED >/dev/null || die "迁移失败：旧代码还在跑，业务不受影响，先查原因";;
  gate) gate;;
  hold) go; try 9 60 "sed -i 's/^\* \(.*partner-task\.sh\)/#R16暂停 * \1/' /etc/cron.d/jdy2-partner; for i in \$(seq 20); do pgrep -f 'partner-service/artisan' >/dev/null || break; sleep 2; done; grep partner-task /etc/cron.d/jdy2-partner" </dev/null; echo "已停。停着的时候：续费提醒、流程超时、线索分配、伙伴通知都不跑，别停过夜";;
  unhold) go; try 9 20 "sed -i 's/^#R16暂停 //' /etc/cron.d/jdy2-partner; grep -c '^\* .*partner-task' /etc/cron.d/jdy2-partner" </dev/null;;
  partner) go; gate_ok; svc partner;;
  billing|installer|market|ops|ai|gateway) svc "$1";;
  fe-build) go; try 9 60 "cd $B; setsid nohup bash x/frontend.sh > frontend.log 2>&1 < /dev/null & sleep 2; echo 已开始，约 8 到 15 分钟，用 fe-log 看" </dev/null;;
  fe-log) try 9 40 "tail -5 $B/frontend.log" </dev/null;;
  fe-pull) go; try 9 30 "grep -q R16_FE_DONE $B/frontend.log" </dev/null || die 前端还没构建完; m=$(try 9 30 "cat $B/fe.md5" </dev/null); for i in 1 2 3 4; do try 9 300 "cat $B/fe.tar" </dev/null > "$W/fe.tar"; [[ "$(md5 -q "$W/fe.tar")" == "$m" ]] && break; done; [[ "$(md5 -q "$W/fe.tar")" == "$m" ]] || die 下载不完整
    try edge 30 "mkdir -p -m 700 $B" </dev/null; send edge "$W/fe.tar" $B/fe.tar || die 传入口机失败;;
  fe-stage) go; m=$(md5 -q "$W/fe.tar"); n=pin-$(openssl rand -hex 12).tar   # 里面只有本来就公开的前端文件；一次性随机名，铺完就删
    tryf remote/stage.sh edge 120 "bash -s $m" || die 入口机; try edge 20 "install -m 644 $B/fe.tar /opt/jdy2/vueweb/dist/assets/$n" </dev/null
    for h in 6 7; do for i in 1 2 3 4 5; do try $h 150 "mkdir -p -m 700 $B; curl -s -f -m 120 -o $B/fe.tar https://jdy.jdyclouds.com/assets/$n; [ \"\$(md5sum < $B/fe.tar | cut -d' ' -f1)\" = $m ]" </dev/null && break; done; tryf remote/stage.sh $h 150 "bash -s $m" || f=1; done
    try edge 20 "find /opt/jdy2/vueweb/dist*/assets -name 'pin-*' -delete" </dev/null; [[ -z "${f:-}" ]] || die "应用机没铺好，线上还是旧版";;
  fe-switch) go; par 120 "$(rs 'check.sh after')" 6 7 || die '后端还没全部换新，前端不能先切'; for h in 6 7 edge; do tryf remote/switch.sh $h 40 'bash -s go' || die "$h 切换失败，执行 fe-back"; done; smoke;;
  fe-back) go; for h in edge 6 7; do tryf remote/switch.sh $h 40 'bash -s back'; done;;
  rollback) go; shift; [[ $# != 0 ]] || for h in edge 6 7; do tryf remote/switch.sh $h 40 'bash -s back'; done; for h in 6 7 9; do try $h 400 "bash $B/x/rollback.sh $*" </dev/null || echo "$h 回退没完成，逐条看输出"; done; smoke;;
  smoke) smoke;;
  final) f=0; o=""; a=$(PF=remote/final.sh par 200 'bash -s code' 6 7 9) || f=1; echo "$a"; o+=$(awk '/^== /{h=$2} /^版本/{print h, $0}' <<< "$a")$'\n'
    for x in "edge edge" "8 db"; do read -r h k <<< "$x"; r=$(tryf remote/final.sh $h 120 "bash -s $k") || f=1; echo "$r"; [[ $k != edge ]] || o+=$(grep '^版本' <<< "$r" | sed "s/^/$h /")$'\n'; done
    x=$(awk 'NF==4{n[$3]++; if (!(($3,$4) in s)) {s[$3,$4]; c[$3]++}} END{for (k in n) {if (c[k]>1) print "  几台机不一致：" k; w=(k ~ /^(vueweb|mobile-h5)$/)?4:3; if (n[k]!=w) print "  少一台没报：" k}; if (length(n)<12) print "  没比全，只有 " length(n) " 项"}' <<< "$o"); [[ -z $x ]] && echo "== 各机版本一致" || { echo "$x"; f=1; }
    if [[ -n $PUB ]]; then i=$(tar xOf "$W/fe.tar" ./index 2>/dev/null || tar xOf "$W/fe.tar" index); p=$(curl -s -m 20 "$PUB/"); grep -qF "$i" <<< "$p" || { echo "  公网首页不是新版"; f=1; }; [[ "$(curl -s -o /dev/null -m 30 -w '%{http_code}' "$PUB/assets/$i")" == 200 ]] || { echo "  公网主脚本打不开"; f=1; }
      c=$(curl -s -o /dev/null -m 20 -w '%{http_code}' -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{}' "$PUB/api/v1/auth/login"); [[ $c == 422 ]] || { echo "  登录接口空参数应答 $c，应为 422"; f=1; }; echo "== 公网登录页和登录接口看完"; fi
    smoke; [[ $f == 0 ]] && echo "总核对通过" || die "总核对没过，看上面「不对」和「不一致」的行";;
  clean) go; for h in 6 7 9 edge; do try $h 60 "cd $B && find . -maxdepth 1 -name 'fe.tar' -delete; find ck -type f -delete 2>/dev/null; du -sh $B" </dev/null; done;;
  *) sed -n 2,8p "$0";;
esac
