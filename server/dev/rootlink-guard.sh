#!/usr/bin/busybox sh
# 守护 /bin /sbin /lib /lib64：每分钟看一次，缺了就补回并记日志。只补「完全不存在」的，已有的目录或文件一律不动。
# 必须用静态编译的 busybox 常驻运行：/lib64 没了以后，新启动的普通程序（包括 /usr/bin/bash、cron 拉起的命令）都跑不起来。
#   $1 = 根目录前缀（测试用，正式为空）  $2 = once 只跑一轮
R="${1:-}"; LOG="${JDY_GUARD_LOG:-/var/log/jdy2-rootlink-guard.log}"; B=/usr/bin/busybox
while :; do
  for n in bin sbin lib lib64; do
    p="$R/$n"
    if [ ! -e "$p" ] && [ ! -L "$p" ] && [ -d "$R/usr/$n" ]; then
      if $B ln -s "usr/$n" "$p"; then s=已补回; else s=补回失败; fi
      echo "$($B date -u '+%Y-%m-%dT%H:%M:%SZ') $p 缺失，$s" >> "$LOG"
    fi
  done
  [ "${2:-}" = once ] && break
  $B sleep 60
done
