#!/usr/bin/env bash
# jdy2-cronwrap：给 /etc/cron.d/jdy2-* 里的任务包一层，记「开始 / 结束 / 退出码 / 耗时」（A3 LG5 job_runs；契约 product/23 X1）。
#   原命令照常执行，标准输入 / 输出 / 错误原样继承（cron 行上的 >> 重定向照旧生效）；退出码 = 原命令的退出码。
#   记不下来（目录不在、不可写）就只跑命令，绝不因为记账影响任务本身。
#
# 用法（cron 行里）：
#   * * * * * nginx /opt/jdy2/bin/jdy2-cronwrap.sh <任务名> [-d <工作目录>] [-k <跳过码>] -- <命令> [参数...] >> /opt/jdy2/logs/x.log 2>&1
#   任务名：小写字母数字 . _ -，≤64；-d 等价于原来行里的 `cd <目录> &&`；-k 配合 flock -n -E <码>：锁被占的那一轮记为「跳过」而不是失败。
#
# 记账：一行 JSON 追加到 /opt/jdy2/run/cronwrap/runs-<UTC 分钟>-<uid>.jsonl（root 的任务写 /opt/jdy2/run/cronwrap-root/，0700，
#   不和 nginx 可写目录混用，免得 nginx 预先放一个同名符号链接让 root 去追加）。root 的 34-log-digest.sh 每 5 分钟收走、汇总进 job_runs。
#   失败时附上本次输出文件（若标准输出是普通文件）的最后 5 行（base64，入库前由摘要器脱敏）；读的是 /proc/$$/fd/1 本身，不按路径重新打开。
# 由 sync-src.sh bin 装到 /opt/jdy2/bin（与各部署脚本同步），34-log-digest.sh 建记账目录。
job=${1:-}
shift || true
dir=
skip=
while (( $# )); do
  case "$1" in
    -d) dir=${2:-}; shift 2 || shift ;;
    -k) skip=${2:-}; shift 2 || shift ;;   # 这个退出码表示「锁被占、本轮跳过」（如 flock -E 75），记账时不算失败
    --) shift; break ;;
    *) break ;;
  esac
done
[[ "$skip" =~ ^[0-9]{1,3}$ ]] || skip=
[[ "$job" =~ ^[a-z0-9][a-z0-9._-]{0,63}$ ]] || job=unnamed
if (( $# == 0 )); then echo "jdy2-cronwrap: 没有命令" >&2; exit 2; fi

t0=$(date +%s%3N)
rc=0
if [[ -n "$dir" ]] && ! cd -- "$dir"; then
  rc=1
else
  "$@"
  rc=$?
fi
t1=$(date +%s%3N)

uid=$(id -u)
if [[ "$uid" == 0 ]]; then spool=/opt/jdy2/run/cronwrap-root; else spool=/opt/jdy2/run/cronwrap; fi
if [[ -d "$spool" && ! -L "$spool" && -w "$spool" ]]; then
  sample=
  if (( rc != 0 )) && [[ "$rc" != "$skip" && -f /proc/$$/fd/1 ]]; then
    sample=$(tail -c 4096 /proc/$$/fd/1 2>/dev/null | tail -n 5 | head -c 800 | base64 -w0 2>/dev/null || true)
  fi
  f="$spool/runs-$(date -u +%Y%m%d%H%M)-$uid.jsonl"
  if [[ ! -L "$f" ]]; then
    sk=0; [[ -n "$skip" && "$rc" == "$skip" ]] && sk=1
    ( umask 027; printf '{"v":1,"job":"%s","s":%s,"e":%s,"rc":%d,"skip":%d,"pid":%d,"sample":"%s"}\n' \
        "$job" "${t0:-0}" "${t1:-0}" "$rc" "$sk" "$$" "$sample" >> "$f" ) 2>/dev/null || true
  fi
fi
exit "$rc"
