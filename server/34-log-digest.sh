#!/usr/bin/env bash
# 34：日志中心「系统日志摘要 + 汇聚器授权 + 分区维护 / 归档」（平台后台第二波 X1；契约 product/23 X1 / E1 / E4，设计 product/admin-plan/A3 LG4 / LG5 / LG8）
#     —— 以 root 运行的 /opt/jdy2/bin/log-digest.php（源文件 log-service/ops/log-digest.php，随 sync-src.sh log-service 同步）：
#       · digest（每 5 分钟）：Laravel / php-fpm / nginx 文件日志增量摘要 → sys_digest；jdy2_guard → security_events；
#                             cronwrap 记账 → job_runs；本机探测 / 磁盘 / 证书 / 积压 → health_checks。全部经 log-service 写入口投递（来源 log-digest，专属口令）。
#       · tail（每分钟）：白名单日志「最近 200 行」脱敏快照 → /opt/jdy2/run/logtail（0750 root:nginx，文件 0640），后台「系统日志」只读这里。
#       · maint all（每天 03:20）：补月分区（root DDL）、只读汇聚账号逐列授权、过期分区 导出 jsonl.gz + sha256 校验后才 DROP、非分区表过期清理。
#       · maint grants（每小时第 7 分）：jdy2_log_reader 的列级 SELECT 与 sync-sources.json 白名单精确对齐（多的收回、少的补上；新开的租户库自动纳入）。
#     安全：root 只读固定白名单路径（不接受外部路径；hardsys / bridge / 口令文件 / 备份永远排除）；打开文件逐级校验（lstat→fopen→fstat inode→realpath）；
#           写进日志库和快照的一切文本先脱敏；口令只从 jdy2.conf 读 JDY2_LOG_TOKEN_LOG_DIGEST，不打印、不进命令行。
#     用法：bash 34-log-digest.sh              安装 / 更新（幂等）：装脚本、建目录、写 /etc/cron.d/jdy2-log-digest，跑一次 tail / grants / selftest
#           bash 34-log-digest.sh --dry-run    什么都不写，只列出会做什么
#           bash 34-log-digest.sh digest|tail|flush|selftest|maint [partitions|grants|archive|retention|all]   手动跑一次（每种一把锁）
#     依赖：先跑 31-log-service.sh（建 jdy2_log_reader、生成 JDY2_LOG_TOKEN_LOG_DIGEST、登记到 LOG_SOURCE_TOKENS）。
#     只写 /opt/jdy2/bin/log-digest.php、/opt/jdy2/bin/log-sync-sources.json、/opt/jdy2/run/{log-digest,cronwrap,cronwrap-root,logtail}、
#           /opt/jdy2/backup/logs、/opt/jdy2/logs/log-digest.log、/etc/cron.d/jdy2-log-digest。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"

MODE=install
RUN_ARGS=()
while (( $# )); do
  case "$1" in
    --dry-run) MKT_DRY=1 ;;
    digest|tail|flush|selftest) MODE=run; RUN_ARGS=("$1") ;;
    maint) MODE=run; RUN_ARGS=(maint "${2:-all}"); [[ $# -ge 2 ]] && shift ;;
    *) die "用法：$0 [--dry-run | digest | tail | flush | selftest | maint [partitions|grants|archive|retention|all]]" ;;
  esac
  shift
done
load_conf

LG_ROOT=$JDY2_ROOT/log-service
SRC_PHP=$LG_ROOT/ops/log-digest.php
SRC_SPEC=$LG_ROOT/ops/sync-sources.json
DST_PHP=$JDY2_BIN/log-digest.php
DST_SPEC=$JDY2_BIN/log-sync-sources.json
RUN_DIR=$JDY2_ROOT/run
OUT_LOG=$JDY2_LOG/log-digest.log
PHP=/usr/bin/php
for p in "$DST_PHP" "$DST_SPEC" "$RUN_DIR/log-digest" "$RUN_DIR/cronwrap" "$RUN_DIR/cronwrap-root" "$RUN_DIR/logtail" "$JDY2_BAK/logs" /etc/cron.d/jdy2-log-digest; do
  guard_path "$p"
done

# ---- 手动跑一次 ------------------------------------------------------------------------------------
if [[ "$MODE" == run ]]; then
  [[ -f "$DST_PHP" ]] || die "没装 $DST_PHP（先 bash $0）"
  case "${RUN_ARGS[1]:-}" in ''|partitions|grants|archive|retention|all) ;; *) die "maint 只认 partitions|grants|archive|retention|all" ;; esac
  lock="$RUN_DIR/log-digest-${RUN_ARGS[0]}.lock"
  [[ -L "$lock" ]] && die "$lock 是符号链接"
  exec 9>>"$lock" || die "开不了锁文件 $lock"
  flock -n 9 || die "${RUN_ARGS[0]} 正在跑（$lock），稍后再试"
  exec "$PHP" -d memory_limit=512M "$DST_PHP" "${RUN_ARGS[@]}"
fi

# ---- 0. 前置检查 ------------------------------------------------------------------------------------
[[ -x "$PHP" ]] || die "没有 $PHP"
"$PHP" -m 2>/dev/null | grep -qx zlib || die "PHP 缺 zlib（归档 gz 要用）"
"$PHP" -m 2>/dev/null | grep -qx curl || die "PHP 缺 curl（投递写入口要用）"
command -v mysql >/dev/null || die "没有 mysql 客户端（maint 用 root 走 socket）"
if [[ -z "${JDY2_LOG_TOKEN_LOG_DIGEST:-}" ]]; then
  if (( MKT_DRY )); then warn "[dry-run] jdy2.conf 还没有 JDY2_LOG_TOKEN_LOG_DIGEST（真跑前先跑 31-log-service.sh）"
  else die "jdy2.conf 没有 JDY2_LOG_TOKEN_LOG_DIGEST：先跑 31-log-service.sh（它生成口令并登记到 log-service）"; fi
fi
for f in "$SRC_PHP" "$SRC_SPEC"; do
  if [[ ! -f "$f" ]]; then
    (( MKT_DRY )) && { warn "[dry-run] 缺 $f（真跑前先 sync-src.sh log-service）"; continue; }
    die "缺 $f（先 sync-src.sh log-service）"
  fi
  # root 要执行 / 信任的源文件：不能是链接，属主 root，组和其他人不可写（防 web 用户改了它借 root 执行）
  [[ -L "$f" ]] && die "$f 是符号链接，拒绝"
  st=$(stat -c '%U %a' "$f")
  [[ "${st%% *}" == root ]] || die "$f 属主不是 root（$st），拒绝"
  (( (8#${st##* } & 8#022) == 0 )) || die "$f 组或其他人可写（$st），拒绝"
done
if [[ -f "$SRC_PHP" ]]; then
  "$PHP" -l "$SRC_PHP" >/dev/null 2>&1 || die "$SRC_PHP 语法检查没过"
fi
if [[ -f "$SRC_SPEC" ]]; then
  "$PHP" -r 'exit(is_array(json_decode((string) file_get_contents($argv[1]), true)) ? 0 : 1);' "$SRC_SPEC" || die "$SRC_SPEC 不是合法 JSON"
fi
mkt_dry_init 34

# ---- 1. 装脚本和白名单（root 0700 / 0600）----------------------------------------------------------------
if [[ -f "$SRC_PHP" ]]; then mkt_put "$DST_PHP" 700 root:root < "$SRC_PHP"; fi
if [[ -f "$SRC_SPEC" ]]; then mkt_put "$DST_SPEC" 600 root:root < "$SRC_SPEC"; fi
log "log-digest.php / log-sync-sources.json $( (( MKT_DRY )) && echo 已核对 || echo 已装)"

# ---- 2. 目录 ---------------------------------------------------------------------------------------
# cronwrap：nginx 跑的任务记账（1770 root:nginx：nginx 能建文件，删不了别人的）；cronwrap-root：root 任务记账（0700，和 nginx 可写目录分开）
# logtail：快照（0750 root:nginx：log-service 只读）；log-digest：状态 / pending（0700）；backup/logs：归档（0700）
mkdir_safe() {   # mkdir_safe <目录> <权限> <属主:属组>：已存在且是符号链接 → 拒绝
  local d=$1 m=$2 o=$3
  [[ -L "$d" ]] && die "$d 是符号链接，拒绝"
  if (( MKT_DRY )); then
    if [[ -d "$d" ]]; then log "[dry-run] $d 已有（$(stat -c '%a %U:%G' "$d")，会设为 $m $o）"; else log "[dry-run] 会建 $d（$m $o）"; fi
    return 0
  fi
  install -d -m "$m" -o "${o%%:*}" -g "${o##*:}" "$d"
  chmod "$m" "$d"; chown "$o" "$d"
}
[[ -d "$JDY2_BAK" ]] || mkdir_safe "$JDY2_BAK" 700 root:root
mkdir_safe "$RUN_DIR/log-digest" 700 root:root
mkdir_safe "$RUN_DIR/cronwrap" 1770 root:$RUN_GROUP
mkdir_safe "$RUN_DIR/cronwrap-root" 700 root:root
mkdir_safe "$RUN_DIR/logtail" 750 root:$RUN_GROUP
mkdir_safe "$JDY2_BAK/logs" 700 root:root
if (( ! MKT_DRY )); then
  touch "$OUT_LOG"; chown root:root "$OUT_LOG"; chmod 640 "$OUT_LOG"
fi

# ---- 3. 定时任务 -----------------------------------------------------------------------------------
# 每种模式一把 flock（-E 75 = 锁被占，cronwrap -k 75 记为「跳过」）；timeout 兜底。时间按本机时区。
lk() { printf '%s/log-digest-%s.lock' "$RUN_DIR" "$1"; }
cw="$JDY2_BIN/jdy2-cronwrap.sh"
mkt_put /etc/cron.d/jdy2-log-digest 644 root:root <<EOF
# jdy2（5174）日志中心：系统日志摘要 / 快照 / 分区维护。由 /opt/jdy2/bin/34-log-digest.sh 生成，别手改。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
# 白名单日志最近 200 行脱敏快照（后台「系统日志」）
* * * * * root $cw log-tail -k 75 -- flock -n -E 75 $(lk tail) timeout -k 10 50 $PHP $DST_PHP tail >> $OUT_LOG 2>&1
# 文件日志增量摘要 + 定时任务记账 + 健康探测 → log-service
*/5 * * * * root $cw log-digest -k 75 -- flock -n -E 75 $(lk digest) timeout -k 30 280 $PHP -d memory_limit=512M $DST_PHP digest >> $OUT_LOG 2>&1
# 汇聚器只读账号逐列授权与白名单对齐（新租户库自动纳入）
7 * * * * root $cw log-grants -k 75 -- flock -n -E 75 $(lk maint) timeout -k 30 600 $PHP $DST_PHP maint grants >> $OUT_LOG 2>&1
# 补月分区、过期分区归档（jsonl.gz + sha256 校验后才 DROP）、非分区表过期清理
20 3 * * * root $cw log-maint -k 75 -- flock -n -E 75 $(lk maint) timeout -k 60 7200 $PHP -d memory_limit=1G $DST_PHP maint all >> $OUT_LOG 2>&1
EOF
(( MKT_DRY )) || ensure_cron_running || true
log "定时任务：/etc/cron.d/jdy2-log-digest（tail 每分钟、digest 每 5 分钟、grants 每小时、maint 每天 03:20）"

# ---- 4. 收尾：跑一次 grants / tail / selftest -----------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行：log-digest.php maint grants、tail、selftest；没有写任何东西。渲染结果在 $MKT_DRY_DIR"
  echo JDY2_34_DRYRUN_DONE
  exit 0
fi
[[ -x "$cw" ]] || warn "没有 $cw（先 sync-src.sh bin）：定时任务照常跑，只是不记账"
"$PHP" "$DST_PHP" maint grants >> "$OUT_LOG" 2>&1 && log "汇聚器只读账号授权已对齐" || { tail -5 "$OUT_LOG"; die "maint grants 失败"; }
"$PHP" "$DST_PHP" maint partitions >> "$OUT_LOG" 2>&1 && log "月分区已补齐" || { tail -5 "$OUT_LOG"; die "maint partitions 失败"; }
"$PHP" "$DST_PHP" tail >> "$OUT_LOG" 2>&1 && log "日志快照：$(find "$RUN_DIR/logtail" -maxdepth 1 -name '*.txt' | wc -l) 个" || warn "tail 失败（看 $OUT_LOG）"
if "$PHP" "$DST_PHP" selftest; then
  echo JDY2_34_DONE
else
  die "装好了，但自检没过（见上）。log-service 没更新到 X1 版本 / 31 没重跑时写入口会拒 log-digest 的口令"
fi
