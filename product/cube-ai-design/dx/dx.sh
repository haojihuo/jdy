#!/usr/bin/env bash
# AI 鼠标搭建合流联调环境（包名 DX）。在本机仓库里跑。做法照抄 product/security-round/range，互不相干：端口 30000 段、库 wrap_DX_*、目录 /srv/jdy-work/DX
#   up 从零起一套 | push [be] [fe] 推工作区代码并更新（前端要重新构建）| start | stop | status | enforce on/off | set [服务:]键=值 | run '<命令>' | walk <脚本> [参数] | shots | destroy
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../../.." && pwd); H=${DX_HOST:-root@64.83.33.218}; R=DX; D=/srv/jdy-work/DX
s() { ssh -o ServerAliveInterval=30 "$H" "$@"; }
safe() { s "JDY_MEM=${MEM:-2G} JDY_TIMEOUT=${TMO:-3600} jdy-safe-run $R 'export R=$R; $1'"; }
rootrun() { local f=$1; shift; s "R=$R bash $D/range/srv/$f $*"; }      # 只有建库、复制依赖用 root
mem() { local a; a=$(s "free -m | awk '/Mem/{print \$7}'"); echo "可用内存 ${a}M"; (( a >= 8192 )) || { echo "低于 8G，停"; exit 1; }; }
# 重型任务全机同时只跑一个：有别人的构建、类型检查在跑，或内存不够，就排队等（最多 40 分钟），不去动它
queue() { s 'for i in $(seq 1 240); do a=$(free -m | awk "/Mem/{print \$7}"); if ! pgrep -f "^node .*(vite.js build|vue-tsc.js)" >/dev/null && [ $a -ge 8192 ]; then echo "轮到了，可用 ${a}M"; exit 0; fi; sleep 10; done; echo 等不到空档; exit 1'; }
EX=(--exclude .env --exclude '.env.*' --exclude vendor --exclude node_modules --exclude .git --exclude .DS_Store --exclude '._*' --exclude '/storage/logs/*' --exclude 'bootstrap/cache/*.php' --exclude '*.pem' --exclude '*.mp4')
tools() { s "mkdir -p $D/range $D/ws/up"; rsync -a --delete --exclude out "$HERE/" "$H:$D/range/"; }
ws() { cd "$REPO"; rsync -a --delete "${EX[@]}" --exclude dist --exclude '/jianji/film' ai-service billing-service bridge-service custops-service docgen-service installer-service jianji log-service market-service ops-service overlay packages page-service partner-service server site-service survey-service weboffice-service "$H:$D/ws/"
  rsync -a --delete "${EX[@]}" upstream/newcube upstream/vueweb "$H:$D/ws/up/"; }
be() { safe "bash range/srv/prep.sh be"; s "[ -d $D/src_in/mobile-h5-dist ] || cp -a /srv/jdy-work/R17/range-ready/mobile-h5-dist $D/src_in/"; }
fe() { s "mkdir -p $D/vueweb; [ -d $D/vueweb/node_modules ] || cp -a /srv/jdy-work/R17/vueweb/node_modules $D/vueweb/; sed -E 's#^(VITE_WECHAT_OPEN_REDIRECT_ORIGIN=).*#\1https://r17.example#' /srv/jdy-work/R17/vueweb/.env > $D/vueweb/.env; cp /srv/jdy-work/R17/vueweb/.env.local $D/vueweb/.env.local"; MEM=10G safe "bash range/srv/prep.sh fe"; }
stop() { s "[ -e $D/run/up ] || exit 0; touch $D/run/stop; for i in \$(seq 1 60); do [ -e $D/run/up ] || exit 0; sleep 1; done; echo 没停下来; exit 1"; }
start() { mem; s "rm -f $D/run/stop $D/run/up $D/run/cut; mkdir -p $D/run/logs; JDY_MEM=7G JDY_TIMEOUT=86400 setsid -f nohup jdy-safe-run $R 'export R=$R; exec python3 -I range/srv/stack.py' > /var/log/jdy-range-$R.log 2>&1 < /dev/null"
  for i in $(seq 1 60); do s "test -e $D/run/up" && { s "cat $D/run/up"; return 0; }; sleep 3; done; s "tail -40 /var/log/jdy-range-$R.log"; return 1; }
env_() { safe "bash range/srv/setup.sh env"; }
case "${1:-}" in
 tools) tools ;; ws) ws ;; be) be ;; fe) fe ;; build) rootrun build.sh ;; tsc) queue; MEM=10G safe "bash range/srv/prep.sh tsc" ;; mem) mem ;;
 up) mem; tools; ws; be; fe; s "mkdir -p $D/run; echo on > $D/run/enforce; cp $D/range/override.env $D/run/override.env"; rootrun build.sh; rootrun db.sh init; safe "bash range/srv/setup.sh wipe"; env_; start; "$HERE/dx.sh" data ;;
 data) TMO=7200 safe "bash range/srv/setup.sh migrate"; safe "bash range/srv/setup.sh seed"; s "systemctl list-units 'run-*' --no-legend >/dev/null"; safe "bash range/srv/setup.sh status" ;;
 push) shift; tools; ws; [[ "$*" == be ]] || queue; for x in "${@:-be fe}"; do for y in $x; do $y; done; done; stop; rootrun build.sh; env_; start ;;
 fast) tools; ws; queue; fe; safe 'A=/srv/jdy-work/DX/app/vueweb/dist; rsync -rlt src_in/vueweb-dist/ $A.new/; grep -rlE "https://r1[0-9]\.example|https?://[a-z0-9.-]*jdyclouds\.com" $A.new | xargs -r sed -i -E "s#https://r1[0-9]\.example#http://127.0.0.1:30180#g; s#https?://[a-z0-9.-]*jdyclouds\.com#https://range.invalid#g"; rsync -rlt --delete --delay-updates $A.new/ $A/; rm -rf "${A:?}.new"; echo 前端已换上' ;;
 start) start ;; stop) stop ;; env) tools; env_ ;;
 enforce) safe "echo $2 > run/enforce"; env_; safe "bash range/srv/setup.sh reload" ;;
 set) safe "echo $2 >> run/override.env"; env_; safe "bash range/srv/setup.sh reload" ;;
 status) s "free -m | sed -n 2p; cat $D/src_in/VERSION"; safe "bash range/srv/setup.sh status" ;;
 stub) tools; s "touch $D/run/restart-stub"; sleep 5 ;;
 ct) tools; MEM=4G TMO=5400 safe "bash range/srv/ct.sh $2 ${3:-}" ;;
 run) shift; safe "$*" ;;
 walk) shift; tools; MEM=${MEM:-4G} safe "export V=${V:-} W=${W:-1440} U=${U:-101} PLAYWRIGHT_BROWSERS_PATH=/opt/jdy2-e2e/browsers NODE_PATH=/opt/jdy2-e2e/pw/node_modules; mkdir -p out; node range/walk/$*" ;;
 shots) mkdir -p "$HERE/../shots/DX"; rsync -a "$H:$D/out/" "$HERE/../shots/DX/" ;;
 destroy) stop || true; tools; rootrun db.sh destroy; s "rm -rf ${D:?}; rm -f /var/log/jdy-range-$R.log"; echo "已整套删除 DX（库、账号、目录）" ;;
 *) sed -n 2,4p "$0"; exit 2 ;;
esac
