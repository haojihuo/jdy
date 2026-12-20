#!/usr/bin/env bash
# 靶场总入口（在本机仓库里跑）。用法见 README.md
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../../.." && pwd); H=${RANGE_HOST:-root@64.83.33.218}
R=RG; if [[ "${1:-}" == -n ]]; then R=$2; shift 2; fi
[[ "$R" =~ ^RG([2-9]|[1-2][0-9])?$ ]] || { echo "靶场名：RG（默认）、RG2 … RG29"; exit 2; }
D=/srv/jdy-work/$R; REL=${RANGE_RELEASE:-$HOME/.jdy2-r16/prod}
s() { ssh -o ServerAliveInterval=30 "$H" "$@"; }
rootrun() { local f=$1; shift; s "R=$R bash $D/range/srv/$f $*"; }                          # 只有建库、复制依赖这两件事用 root
safe() { s "JDY_MEM=${MEM:-2G} JDY_TIMEOUT=${TMO:-3600} jdy-safe-run $R 'export R=$R; $1'"; }  # 其余一律 jdy-safe-run
tools() { cmp -s "$HERE/../tools/XG-wechat/fake-weixin.mjs" "$HERE/srv/fake-weixin.mjs" || cp "$HERE/../tools/XG-wechat/fake-weixin.mjs" "$HERE/srv/fake-weixin.mjs"; s "mkdir -p $D/range"; rsync -a --delete "$HERE/" "$H:$D/range/"; rsync -a "$HERE/../接口清单.tsv" "$H:$D/range/接口清单.tsv"; }
RS=(rsync -a --delete --exclude .env --exclude '.env.production' --exclude '.env.local' --exclude vendor --exclude node_modules --exclude .git --exclude .DS_Store --exclude '._*' --exclude '/storage/logs/*' --exclude 'bootstrap/cache/*.php')
SV="ai-service billing-service bridge-service custops-service docgen-service installer-service jianji log-service market-service ops-service page-service partner-service site-service survey-service weboffice-service packages server overlay"
# 被测代码 = 一棵打好补丁、构建好的完整目录（版本目录）。先找 /srv/jdy-work/<版本>/range-ready（发布负责人放的），再找靶场自己存的 ver/<版本>
verdir() { s "for d in /srv/jdy-work/$1/range-ready $D/ver/$1; do [ -f \$d/VERSION ] && { echo \$d; exit 0; }; done; exit 1"; }
# 把发布负责人在本机出的成品（tree = 各服务，sim/newcube = 已打好补丁的 newcube）加上服务器上构建好的两份前端，存成版本目录。--checksum 核对清单见 srv/verify.py
verpush() { local v=$1 src=$2 fe=$3 h5=$4; [[ -d $src/tree && -d $src/sim/newcube ]] || { echo "没有成品目录 $src"; exit 1; }; s "mkdir -p $D/ver/$v; test -f $fe/index.html && test -f $h5/index.html" || { echo "没有前端产物 $fe 或 $h5"; exit 1; }
  for x in $SV; do "${RS[@]}" "$src/tree/$x" "$H:$D/ver/$v/"; done; "${RS[@]}" "$src/sim/newcube" "$H:$D/ver/$v/"; rsync -a "$src/newcube.after.md5" "$src/清单.tsv" "$H:$D/ver/$v/"
  s "rsync -rlt --delete $fe/ $D/ver/$v/vueweb-dist/; rsync -rlt --delete $h5/ $D/ver/$v/mobile-h5-dist/; echo '$v $(cut -c1-32 "$src"/r1*.tgz.md5 2>/dev/null | head -1)' > $D/ver/$v/VERSION; cat $D/ver/$v/VERSION"; }
code() { local v=$1 d; d=$(verdir "$v") || { if [[ $v == R16 ]]; then verpush R16 "$REL" /srv/jdy-work/R16/vueweb/dist.r3 /srv/jdy-work/R16/h5out2; d=$(verdir R16); else echo "还没有 $v：等发布负责人放好 /srv/jdy-work/$v/range-ready（要求见 README 第六节）"; exit 1; fi; }
  s "mkdir -p $D/src_in; rsync -rlt --delete --exclude .env --exclude '.env.*' --exclude vendor --exclude node_modules $d/ $D/src_in/; rm -f $D/src_in.tag; echo $v > $D/src_in.ver"; rootrun build.sh; }
verify() { safe "python3 -I range/srv/verify.py" || { echo "自检没过：靶场不能用，已停掉"; stop; exit 1; }; }
oldco() { s "cd ${D:?}/run/co && for d in */; do d=\${d%/}; grep -q \"/co/\$d\$\" ../preset.txt 2>/dev/null || rm -f \$d/{tokens,passwords,ids}.json; done"; }  # 数据还原后自建企业的账号就没了，编号不再用；run/preset.txt 里的预置企业在快照里，保留
fresh() { oldco; rootrun db.sh drop; s "cd ${D:?}/run && rm -rf mongo pg zhenyin-keys.json zy-data manifest.json ids.json tokens.json objects.json filled.json snap"; rootrun db.sh init; safe "bash range/srv/setup.sh wipe; bash range/srv/setup.sh env"; start; TMO=7200 safe "bash range/srv/setup.sh migrate"; safe "bash range/srv/setup.sh seed"; verify; }
start() { s "test -e $D/run/up && curl -s --noproxy '*' -o /dev/null http://127.0.0.1:\$(sed -E 's/.*\"front\": ?([0-9]+).*/\1/' $D/run/range.json)/ && echo 已经在跑 && exit 0; rm -f $D/run/stop $D/run/up; mkdir -p $D/run/logs; JDY_MEM=${RANGE_MEM:-$([[ $R == RG ]] && echo 7G || echo 4G)} JDY_TIMEOUT=86400 setsid -f nohup jdy-safe-run $R 'export R=$R; exec python3 -I range/srv/stack.py' > /var/log/jdy-range-$R.log 2>&1 < /dev/null"
  for i in $(seq 1 60); do s "test -e $D/run/up" && { s "cat $D/run/up"; return 0; }; sleep 3; done; echo "3 分钟没起来，看 /var/log/jdy-range-$R.log 和 $D/run/logs"; return 1; }
stop() { s "[ -e $D/run/up ] || exit 0; touch $D/run/stop; for i in \$(seq 1 40); do [ -e $D/run/up ] || exit 0; sleep 1; done; echo 没停下来; exit 1"; }
# 有别人挂牌时，会影响大家的命令一律不做：占用牌可以几个人同时挂，重建也不会丢
WHO=${RANGE_WHO:-没写名字}
# 别人的牌：hold/<名字>，以及旧格式的单张「占用」（开头是名字）。查不到服务器也当作有人在用
others() { s "cd $D 2>/dev/null || exit 0; for f in hold/* 占用; do [ -f \$f ] || continue; case \$(cat \$f) in '$WHO '*) ;; *) cat \$f ;; esac; done"; }
hold() { local h; h=$(others) || h=连不上服务器，查不到占用牌; [[ -z "$h" ]] || { printf '还有人在用这一份，这个命令会影响他们，不做：\n%s\n' "$h"; exit 3; }; }
case "${1:-}" in up|stop|start|restart|code|swap|enforce|set|reset|rebuild|destroy|scan) hold ;; esac
case "${1:-}" in
 lock) [[ "$WHO" =~ ^[A-Za-z0-9]{2,10}$ ]] || { echo "先写名字，例如 RANGE_WHO=RT2 ./range.sh lock 做什么"; exit 2; }; printf '%s %s %s\n' "$WHO" "$(date '+%m-%d %H:%M')" "${2:-}" | s "mkdir -p $D/hold; cat > $D/hold/$WHO; cat $D/hold/$WHO" ;;
 unlock) [[ "$WHO" =~ ^[A-Za-z0-9]{2,10}$ ]] || { echo "先写名字，例如 RANGE_WHO=RT2 ./range.sh unlock"; exit 2; }; s "rm -f $D/hold/$WHO; grep -q '^$WHO ' $D/占用 2>/dev/null && rm -f $D/占用; true"; echo "$WHO 已放开" ;;
 who) others ;;
 totp) [[ "${2:-}" =~ ^[a-z0-9_]{2,30}$ ]] || { echo "totp 账号，例如 totp plat_mfa1"; exit 2; }; safe "python3 -I range/srv/totp.py $2" ;;   # 只输出当前 6 位码（同一个码 30 秒内只能用一次）
 preset) [[ $R != RG ]] || { echo "RG 是大家共用的，不在上面预置"; exit 2; }; tools; safe "bash range/srv/preset.sh" ;;
 newco) [[ "$WHO" =~ ^[A-Za-z0-9]{2,10}$ ]] || { echo "先写名字，例如 RANGE_WHO=RT2 ./range.sh newco"; exit 2; }; tools; safe "bash range/srv/newco.sh $WHO" ;;
 up) tools; s "test -f $D/src_in/VERSION" || code "${2:-R16}"; s "test -d $D/app/newcube" || rootrun build.sh
     if s "test -s $D/run/manifest.json"; then rootrun db.sh init; safe "bash range/srv/setup.sh env"; start; verify; else s "mkdir -p $D/run"; fresh; fi; "$0" -n "$R" status ;;
 tools) tools ;; verify) tools; safe "python3 -I range/srv/verify.py" || { echo "自检没过（只报告，没有停靶场）"; exit 1; } ;;
 start) start; verify ;; stop) stop ;;
 restart) stop; tools; safe "bash range/srv/setup.sh env"; start; verify ;;
 code) [[ "${2:-}" =~ ^R[0-9]{2}[A-Z]?$ ]] || { echo "code R16|R17|R18B"; exit 2; }; tools; stop; code "$2"; fresh ;;
 swap) [[ "${2:-}" =~ ^R[0-9]{2}[A-Z]?$ ]] || { echo "swap R18B"; exit 2; }; tools; stop; code "$2"; rootrun db.sh init; safe "bash range/srv/setup.sh env"; start; TMO=7200 safe "bash range/srv/setup.sh migrate"; verify ;;  # 换代码、留数据（预置企业、假微信都在），新迁移照跑，像正式站升级
 enforce) [[ "${2:-}" == on || "${2:-}" == off ]] || { echo "enforce on|off"; exit 2; }; tools; safe "echo $2 > run/enforce; bash range/srv/setup.sh env; bash range/srv/setup.sh reload" ;;
 set) [[ "${2:-}" =~ ^([a-z]+:)?[A-Z0-9_]+=[A-Za-z0-9_.,:/@-]*$ ]] || { echo "set [服务:]键=值"; exit 2; }; tools; safe "echo $2 >> run/override.env; bash range/srv/setup.sh env; bash range/srv/setup.sh reload" ;;
 reset) tools; TMO=3600 safe "bash range/srv/setup.sh restore"; oldco ;;
 rebuild) stop; tools; fresh ;;
 destroy) stop || true; tools; rootrun db.sh destroy; s "rm -rf ${D:?}; rm -f /var/log/jdy-range-$R.log"; echo "已整套删除 $R" ;;
 status) s "cat $D/hold/* $D/占用 2>/dev/null | sed s/^/占用中：/; echo 被测代码 \$(cat $D/src_in/VERSION); echo 内部口令开关 \$(cat $D/run/enforce 2>/dev/null || echo off)"; safe "bash range/srv/setup.sh status" ;;
 run) shift; safe "$*" ;;
 scan) shift; [[ "$*" =~ ^[A-Za-z0-9_=\ ,./\|-]*$ ]] || { echo "扫描参数里有不认识的字符"; exit 2; }; q=(); for x in "$@"; do q+=("\"$x\""); done; tools; MEM=2G TMO=43200 safe "php -d memory_limit=1500M range/scan/scan.php ${q[*]:-all}" || echo "扫描中断"; mkdir -p "$HERE/../扫描结果/$R"; rsync -a "$H:$D/scan/" "$HERE/../扫描结果/$R/" ;;
 *) echo "用法：[RANGE_WHO=名字] range.sh [-n RG2] lock [做什么] | unlock | who | totp 账号 | newco | up [R16] | status | verify | stop | start | restart | code R16|R17|R18B | swap R18B（换代码留数据） | enforce on|off | set [服务:]键=值 | reset | rebuild | destroy | run '<命令>' | scan …"; exit 2 ;;
esac
