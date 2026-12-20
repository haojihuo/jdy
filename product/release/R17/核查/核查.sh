#!/usr/bin/env bash
# R17 上线前核查总入口：全部只读。要等总控通知才跑：export R17_CHECK=总控已通知
# 用法：./核查.sh all | db | flow | rich | files | conf | cdn [公开图片路径]
set -uo pipefail
cd "$(dirname "$0")"; E=root@110.42.0.134
[[ "${R17_CHECK:-}" == 总控已通知 ]] || { echo "还没有总控通知，不执行"; exit 1; }
S() { local h=$1; shift; ssh -o BatchMode=yes -o ConnectTimeout=20 -o ControlPath=none -o "ProxyCommand=ssh -o BatchMode=yes -o ControlPath=none -W %h:%p $E" "root@172.16.0.$h" "$@"; }
# PHP 走标准输入，不在服务器上落文件；用该服务自己的系统用户跑，避免留下 root 属主的缓存
php_on() { S "$1" "cd $2 && runuser -u \$(stat -c %U storage) -- nice -n 19 php -d memory_limit=1G -- ${4:-}" < "$3"; }
NC=/opt/jdy2/newcube/services
db() { S 8 'bash -s' < 1-数据库.sh; }
flow() { php_on 9 $NC/workflow-service 2-流程.php; }
rich() { php_on 9 $NC/forms-service 3-单据富文本.php; }
files() { echo "## 附件归属"; php_on 9 $NC/oss-service ../../../../server/xd-file-owner-stats.php --disk; }
conf() { local s; s=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n'); for h in 6 7 9; do { echo "SALT=$s"; cat 4-配置.sh; } | S $h 'bash -s'; done; }
cdn() { local m=r17chk$RANDOM$RANDOM; echo "## CDN"; MARK=$m bash 5-CDN.sh jdy.jdyclouds.com "${1:-}"; sleep 3
  echo "  入口机收到的写法（和送出的逐条比，少了或变了就是 CDN 改写、拦下了）"; ssh -o BatchMode=yes $E "tail -n 200000 /var/log/nginx/jdy2-front.access.log | grep -oE '\"GET [^ ]*$m[^ ]*' | sort | uniq -c"; }
case "${1:-}" in all) db; flow; rich; files; conf; cdn "${2:-}" ;; db|flow|rich|files|conf) "$1" ;; cdn) cdn "${2:-}" ;; *) sed -n 2,3p "$0" ;; esac
