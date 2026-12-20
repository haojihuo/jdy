#!/usr/bin/env bash
# R18 正式站发布。在用户这台电脑上跑。每一步单独执行，看完输出再走下一步。
#   只读：  r18.sh ready   check before|after   smoke   final   where（每台每个服务停在新版还是旧版）   receipt-count   crontab-check   qrstudio-check
#          r18.sh staff-map（三台员工对照表：2 分钟内更新、内容一致、带停用名单）   patrol（日常巡检：对照表超过 10 分钟没更新就告警，退出码非 0）
#          r18.sh gate（待审的按订单退款、没编号的回单，都要是 0）   nginx-prep（核对 nginx，只写临时目录）
#          r18.sh file-mode（附件两个开关在三台上的配置值和实际值）   link-probe（真实请求：拦截档下去签名、改签名的附件地址必须 403）
#          file-mode-set <link|refs> <enforce|log> 会写：观察期过后切拦截用，切完自动跑真实请求
#   会写：  要先 export R18_GO=正式站 ，否则拒绝
#     upload → backup → nginx-prep → fe-build → migrate → gate → ops-key → ops（第一批：共享包和员工服务，发完自动等三台对照表）
#       → 【停：两位超管当面核对证件，在一台 ops 机上各跑一次 ops:staff-identity】→ people（核对、关自动登记）→ 第二批：billing → installer ai market partner docgen custops log survey → gateway（含 oss、数据工厂，后面自动接 nginx）→ page → weboffice → site
#       → fe-pull → fe-stage → fe-switch → receipt → crontab（含 XL 消息中心配置）→ qrstudio（XL、OB 的类，要网关已换）→ site-audit（XK，只读）→ guard-log（12 个服务的内部口令检查开始只记录，从这天起算 7 天）→ clean
#     回退：fe-back   nginx-back   receipt-back   crontab-back   qrstudio-back   rollback [服务目录…]（不带参数 = 整体）   rollback-keep-billing（整体回退，只留下 billing）
#     page 退回旧版以后：page-scope（只读，数有多少页面清单里多了 data_scope）   page-scope-clean（会写：去掉它，页面才能再保存和发布；先留底）   page-scope-restore（再发新版以后放回去）
#   oss 和 nginx 同发同退：gateway 换完代码马上换 nginx；退网关、oss 或整体回退时先退 nginx 再退代码，脚本自己排好
set -uo pipefail; cd "$(dirname "$0")"; W=${R18_WORK:-$HOME/.jdy2-r18}/prod; PK=$W/r18.tgz; B=/root/r18; J0=/opt/jdy2; E0=root@110.42.0.134
PUB=${R18_PUB-https://jdy.jdyclouds.com}
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ControlPath=none -o ServerAliveInterval=10)
al() { perl -e 'alarm shift; exec @ARGV' "$@"; }
die() { echo "停：$*" >&2; exit 1; }
on() { local h=$1 s=$2; shift 2; if [[ $h == edge ]]; then al "$s" ssh "${O[@]}" $E0 "$@"; else al "$s" ssh "${O[@]}" -o "ProxyCommand=ssh -o BatchMode=yes -o ControlPath=none -W %h:%p $E0" root@172.16.0.$h "$@"; fi; }
try() { local i r; for i in 1 2 3 4; do on "$@"; r=$?; [[ $r == 255 ]] || return $r; sleep 4; done; return 255; }   # 只重试连不上，不重试执行失败
tryf() { local i r f=$1; shift; [[ -s $f ]] || { echo "缺 $f"; return 1; }; for i in 1 2 3 4; do on "$@" < "$f"; r=$?; [[ $r == 255 ]] || return $r; sleep 4; done; return 255; }   # 脚本从标准输入送时用它：重连必须重新打开文件，否则第二次送的是空的还显示成功
go() { [[ "${R18_GO:-}" == 正式站 ]] || die "这一步会改正式站。确认后先 export R18_GO=正式站"; }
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
gate() {
  local a b; a=$(try 9 40 "cd /opt/jdy2/billing-service && php $B/x/guard.php pending" </dev/null) && b=$(try 9 40 "cd /opt/jdy2/billing-service && php $B/x/guard.php receipts" </dev/null) || die "核查没跑成，不能当成没有"
  [[ $a =~ ^[0-9]+$ && $b =~ ^[0-9]+$ ]] || die "核查结果不是数字，不能当成没有"
  echo "待审的按订单退款 $a 笔（不为 0：让财务先驳回或处理完）；有回单没编号的充值单 $b 笔（不为 0：搬回单前要补编号）"; echo "$(date +%s) $a" > "$W/gate.txt"; }
gate_ok() { local t n; read -r t n < "$W/gate.txt" 2>/dev/null || die "先跑 r18.sh gate"; (( $(date +%s) - t < 7200 )) || die "关口结果超过 2 小时，重跑 r18.sh gate"; [[ "$n" == 0 ]] || die "还有 $n 笔待审的按订单退款：新版批不了这种旧单，先让财务处理完"; }
dep() {   # 顺序不许乱。迁移没跑不许换代码；billing 最先；weboffice、site、前端要等网关和 nginx
  try 9 20 "test -f $B/migrated" </dev/null || die "先跑 migrate"
  local need=billing-service/app/Billing/OrderRefundService.php; [[ $1 != page ]] || need+=' ai-service/app/Http/Controllers/ToolsController.php newcube/services/datafactory-service/app/Services/Dashboard/DashboardOutputQueryService.php newcube/services/forms-service/app/Support/Jdy2DashboardCountsEndpoint.php'   # page 要问 ai 授权；数据流的权限信息要数据工厂新版才有，所以网关那组（含数据工厂、表单、企业）先发
  if [[ $1 == ops ]]; then ops_key || die "证件密钥三台不一致或没有：先 r18.sh ops-key"; return 0; fi
  # XF：换第二批之前，两位超管要登记完证件、对照表三台都带上、自动登记已关（r18.sh people 通过后三台各留一个标记）
  par 30 "test -f $B/people-ok" 6 7 9 >/dev/null || die "两位超管还没登记证件，或 r18.sh people 没通过。现在换 $1，没登记证件的人会全部审不了"
  staff_map 120 1 || die "员工对照表没过：先 r18.sh ops，再处理上面的原因。现在换 $1，双人审核会全部被拒"
  case $1 in billing) gate_ok; return 0;; weboffice|site) ngx_on; need+=' overlay/newcube/backend/config/jdy2_files.php';; esac
  par 60 "cd $B/x && for f in $need; do [ \"\$(md5sum < tree/\$f)\" = \"\$(md5sum < /opt/jdy2/\${f#overlay/})\" ] || { echo \"\$f 还不是新版\"; exit 1; }; done" 6 7 9 || die "先发前面的服务，再发 $1"; }
staff_map() {   # staff_map <最多多少秒没更新> <看几次，每次隔 35 秒>：三台都新、都带停用名单、内容一致、定时任务在、服务读得到、时钟差不超过 5 分钟
  local lim=$1 k=$2 i o b; for ((i=1; i<=k; i++)); do o=$(par 30 "$(rs staff-map.sh)" 6 7 9); b=$?
    (( b )) || o+=$'\n'$(awk -v lim=$lim -v pm=${R18_PEOPLE:-0} '$1=="对照表"{n++; if (!lo||$3<lo) lo=$3; if ($3>hi) hi=$3; fp[$7]; if ($4==-1) print "  不对：" $2 " 没有对照表或者坏了"; else if ($4==-2) print "  不对：" $2 " 写的时间在将来，时钟不对"; else if ($4>lim) print "  不对：" $2 " 已经 " $4 " 秒没更新（上限 " lim "）"; if ($4>=0&&$5==0) print "  不对：" $2 " 里一个员工都没有"; if ($4>=0&&$6=="-") print "  不对：" $2 " 没有停用名单，还是旧版员工服务写的"; if ($8!=1) print "  不对：" $2 " 的定时任务没在跑"; if (pm>0&&($10=="-"||$10<pm)) print "  不对：" $2 " 对照表里登记了证件的员工 " $10 " 人，要至少 " pm; if ($9!=1) print "  不对：" $2 " 服务账号读不了"} END{c=0; for (x in fp) c++; if (n!=3) print "  不对：只收到 " n+0 " 台"; if (c>1) print "  不对：几台内容不一致"; if (hi-lo>300) print "  不对：几台时钟差 " hi-lo " 秒"}' <<< "$o")
    echo "$o" | grep .; grep -q 不对 <<< "$o" || (( b )) || { echo "员工对照表三台一致"; return 0; }; (( i == k )) || { echo "  等下一轮定时任务…"; sleep ${R18_WAIT:-35}; }; done; return 1; }
CH='edge 6 7 9'; BH='9 7 6 edge'
ngx_on() { par 30 "test -f $B/ngx/on" $CH >/dev/null || die "nginx 还没全部换新：先 r18.sh nginx"; }
ngx() {   # 换 nginx：入口机先，代码机后；哪台失败，已换的全部换回
  local h; par 120 "$(rs 'nginx.sh prep')" $CH || die "nginx 核对没过，线上 nginx 没动"
  par 60 "$(rs 'nginx.sh can')" 6 7 9 || die "代码没全部换新，nginx 什么都没动。先 r18.sh gateway"
  for h in $CH; do try $h 120 "$(rs 'nginx.sh go')" </dev/null && continue
    echo "$h 换 nginx 失败，把已换的全部换回"; ngx_back || die "还有机器没换回，马上处理上面那台"
    die "nginx 已全部换回旧版。新代码配旧 nginx 附件照常能打开，只是没有新的验权。查清后重跑 r18.sh nginx；不发了就 r18.sh rollback newcube page-service"; done; echo "nginx 四台都换新了"; }
ngx_back() { local h f=0; for h in $BH; do try $h 120 "$(rs 'nginx.sh back')" </dev/null || { echo "  $h 没换回"; f=1; }; done; return $f; }
webdoc() {   # 在线文档：从公网真的取页面脚本和编辑器文件，逐字节和产物包比
  local s p x c f=0; [[ -n $PUB ]] || return 0; { read -r s; read -r p; } < <(tar xOf "$W/fe.tar" ./weboffice 2>/dev/null) || { echo "  不对：产物包里没有在线文档编辑器文件"; return 1; }
  for x in "$s" "$p"; do c=$(curl -s -m 60 --compressed "$PUB/assets/$x" | md5); [[ "$c" == "$(tar xOf "$W/fe.tar" ./dist.md5 | awk -v n="./assets/$x" '$2==n{print $1}')" ]] || { echo "  不对：公网取到的 $x 和产物不一样"; f=1; }; done
  curl -s -m 60 --compressed "$PUB/assets/$p" | grep -F "$s" >/dev/null || { echo "  不对：在线文档页没有指向编辑器文件"; f=1; }; (( f )) || echo "== 在线文档页能取到编辑器文件 $s"; return $f; }
svpage() {   # 问卷填写页：公网首页指向的脚本是新的，每个文件和产物一样
  local f=0 m x h i; [[ -n $PUB ]] || return 0; m=$(tar xOf "$W/fe.tar" ./svdist.md5 2>/dev/null) && [[ -n $m ]] || { echo "  不对：产物包里没有问卷页面"; return 1; }
  i=$(curl -s -m 30 "$PUB/s/preview" | md5); [[ $i == "$(awk '$2=="./index.html"{print $1}' <<< "$m")" ]] || { echo "  不对：公网问卷首页不是新版"; f=1; }
  while read -r h x; do [[ $x == ./assets/* ]] || continue; [[ "$(curl -s -m 60 --compressed "$PUB/s/${x#./}" | md5)" == "$h" ]] || { echo "  不对：公网取到的问卷文件 ${x#./assets/} 和产物不一样"; f=1; }; done <<< "$m"
  (( f )) || echo "== 问卷填写页是新版"; return $f; }
link_probe() { try 6 180 "$(rs "filemode.sh probe $PUB")" </dev/null; }   # 真实请求：挑一个附件，签名正确、去掉签名、改坏签名各打一次；拦截档后两种必须 403
where() { par 60 "$(rs where.sh)" 6 7 9; echo "== 入口机 $(try edge 20 "$(rs 'nginx.sh state')" </dev/null || echo 连不上)"; }
refund_guard() {   # 有了新的订单退款，billing 不能退旧代码
  local r; r=$(try 9 40 "cd /opt/jdy2/billing-service && php $B/x/guard.php refunds" </dev/null) && [[ $r =~ ^[0-9]+\ [0-9]+$ ]] || die "查不出有没有新的订单退款，billing 不能退。什么都没动"
  [[ $r == "0 0" ]] && return 0; cat <<T
停：已经有新的订单退款（待审 ${r% *} 笔，已成功 ${r#* } 笔），billing 不能退旧代码。什么都没动。
  原因：旧代码不认识这种单。退了以后每天对账会报「订单和收入不一致」，并暂停这些企业的自动扣费。
  已成功不为 0：不能退 billing，改用补丁修。别的服务可以退：r18.sh rollback-keep-billing
  只有待审：先让财务在后台处理完（驳回就行），再重跑一次
T
  exit 1; }
rb() {   # rb <留下的服务或空> [目录前缀…]
  local keep=$1 h f=0 all=0 oss=0 a; shift; [[ $# != 0 ]] || { all=1; oss=1; }
  for a in "$@"; do a=${a%/}; case $a in ops-service) die "员工服务不能单独退：旧版不写停用名单，停用的员工又能审核。要退就整体退";; newcube) oss=1;; newcube/*) die "网关、oss、users、company 这一组要一起退：写 newcube";; *-service) ;; *) die "不认识 $a：写服务目录，如 page-service、newcube";; esac; done
  [[ " $* " != *" ai-service"* || " $* " == *" page-service"* ]] || die "page 要用 ai 的新接口：两个一起退，写 rollback page-service ai-service"
  [[ " $* " != *" newcube"* || " $* " == *" page-service"* ]] || die "网关那组和 page 要一起退（新 page 配旧数据工厂，员工看不到数据流的内容）：写 rollback newcube page-service"
  if [[ $keep != billing ]] && { (( all )) || [[ " $* " == *" billing-service"* ]]; }; then refund_guard; fi
  if (( oss )); then
    try 6 20 "! ls /opt/jdy2/run/r18-receipt/*.jsonl >/dev/null 2>&1" </dev/null || die "回单已搬进私有目录（或 6 号机连不上）：先 r18.sh receipt-back，再回退。什么都没动"
    if (( all )); then for h in edge 6 7; do tryf remote/switch.sh $h 40 'bash -s back' || f=1; done; fi
    ngx_back || die "nginx 没全部换回，代码先不动。先处理上面那台"; fi
  for h in 6 7 9; do try $h 400 "R18_KEEP=$keep bash $B/x/rollback.sh $*" </dev/null || { echo "$h 回退没完成"; f=1; }; done
  if (( all )); then try 9 60 "$(rs 'crontab.sh back')" </dev/null || f=1; try 9 240 "$(rs 'qrstudio.sh back')" </dev/null || f=1; fi
  if (( all )) || [[ " $* " == *" page-service"* ]]; then try 9 60 "$(rs 'page-scope.sh count')" </dev/null || f=1; fi
  where; smoke; [[ $f == 0 ]] && echo "回退完成" || die "有机器没退完，看上面；处理好后重跑同一条命令，已退好的不受影响"; }
rs() { echo "bash $B/x/$1"; }
svc() { go; dep $1; try 9 400 "$(rs "service.sh $1")" </dev/null || { where; die "$1 在任务机失败，应用机还没动。重跑同一条命令，或 rollback 退这个服务"; }
  local h; for h in 6 7; do try $h 400 "$(rs "service.sh $1")" </dev/null || { where; die "$1 在 $h 号机失败，各台现状见上。查清后重跑同一条命令，或 rollback 退这个服务"; }; done; smoke; }
smoke() { try 9 60 'for p in 8081/up 9213/up 9225/up 9226/up 9227/up 9229/up 9209/up 9222/up; do for h in 172.16.0.6 172.16.0.7; do c=$(curl -s -o /dev/null -m 8 -w "%{http_code}" http://$h:$p); [[ $c == 200 ]] || echo "  $h:$p = $c"; done; done; echo 应用机健康检查完' </dev/null
  [[ -z $PUB ]] || for u in / /m/ /api/v1/auth/me /api/v1/market/products /api/v1/weixin/bind/status /api/v1/ops/launch; do echo "  公网 $u $(curl -s -o /dev/null -m 15 -w '%{http_code}' $PUB$u)"; done
  par 60 'cd /opt/jdy2; n=0; for f in $(find . -path "*/storage/logs/*.log" -mmin -10 -not -path "./src/*" 2>/dev/null); do c=$(awk -v t="$(TZ=Asia/Shanghai date -d "-10 min" "+[%F %T")" "substr(\$0,1,20)>=t" "$f" | grep -cE "\.(ERROR|CRITICAL|EMERGENCY):"); [ "$c" = 0 ] || echo "  $f 近 10 分钟错误 $c"; done; echo "$(hostname -I | cut -d" " -f1) 日志看完"' 6 7 9; }
ops_key() {   # 三台证件密钥指纹一致、jdy2.conf 和 ops .env 一致（只比指纹）
  local o; o=$(par 30 "$(rs 'opsid.sh key-fp')" 6 7 9) || { echo "$o"; return 1; }; echo "$o"
  [[ $(grep -o '证件密钥 jdy2.conf [^ ]* ops [^ ]*' <<< "$o" | awk '$3==$5 && $3!="没有"{print $3}' | sort -u | wc -l | tr -d ' ') == 1 && $(grep -c '证件密钥 jdy2.conf' <<< "$o") == 3 ]]; }
case "${1:-}" in
  ops-key) go; try 9 30 "$(rs 'opsid.sh key-ensure')" </dev/null || die "任务机没生成成"; k=$(try 9 30 "$(rs 'opsid.sh key-get')" </dev/null) || die "任务机取不到"
    for h in 6 7; do printf '%s\n' "$k" | on $h 30 "$(rs 'opsid.sh key-put')" || die "$h 没放成"; done; unset k; ops_key || die "三台不一致";;
  people) go; try 9 60 "$(rs 'opsid.sh identities')" </dev/null | tee "$W/people.txt"; n=$(sed -n 's/^.*在职超管登记了证件 \([0-9]*\) 人.*$/\1/p' "$W/people.txt")
    [[ ${n:-0} -ge 2 ]] || die "登记了证件的在职超管不足两位：两位超管先在一台 ops 机上各跑一次 ops:staff-identity（见上线方案）"
    R18_PEOPLE=2 staff_map 120 4 || die "对照表还没带上证件：等一分钟再跑 r18.sh people"
    for h in 9 7 6; do try $h 90 "$(rs 'opsid.sh auto false')" </dev/null || die "$h 没关成自动登记。三台要一致：查清后重跑 r18.sh people"; done
    par 30 "$(rs 'opsid.sh auto-show')" 6 7 9 | tee /dev/stderr | grep -c '生效=false' | grep -qx 3 || die "自动登记没有三台都关上"
    R18_PEOPLE=2 staff_map 120 2 || die "关自动登记以后对照表不对"; par 30 "date > $B/people-ok" 6 7 9 && echo "可以换第二批了";;
  ready) [[ -f $PK ]] || die "没有发布包，先 python3 r18.py all"; [[ ! -f $W/bad.txt ]] || die "清单核对还有问题：$W/bad.txt"; [[ "$(md5 -q "$PK")" == "$(cat "$W/r18.tgz.md5")" ]] || die "包被改过"; ls -l "$PK"
    for h in 6 7 8 9 edge; do try $h 40 'echo "$(hostname -I | cut -d" " -f1) 空闲 $(df -h /opt | tail -1 | awk "{print \$4}") 负载 $(cut -d" " -f1 /proc/loadavg)"' </dev/null; done;;
  # 2026-12-17：经入口机跳到内网机器的 ssh 隧道只有约 10KB/s，分块传全部超时。改成：本机只传给入口机，入口机走内网 scp 转给 6、7、9。
  #   入口机上不放私钥、不改 authorized_keys 和 sshd：靠本机 ssh-agent 转发（-A）登录内网机；内网机的主机指纹从本机 known_hosts 带过去，严格核对，用完即删
  upload) go; ssh-add -l >/dev/null 2>&1 || die "本机 ssh-agent 里没有钥匙：先 ssh-add -t 3600 ~/.ssh/id_ed25519"
    m=$(cat "$W/r18.tgz.md5"); [[ "$(try edge 30 "md5sum < $B/r18.tgz 2>/dev/null | cut -d' ' -f1" </dev/null)" == "$m" ]] || { try edge 30 "mkdir -p -m 700 $B" </dev/null; send edge "$PK" $B/r18.tgz || die "传入口机失败"; }
    kh=$(for h in 6 7 9; do ssh-keygen -F 172.16.0.$h | grep -v '^#'; done); [[ $(wc -l <<< "$kh") -ge 3 ]] || die "本机 known_hosts 里没有内网机的指纹"
    printf '%s\n' "$kh" | al 900 ssh "${O[@]}" -A $E0 "umask 077; cat > $B/kh; s='-o BatchMode=yes -o ConnectTimeout=20 -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$B/kh'; r=0
      for h in 6 7 9; do ssh \$s root@172.16.0.\$h 'mkdir -p -m 700 $B; rm -rf $B/ck' && scp -q \$s $B/r18.tgz root@172.16.0.\$h:$B/r18.tgz && echo \"\$h 已收到 r18.tgz\" || { echo \"\$h 转发失败\"; r=1; break; }; done; rm -f $B/kh; exit \$r" || die "入口机转发到内网机失败"
    par 60 "cd $B && [ \"\$(md5sum < r18.tgz | cut -d' ' -f1)\" = $(cat "$W/r18.tgz.md5") ] && { [ ! -e x ] || mv x x.\$(date +%s); } && mkdir x && tar xzf r18.tgz -C x && if [ -d /opt/jdy2/billing-service ]; then bash x/check.sh before; else echo 入口机已解包; fi" 6 7 9 edge || die "线上和清单对不上：有人动过线上，重新 python3 r18.py all";;
  check) par 120 "$(rs "check.sh ${2:-before}")" 6 7 9;;
  backup) go; : > "$W/backup.ok"; par 400 "$(rs backup.sh)" 6 7 9 || die 备份失败; par 400 "$(rs verify-code.sh)" 6 7 9 || die "代码备份打开核对没过"; tryf remote/backup-db.sh 8 500 'bash -s' | tee /dev/stderr | grep 库备份完整 >/dev/null || die 库备份失败; date +%s > "$W/backup.ok";;
  migrate) go; n=$(cat "$W/backup.ok" 2>/dev/null); [[ $n =~ ^[0-9]+$ ]] && (( $(date +%s) - n < 21600 )) || die "6 小时内没有完整成功的备份：先跑 r18.sh backup"; try 9 300 "$(rs migrate.sh)" </dev/null | tee /dev/stderr | grep R18_MIGRATED >/dev/null || die "迁移失败：旧代码还在跑，业务不受影响，先查原因";;
  gate) gate;;
  nginx-prep) par 120 "$(rs 'nginx.sh prep')" $CH || die "nginx 核对没过，线上没动";;
  nginx) go; ngx; smoke;;
  nginx-back) go; try 6 20 "! ls /opt/jdy2/run/r18-receipt/*.jsonl >/dev/null 2>&1" </dev/null || die "回单已搬：先 r18.sh receipt-back"; ngx_back || die "有机器没换回"; smoke;;
  ops) svc ops; staff_map 120 6 || die "员工服务已换新，但对照表没过。别的服务先不要换";;
  staff-map) staff_map 120 1 || exit 1;;
  patrol) staff_map 600 1 || { echo "告警：员工对照表有问题。满 30 分钟没更新，那台机器上的双人审核会全部被拒。查 /etc/cron.d/jdy2-ops、$J0/logs/ops-cron.log 和 ops 库"; exit 1; };;
  billing|installer|ai|market|partner|docgen|page|custops|log|survey|weboffice|site) svc "$1";;
  site-audit) try 9 300 'cd /opt/jdy2/site-service && runuser -u "$(stat -c %U storage)" -- php artisan site:source-audit --no-interaction </dev/null' </dev/null > "$W/site-audit.txt"; r=$?; echo "XK 官网数据源核对（只读）：全文在 $W/site-audit.txt，交给运营；这里只显示合计"; tail -2 "$W/site-audit.txt"; exit $r;;
  xl-check) par 30 "$(rs xltoken.sh)" 6 7 9 || die "XL：内部口令或消息中心地址不对，网关、forms、数据工厂先不要换";;
  gateway) go; par 30 "$(rs xltoken.sh)" 6 7 9 || die "XL：内部口令或消息中心地址不对（不一致时导入导出会 401、提醒会停发），网关先不要换"; par 120 "$(rs 'nginx.sh prep')" $CH || die "nginx 核对没过：oss 和 nginx 要同发，代码也先不换"; svc gateway; ngx; smoke;;
  where) where;;
  receipt-count) try 6 60 "$(rs 'receipt.sh count')" </dev/null;;
  receipt) go; ngx_on; try 6 300 "$(rs 'receipt.sh go')" </dev/null || die "回单没搬完";;
  receipt-back) go; try 6 300 "$(rs 'receipt.sh back')" </dev/null || die "回单没搬回";;
  crontab-check) try 9 90 "$(rs 'crontab.sh check')" </dev/null;;
  crontab) go; try 9 120 "$(rs 'crontab.sh go')" </dev/null || die "消息中心没换成，看上面";;
  qrstudio-check) try 9 60 "$(rs 'qrstudio.sh check')" </dev/null;;
  qrstudio) go; try 9 420 "$(rs 'qrstudio.sh go')" </dev/null || die "二维码服务没换成，看上面";;
  qrstudio-back) go; try 9 240 "$(rs 'qrstudio.sh back')" </dev/null || die "二维码服务没换回，马上处理";;
  page-scope) try 9 60 "$(rs 'page-scope.sh count')" </dev/null;;
  page-scope-clean|page-scope-restore) go; try 9 120 "$(rs "page-scope.sh ${1#page-scope-}")" </dev/null || die "没做成，看上面";;
  crontab-back) go; try 9 60 "$(rs 'crontab.sh back')" </dev/null || die "消息中心没换回";;
  fe-build) go; try 9 60 "cd $B; setsid nohup bash x/frontend.sh > frontend.log 2>&1 < /dev/null & sleep 2; echo 已开始，约 8 到 15 分钟，用 fe-log 看" </dev/null;;
  fe-log) try 9 40 "tail -5 $B/frontend.log" </dev/null;;
  fe-pull) go; try 9 30 "grep -q R18_FE_DONE $B/frontend.log" </dev/null || die 前端还没构建完; m=$(try 9 30 "cat $B/fe.md5" </dev/null); for i in 1 2 3 4; do try 9 300 "cat $B/fe.tar" </dev/null > "$W/fe.tar"; [[ "$(md5 -q "$W/fe.tar")" == "$m" ]] && break; done; [[ "$(md5 -q "$W/fe.tar")" == "$m" ]] || die 下载不完整
    try edge 30 "mkdir -p -m 700 $B" </dev/null; send edge "$W/fe.tar" $B/fe.tar || die 传入口机失败;;
  fe-stage) go; m=$(md5 -q "$W/fe.tar"); n=pin-$(openssl rand -hex 12).tar   # 里面只有本来就公开的前端文件；一次性随机名，铺完就删
    tryf remote/stage.sh edge 120 "bash -s $m" || die 入口机; try edge 20 "install -m 644 $B/fe.tar /opt/jdy2/vueweb/dist/assets/$n" </dev/null
    for h in 6 7; do for i in 1 2 3 4 5; do try $h 150 "mkdir -p -m 700 $B; curl -s -f -m 120 -o $B/fe.tar https://jdy.jdyclouds.com/assets/$n; [ \"\$(md5sum < $B/fe.tar | cut -d' ' -f1)\" = $m ]" </dev/null && break; done; tryf remote/stage.sh $h 150 "bash -s $m" || f=1; done
    try edge 20 "find /opt/jdy2/vueweb/dist*/assets -name 'pin-*' -delete" </dev/null; [[ -z "${f:-}" ]] || die "应用机没铺好，线上还是旧版";;
  fe-switch) go; par 120 "$(rs 'check.sh after')" 6 7 || die '后端还没全部换新，前端不能先切'; ngx_on; for h in 6 7 edge; do tryf remote/switch.sh $h 40 'bash -s go' || die "$h 切换失败，执行 fe-back"; done; smoke; webdoc || die "在线文档页没有编辑器文件：执行 fe-back"; svpage || die "问卷填写页不对：执行 fe-back";;
  fe-back) go; for h in edge 6 7; do tryf remote/switch.sh $h 40 'bash -s back'; done;;
  rollback) go; shift; rb "" "$@";;
  rollback-keep-billing) go; rb billing;;
  file-mode) par 60 "$(rs 'filemode.sh show')" 6 7 9 || die "开关没有真正生效，或几台不一样";;
  file-mode-set) go; ngx_on; for h in 9 7 6; do try $h 90 "$(rs "filemode.sh set ${2:-} ${3:-}")" </dev/null || die "$h 号机没切成。把三台都切回 log：r18.sh file-mode-set ${2:-link} log"; done; link_probe || die "切完真实请求不对，先切回：r18.sh file-mode-set ${2:-link} log";;
  link-probe) link_probe || exit 1;;
  guard-status) par 120 "$(rs 'guard-log.sh status')" 6 7 9 || die "有服务没接好，或不是只记录档";;
  guard-log) go; for h in 9 7 6; do try $h 200 "$(rs 'guard-log.sh apply')" </dev/null || die "$h 号机没写成"; done;;
  smoke) smoke;;
  final) f=0; staff_map 120 2 || f=1; o=""; par 60 "$(rs 'filemode.sh show')" 6 7 9 || f=1; link_probe || f=1; a=$(PF=remote/final.sh par 200 'bash -s code' 6 7 9) || f=1; echo "$a"; o+=$(awk '/^== /{h=$2} /^版本/{print h, $0}' <<< "$a")$'\n'
    for x in "edge edge" "8 db"; do read -r h k <<< "$x"; r=$(tryf remote/final.sh $h 120 "bash -s $k") || f=1; echo "$r"; [[ $k != edge ]] || o+=$(grep '^版本' <<< "$r" | sed "s/^/$h /")$'\n'; done
    x=$(awk 'NF==4{n[$3]++; if (!(($3,$4) in s)) {s[$3,$4]; c[$3]++}} END{for (k in n) {if (c[k]>1) print "  几台机不一致：" k; w=(k ~ /^(vueweb|mobile-h5)$/)?4:3; if (n[k]!=w) print "  少一台没报：" k}; if (length(n)<18) print "  没比全，只有 " length(n) " 项"}' <<< "$o"); [[ -z $x ]] && echo "== 各机版本一致" || { echo "$x"; f=1; }
    if [[ -n $PUB ]]; then i=$(tar xOf "$W/fe.tar" ./index 2>/dev/null || tar xOf "$W/fe.tar" index); p=$(curl -s -m 20 "$PUB/"); grep -qF "$i" <<< "$p" || { echo "  公网首页不是新版"; f=1; }; [[ "$(curl -s -o /dev/null -m 30 -w '%{http_code}' "$PUB/assets/$i")" == 200 ]] || { echo "  公网主脚本打不开"; f=1; }
      c=$(curl -s -o /dev/null -m 20 -w '%{http_code}' -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{}' "$PUB/api/v1/auth/login"); [[ $c == 422 ]] || { echo "  登录接口空参数应答 $c，应为 422"; f=1; }; echo "== 公网登录页和登录接口看完"; fi
    webdoc || f=1; svpage || f=1; smoke; [[ $f == 0 ]] && echo "总核对通过" || die "总核对没过，看上面「不对」和「不一致」的行";;
  clean) go; for h in 6 7 9 edge; do try $h 60 "cd $B && find . -maxdepth 1 -name 'fe.tar' -delete; find ck -type f -delete 2>/dev/null; du -sh $B" </dev/null; done;;
  *) sed -n 2,13p r18.sh;;
esac
