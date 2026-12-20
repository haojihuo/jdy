#!/usr/bin/env bash
# jdy2：把 crontab 服务生成的任务清单 /opt/jdy2/crontab/crontab/1146645215.cron 装进专用用户 jdy2cron 的 crontab（不碰 root）。
# 每分钟由 /etc/cron.d/jdy2-crontab-sync 跑；文件 md5 变了、或 runtime/cron.install-request 存在才重装。
#
# 安全卡口：上游把请求里的 minute/hour/day/month/week 原样拼进 cron 行（可用换行注入任意命令），t_title 也原样进注释行。
# 这里对每一行做白名单：要么空行 / 注释，要么「5 个 cron 字段 + /usr/bin/php /opt/jdy2/crontab/<脚本> <纯字母数字参数>
# [2>&1 | /usr/bin/php /opt/jdy2/crontab/addcrontabrecord.php <参数>]」。
# 不合规的行只丢掉那一行并记日志，其余照装（审计 Z-057：原来是「任一行不符就整个文件拒装」，
# 于是任何人塞进一条坏任务，全平台所有企业的定时任务就都停在上一版）。
# 每条任务外面再包一层 flock -n（审计 Z-124）：同一条任务上一轮还没跑完时，下一轮直接不启动，不会并发重复发送。
set -euo pipefail
exec 9>"/opt/jdy2/run/crontab-sync.lock"; flock -n 9 || exit 0
f="/opt/jdy2/crontab/crontab/1146645215.cron"; st="/opt/jdy2/crontab/runtime/cron.installed.md5"; req="/opt/jdy2/crontab/runtime/cron.install-request"; logf="/opt/jdy2/logs/crontab-sync.log"
lockdir="/opt/jdy2/crontab/runtime/cronlock"
[[ -f "$f" ]] || exit 0
new=$(md5sum "$f" | cut -d' ' -f1); old=$(cat "$st" 2>/dev/null || true)
[[ "$new" != "$old" || -f "$req" ]] || exit 0

field='[0-9*/,-]{1,20}'
arg='[A-Za-z0-9_./:-]{1,120}'
job="/usr/bin/php /opt/jdy2/crontab/[A-Za-z0-9_./-]{1,120}\.php( $arg){0,6}"
rec="( 2>&1 \| /usr/bin/php /opt/jdy2/crontab/addcrontabrecord\.php( $arg){0,6})?"
line_re="^(($field ){5})($job$rec)$"
# 时间字段还要按取值查（第二轮 R2-02）：只看字符集的话 99、*/0 这样的值能过上面的正则，
# 但 crontab 命令会因为这一行拒绝整个文件，全平台的任务清单就停在上一版。
item_re='^([*]|([0-9]{1,2})(-([0-9]{1,2}))?)(/([0-9]{1,2}))?$'
field_ok() {   # <字段值> <最小> <最大>
  local v="$1" lo="$2" hi="$3" item a b s items
  [[ -n "$v" && "$v" != ,* && "$v" != *, && "$v" != *,,* ]] || return 1
  IFS=, read -r -a items <<< "$v"
  for item in "${items[@]}"; do
    [[ "$item" =~ $item_re ]] || return 1
    if [[ "${BASH_REMATCH[1]}" != '*' ]]; then
      a=$((10#${BASH_REMATCH[2]})); b=$a
      [[ -n "${BASH_REMATCH[4]}" ]] && b=$((10#${BASH_REMATCH[4]}))
      (( a >= lo && b <= hi && a <= b )) || return 1
    fi
    if [[ -n "${BASH_REMATCH[6]}" ]]; then
      s=$((10#${BASH_REMATCH[6]})); (( s >= 1 && s <= hi )) || return 1
    fi
  done
  return 0
}
sched_ok() {   # <"分 时 日 月 周 ">
  local m h d mo w rest
  read -r m h d mo w rest <<< "$1"
  field_ok "$m" 0 59 && field_ok "$h" 0 23 && field_ok "$d" 1 31 && field_ok "$mo" 1 12 && field_ok "$w" 0 7
}
out=$(mktemp /opt/jdy2/run/crontab-sync.XXXXXX); trap 'rm -f "$out"' EXIT
dropped=0; kept=0; n=0
printf 'CRON_TZ=Asia/Shanghai\n' > "$out"
while IFS= read -r line || [[ -n "$line" ]]; do
  n=$((n+1))
  [[ -z "${line//[[:space:]]/}" ]] && { printf '\n' >> "$out"; continue; }
  # 回车 / 控制字符是 cron 字段注入的常见载体：带了就丢这一行（注释行也一样）
  if [[ "$line" =~ [[:cntrl:]] ]]; then
    echo "$(date '+%F %T') DROPPED line $n (control chars)" >> "$logf"; dropped=$((dropped+1)); continue
  fi
  if [[ "$line" =~ ^[[:space:]]*# ]]; then
    (( ${#line} <= 300 )) && printf '%s\n' "$line" >> "$out"
    continue
  fi
  if [[ "$line" == *..* ]] || ! [[ "$line" =~ $line_re ]]; then
    echo "$(date '+%F %T') DROPPED line $n: ${line:0:160}" >> "$logf"; dropped=$((dropped+1)); continue
  fi
  sched="${BASH_REMATCH[1]}"; cmd="${BASH_REMATCH[3]}"
  if ! sched_ok "$sched"; then
    echo "$(date '+%F %T') DROPPED line $n (time field out of range): ${line:0:160}" >> "$logf"; dropped=$((dropped+1)); continue
  fi
  # 白名单保证了命令里没有引号、分号、反引号、$、%，放进单引号交给 flock -c 是安全的；锁文件名取命令的 md5，同一条任务同一把锁
  key=$(printf '%s' "$cmd" | md5sum | cut -c1-16)
  printf "%s/usr/bin/flock -n %s/%s.lock -c '%s'\n" "$sched" "$lockdir" "$key" "$cmd" >> "$out"
  kept=$((kept+1))
done < "$f"
# 清单里的月日时分是消息中心按北京时间写的（它的 php-fpm 时区是 Asia/Shanghai），机器的系统时区不一定是
# （老机器是 America/New_York：2026-12-03 实测北京时间到点不发，要晚 13 个小时）。所以上面第一行先写了 CRON_TZ。
# 上面的检查都过了，crontab 命令仍可能拒绝（不同发行版的 cron 规则有出入）。它是「一行不行整份拒绝」，
# 所以装不上时再逐行用 crontab -T（只检查不安装）筛一遍，只丢它不认的那几行；这样还装不上才算失败。
# 失败时不更新 md5：下一分钟会再试，并且每次都在日志里留一条 INSTALL FAILED，不会悄悄停在旧清单上。
if ! crontab -u jdy2cron "$out" 2>> "$logf"; then
  out2=$(mktemp /opt/jdy2/run/crontab-sync.XXXXXX); one=$(mktemp /opt/jdy2/run/crontab-sync.XXXXXX)
  trap 'rm -f "$out" "$out2" "$one"' EXIT
  ok2=0
  if crontab -T /dev/null >/dev/null 2>&1; then
    : > "$out2"; kept=0
    while IFS= read -r line || [[ -n "$line" ]]; do
      if [[ -z "${line//[[:space:]]/}" || "$line" =~ ^[[:space:]]*# || "$line" == CRON_TZ=* ]]; then
        printf '%s\n' "$line" >> "$out2"; continue
      fi
      printf '%s\n' "$line" > "$one"
      if crontab -T "$one" >/dev/null 2>&1; then
        printf '%s\n' "$line" >> "$out2"; kept=$((kept+1))
      else
        echo "$(date '+%F %T') DROPPED by crontab -T: ${line:0:160}" >> "$logf"; dropped=$((dropped+1))
      fi
    done < "$out"
    crontab -u jdy2cron "$out2" 2>> "$logf" && ok2=1
  fi
  if (( ! ok2 )); then
    echo "$(date '+%F %T') INSTALL FAILED for $new: crontab refused the file, previous list is still active (will retry next minute)" >> "$logf"
    exit 1
  fi
fi
echo "$new" > "$st"; rm -f "$req"
echo "$(date '+%F %T') installed $new ($kept jobs, $dropped dropped)" >> "$logf"
