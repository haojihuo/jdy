#!/usr/bin/env bash
# DV：AI 鼠标搭建「精简集」上开发服之前的隔离验证环境。照抄 DX（../dx/dx.sh），区别：
#   · 被测代码不是本机工作区，而是「开发服现版（只读 /opt/jdy2）+ 精简集 tree/」，由 range/srv/ws-dev.sh 在服务器上组；
#   · 端口 31000 段、库 wrap_DV_*、目录 /srv/jdy-work/DV；不借别人目录里的依赖（前端依赖从 /opt/jdy2/vueweb 复制，PHP 依赖从线上按文件复制或 composer 装）。
#   up | tree | ws | be | fe | tsc | cmp | start | stop | status | set 键=值 | ct ai|gw [过滤] | walk <脚本> | shots | destroy
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); H=${DV_HOST:-root@64.83.33.218}; R=DV; D=/srv/jdy-work/DV
s() { ssh -o ServerAliveInterval=30 "$H" "$@"; }
safe() { s "JDY_MEM=${MEM:-2G} JDY_TIMEOUT=${TMO:-3600} jdy-safe-run $R 'export R=$R; $1'"; }
rootrun() { local f=$1; shift; s "R=$R bash $D/range/srv/$f $*"; }
mem() { local a; a=$(s "free -m | awk '/Mem/{print \$7}'"); echo "可用内存 ${a}M"; (( a >= ${NEED:-7000} )) || { echo "低于 ${NEED:-7000}M，停"; exit 1; }; }
# 重型任务全机同时只跑一个：有别人的构建、类型检查在跑，就排队等（最多 60 分钟），不去动它
queue() { s 'for i in $(seq 1 360); do a=$(free -m | awk "/Mem/{print \$7}"); if ! pgrep -f "^node .*(vite.js build|vue-tsc.js)" >/dev/null && [ $a -ge 6000 ]; then echo "轮到了，可用 ${a}M"; exit 0; fi; sleep 10; done; echo 等不到空档; exit 1'; }
tools() { s "mkdir -p $D/range"; rsync -a --delete --exclude out "$HERE/range/" "$H:$D/range/"; rsync -a --delete "$HERE/tree/" "$H:$D/tree/"; }
ws() { tools; s "bash $D/range/srv/ws-dev.sh"; }
be() { safe "bash range/srv/prep.sh be"; s "mkdir -p $D/src_in/mobile-h5-dist && rsync -a --delete /opt/jdy2/mobile-h5/dist/ $D/src_in/mobile-h5-dist/ && chown -R nobody:nogroup $D/src_in"; }
fe() { s "mkdir -p $D/vueweb; [ -d $D/vueweb/node_modules ] || cp -a /opt/jdy2/vueweb/node_modules $D/vueweb/; cp $D/ws/up/vueweb/.env $D/vueweb/.env
  printf 'VITE_API_BASE_URL=https://r19.example\nVITE_AI_API_BASE_URL=https://r19.example\nVITE_CRONTAB_API_BASE_URL=https://r19.example/crontab/web\nVITE_MQTT_ENABLED=false\nVITE_MQTT_URL=wss://r19.example/crontab-mqtt\nVITE_MQTT_USERNAME=\nVITE_MQTT_PASSWORD=\nVITE_QRSTUDIO_IFRAME_URL=https://r19.example/qrstudio/\nVITE_QRSTUDIO_API_BASE_URL=https://r19.example/qr\nVITE_WECHAT_OPEN_REDIRECT_ORIGIN=https://r19.example\n' > $D/vueweb/.env.local; chown -R nobody:nogroup $D/vueweb"
  MEM=10G safe "bash range/srv/prep.sh fe"; }
stop() { s "[ -e $D/run/up ] || exit 0; touch $D/run/stop; for i in \$(seq 1 60); do [ -e $D/run/up ] || exit 0; sleep 1; done; echo 没停下来; exit 1"; }
start() { mem; s "rm -f $D/run/stop $D/run/up $D/run/cut; mkdir -p $D/run/logs; JDY_MEM=7G JDY_TIMEOUT=86400 setsid -f nohup jdy-safe-run $R 'export R=$R; exec python3 -I range/srv/stack.py' > /var/log/jdy-range-$R.log 2>&1 < /dev/null"
  for i in $(seq 1 60); do s "test -e $D/run/up" && { s "cat $D/run/up"; return 0; }; sleep 3; done; s "tail -40 /var/log/jdy-range-$R.log"; return 1; }
env_() { safe "bash range/srv/setup.sh env"; }
case "${1:-}" in
 tree) bash "$HERE/mktree.sh" ;;
 tools) tools ;; ws) ws ;; be) be ;; fe) queue; fe ;; build) rootrun build.sh ;; tsc) queue; MEM=10G safe "bash range/srv/prep.sh tsc" ;; mem) mem ;; cmp) s "bash $D/range/srv/cmp-live.sh" ;;
 up) mem; ws; be; queue; fe; s "mkdir -p $D/run; echo off > $D/run/enforce; cp $D/range/override.env $D/run/override.env"; rootrun build.sh; rootrun db.sh init; safe "bash range/srv/setup.sh wipe"; env_; start; "$0" data ;;
 data) TMO=7200 safe "bash range/srv/setup.sh migrate"; safe "bash range/srv/setup.sh seed"; safe "bash range/srv/setup.sh status" ;;
 start) start ;; stop) stop ;; env) tools; env_ ;;
 set) safe "echo $2 >> run/override.env"; env_; safe "bash range/srv/setup.sh reload" ;;
 status) s "free -m | sed -n 2p; cat $D/src_in/VERSION"; safe "bash range/srv/setup.sh status" ;;
 ct) tools; MEM=4G TMO=5400 safe "bash range/srv/ct.sh $2 ${3:-}" ;;
 run) shift; safe "$*" ;;
 walk) shift; tools; MEM=${MEM:-4G} safe "export V=${V:-} W=${W:-1440} U=${U:-101} PLAYWRIGHT_BROWSERS_PATH=/opt/jdy2-e2e/browsers NODE_PATH=/opt/jdy2-e2e/pw/node_modules; mkdir -p out; node range/walk/$*" ;;
 shots) mkdir -p "$HERE/../shots/DV/range"; rsync -a "$H:$D/out/" "$HERE/../shots/DV/range/" ;;
 destroy) stop || true; tools; rootrun db.sh destroy; s "rm -rf ${D:?}; rm -f /var/log/jdy-range-$R.log"; echo "已整套删除 DV（库、账号、目录）" ;;
 *) sed -n 2,5p "$0"; exit 2 ;;
esac
