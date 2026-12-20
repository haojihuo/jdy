#!/usr/bin/env bash
# R16 开发服务器预演：用和正式站同一套服务器脚本（remote/），在开发服务器单机上走一遍完整发布。在用户这台电脑上跑。
#   只读：  dev.sh plan（重新生成开发服清单和包，核对有没有别人的独有改动）   dev.sh dry（包传到隔离目录，只做核对，不碰 /opt/jdy2）   dev.sh gate   dev.sh smoke
#   会写：  先 export R16_DEV_GO=冻结后预演 ，否则拒绝
#     upload → backup → migrate → back（billing installer market partner ops ai gateway，一个一个来，哪个失败停在哪个）→ fe → after
#     回退：rollback [服务目录…]，不带参数 = 代码、.env、定时任务、两端前端全部退回；表不退（只加不减）
#   分段发：SKIP="partner-service market-service" dev.sh <步骤>，这几个服务的代码和迁移这次不动
set -uo pipefail; cd "$(dirname "$0")"; H=root@64.83.33.218; IP=64.83.33.218; W=$HOME/.jdy2-r16/dev; B=/root/r16-20261216${R16_DEV_PART:+-$R16_DEV_PART}; DRY=/srv/jdy-work/R16dev
die() { echo "停：$*" >&2; exit 1; }
[[ "${R16_DEV_PART:-}" =~ ^[a-z0-9]*$ ]] || die "R16_DEV_PART 只能是小写字母数字"   # 补发时另用一个目录，前一段的包和备份原样留着
ENVS="R16_B=$B R16_SKIP='${SKIP:-}'"
on() { ssh -o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=15 $H "$@"; }
go() { [[ "${R16_DEV_GO:-}" == 冻结后预演 ]] || die "这一步会改开发服务器。等总控通知冻结后 export R16_DEV_GO=冻结后预演"; }
fresh() { [[ -f $W/r16.tgz && ! -f $W/bad.txt && -f $W/ok ]] || die "先跑 dev.sh plan"; [[ "$(cat $W/ok)" == "$(md5 -q $W/r16.tgz)" && "$(md5 -q $W/r16.tgz)" == "$(cat $W/r16.tgz.md5)" ]] || die "包和核对过的不是同一份，重跑 dev.sh plan"; }
put() { scp -q -o BatchMode=yes $W/r16.tgz $H:$1/r16.tgz && on "cd $1 && [ \"\$(md5sum < r16.tgz | cut -d' ' -f1)\" = $(cat $W/r16.tgz.md5) ] && { [ ! -e x ] || mv x x.\$(date +%s); } && mkdir x && tar xzf r16.tgz -C x"; }
smoke() { on 'bad=0; for p in 8081 9213 9225 9226 9227 9229; do c=$(curl -s -o /dev/null -m 10 -w "%{http_code}" http://127.0.0.1:$p/up); [ "$c" = 200 ] || { bad=1; echo "  $p/up = $c"; }; done
  b=$(sed -n "s/^JDY2_PUBLIC_BASE=//p" /opt/jdy2/jdy2.conf | tail -1 | tr -d "\""); for u in / /m/ /api/v1/auth/me /api/v1/market/products /api/v1/weixin/bind/status /api/v1/ops/launch; do echo "  $u $(curl -sk -o /dev/null -m 15 -w "%{http_code}" "$b$u")"; done
  cd /opt/jdy2; for f in $(find . -path "*/storage/logs/*.log" -mmin -10 -not -path "./src*" 2>/dev/null); do c=$(awk -v t="$(TZ=Asia/Shanghai date -d "-10 min" "+[%F %T")" "substr(\$0,1,20)>=t" "$f" | grep -cE "\.(ERROR|CRITICAL|EMERGENCY):"); [ "$c" = 0 ] || echo "  $f 近 10 分钟错误 $c"; done; [ $bad = 0 ]'; }
case "${1:-}" in
  plan) [[ ! -f $W/ok ]] || mv $W/ok $W/ok.old; python3 r16.py all --site dev || die "清单没生成好"
    o=$(python3 演练/开发服独有改动.py); echo "$o"; n=$(grep '^来源不明' <<< "$o" | awk '{print $2}')
    x=$(awk '/^来源不明/{f=1;next} f&&/^  [MD] /{print $2, $3; next} f{f=0}' <<< "$o" | grep -vxF -f 演练/开发服已看过.txt | grep -vxF -f <(awk -F'\t' '$1=="M" && $3==$4{print $2, $3}' $W/清单.tsv; echo -) || true)   # 线上已经和要发的一模一样的不算独有改动
    [[ -n "$n" && -z "$x" ]] || die "开发服务器上有没看过的改动，覆盖会丢，先问是谁改的：$x"; md5 -q $W/r16.tgz > $W/ok; echo "开发服包可用";;
  dry) fresh; on "mkdir -p -m 700 $DRY" ; put $DRY || die 传包; on "cd $DRY; R16_B=$DRY bash x/check.sh before; for f in x/*.sh; do bash -n \$f || echo 语法错 \$f; done; for f in \$(cd x/tree; find . -name '*.php' -not -path './overlay/*'); do php -l x/tree/\$f; done 2>&1 | grep -v '^No syntax' | head; echo php语法查完"
    on 'cd /opt/jdy2; echo "单机（没写角色即含任务机）：$(grep -c ^JDY2_ROLES= jdy2.conf)；出口键 $(grep -c ^JDY2_WEIXIN_EGRESS_IPS= jdy2.conf)；最近全库备份 $(ls backup-daily | tail -1) $(du -sh backup-daily/$(ls backup-daily | tail -1) | cut -f1)；空闲 $(df -h /opt | tail -1 | awk "{print \$4}")"';;
  gate) bash gate-db.sh | on 'bash -s';;
  smoke) smoke;;
  upload) go; fresh; [[ $(( $(date +%s) - $(stat -f %m $W/ok) )) -lt 3600 ]] || die "清单超过 1 小时，重跑 dev.sh plan"; on "[ ! -e $B/bak/done ]" || die "开发服上已有一份预演备份：上次预演没收尾，先 rollback 再 reset"
    on "mkdir -p -m 700 $B" && put $B && on "$ENVS bash $B/x/check.sh before" || die "开发服和清单对不上，有人刚改过，重跑 plan";;
  backup) go; on "$ENVS bash $B/x/backup.sh" || die 代码备份; on "$ENVS bash $B/x/verify-code.sh" || die 代码备份核实; on "$ENVS bash $B/x/dev-backup-db.sh" | tee /dev/stderr | grep 库备份完整 >/dev/null || die 库备份;;
  migrate) go; on "$ENVS bash $B/x/migrate.sh" | tee /dev/stderr | grep R16_MIGRATED >/dev/null || die 迁移;;
  back) go; on "grep -q '^JDY2_WEIXIN_EGRESS_IPS=' /opt/jdy2/jdy2.conf || echo JDY2_WEIXIN_EGRESS_IPS=$IP >> /opt/jdy2/jdy2.conf"   # 开发服自己的出口地址；必须在发网关前写好，否则会写成正式站的
    for s in ${2:-billing installer market partner ops ai custops log gateway}; do [[ " ${SKIP:-} " != *" $s-service "* ]] || { echo "跳过 $s"; continue; }; on "$ENVS bash $B/x/service.sh $s" && smoke || die "$s 没过：dev.sh rollback ${s}-service 只退它，或 dev.sh rollback 全退"; done;;
  fe) go; on "cd $B && export NODE_OPTIONS=--max-old-space-size=8192 && $ENVS bash x/frontend.sh 2>&1 | tee frontend.log | tail -25"; on "grep -q R16_FE_DONE $B/frontend.log" || die "前端没构建完，看 $B/frontend.log；要退前端用 dev.sh rollback"; smoke;;
  after) on "$ENVS bash $B/x/check.sh after";;
  rollback) go; shift; [[ $# != 0 || "${R16_DEV_ALL:-}" == 是 ]] || die '开发服上不做整体回退（会冲掉走查）；确实要退先 export R16_DEV_ALL=是'; on "$ENVS bash $B/x/rollback.sh $*" && smoke;;
  reset) go; on "$ENVS bash $B/x/check.sh rolled" || die "还没退干净"; on "mv $B $B.\$(date +%s)"; echo "已收起，可以重新 plan、upload";;
  *) sed -n 2,8p "$0";;
esac
