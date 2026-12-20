#!/usr/bin/env bash
# 37：配置变更单的 root 执行器（平台后台第三波 Y5；契约 product/24 Y5 / F4 / F7；设计 A4 §2.4 B 类、C9）。
#
#   用法：bash 37-config-executor.sh install     安装 / 更新：jdy2.conf 补开关（缺省 false）、网关建表 ops_config_changes、
#                                                网关 .env 写 OPS_CONFIG_EXECUTOR_ENABLED、备份目录、/etc/cron.d/jdy2-config-executor
#         bash 37-config-executor.sh run         cron 每分钟一次（root）：执行一张已批准的变更单（见下）
#         bash 37-config-executor.sh status      只读：开关、各状态单数、最近 10 张的结果（不输出任何配置值）
#
# 一轮 run（同一时刻只有一个：flock -n /run/jdy2-config-executor.lock，被占即退出码 75 = 跳过）：
#   0. 网关 .env 的 OPS_CONFIG_EXECUTOR_ENABLED 与 jdy2.conf 的 JDY2_OPS_CONFIG_EXECUTOR_ENABLED 对齐（界面与执行器一致）；
#      开关不是 true → 什么都不做（F7：缺省 false）。
#   1. 收尾：上一轮中途被杀留下的 running 单（持锁时出现 = 孤儿）→ 按状态文件把键恢复原值、重跑脚本，记 failed / interrupted_*；
#      批准超过 24 小时没执行的 → expired。
#   2. 取最早一张 approved 单，把库里的一切当不可信输入重新校验：
#        - 键必须在本文件写死的首批名单 KEY_ALLOW（5 个，键 → 固定脚本 + 值的上限集合；与网关 ConfigChangeCatalog::KEY_ALLOW 一致）；
#        - 登记表 /opt/jdy2/bin/config-registry.json 里该键（conf:<键>，非密钥）必须带 change，值在 change.values 里、脚本 = 写死的脚本；
#        - 值匹配 ^[A-Za-z0-9._-]{1,32}$；两位复核人都在、彼此不同、都不是提交人（员工 id 与用户 id 都比）。
#      不合格 → failed / rejected_invalid，不碰 jdy2.conf。
#   3. 认领（approved → running，按行数判断抢到没有）→ 备份 jdy2.conf（$JDY2_BAK/config-changes/，700 目录、600 文件，留最近 30 份）
#      → 写状态文件（键、原状态、原值、备份名）→ 持 /run/jdy2-conf.lock 只改这一个键（原子替换、保留权限属主）
#      → 跑对应脚本（timeout 40 分钟，输出只进 $JDY2_LOG/config-executor/<单号>.log，600）→ 健康检查（服务 /up 或 /health + 网关 /up）。
#   4. 成功 → succeeded；脚本失败或健康不过 → 键恢复原值（只恢复这个键：脚本自己可能往 jdy2.conf 补过别的键，整文件回滚会丢）
#      → 重跑同一脚本 → 再查健康 → failed（exec_result = failed_restored / failed_restore_failed）。整份备份留着供人工核对。
# 幂等：每一步都按库里状态推进；同一张单不会执行两次（认领是 UPDATE … WHERE status='approved'）。
# 不打印任何配置值与口令：屏幕和库里只有单号、键名、固定结果码与固定文字；脚本输出只进 600 日志。
# 库：网关主库 jdy2_newcube.ops_config_changes，用 MySQL root（本机 socket / mysql-root.cnf，同 lib.sh 的 mysql_root），只动这张表。
#
# 测试（只在临时目录）：CFGEXEC_ROOT=/tmp/jdy2-<x>/root CFGEXEC_DB=jdy2_tmp_<x> CFGEXEC_HEALTH_URL=http://127.0.0.1:194xx/…
#   ROOT 下放假的 jdy2.conf、bin/<脚本>、bin/config-registry.json、newcube/backend/.env；锁与备份都落在 ROOT 下。
#   不是 /opt/jdy2 时 ROOT 必须是 /tmp/jdy2-* 、库名必须是 jdy2_tmp_*，否则拒绝。
set -euo pipefail
umask 077

# ------------------------------------------------------------------ 写死的策略（改这里 = 改代码 + 两人复核）
# 首批 5 个低风险枚举键（F7；理由见 product/admin-handoff/Y5.md §1）：键|脚本|允许的值（空格分隔，上限集合）
KEY_ALLOW=(
  "JDY2_AI_PRIMARY|08-ai-service.sh|deepseek kimi"
  "JDY2_AI_TOOL_WORKERS|18-ai-tool-worker.sh|1 2 3 4"
  "JDY2_AI_WORKERS|08-ai-service.sh|1 2 3 4"
  "JDY2_CUSTOMER_CENTER_ENABLED|32-custops-service.sh|true false"
  "JDY2_LOG_SYNC_ENABLED|31-log-service.sh|true false"
)
SCRIPT_ALLOW=(08-ai-service.sh 18-ai-tool-worker.sh 31-log-service.sh 32-custops-service.sh)
KEY_RE='^JDY2_[A-Z0-9_]{2,59}$'
VALUE_RE='^[A-Za-z0-9._-]{1,32}$'
# 与网关 ConfigChangeCatalog::KEY_DENY 同义（名单写错也拦得住）
KEY_DENY_RE='(PASS|SECRET|TOKEN|KEY|SALT|PRIVATE|CREDENTIAL|CERT|SSL|REGISTER|REFERRAL|PROMO|ZHENYIN|MARKET|BRIDGE|DELEGAT)|^JDY2_(HS_|HARDSYS|OPS_CONFIG_EXECUTOR|GW_|DB_|DOMAIN|PUBLIC_|FRONT_|ENV$|AUTO_UPDATE|BACKUP|PLATFORM_COMPANY|TRUSTED_PROXY|FRAME_ANCESTORS|HSTS|RL_|MAX_BODY)|_(ENFORCE|GUARD)(_|$)'
APPROVE_TTL_HOURS=24
SCRIPT_TIMEOUT=2400
KEEP_BACKUPS=30

# ------------------------------------------------------------------ 路径（测试可改，生产固定）
ROOT=${CFGEXEC_ROOT:-/opt/jdy2}
DB=${CFGEXEC_DB:-jdy2_newcube}
if [[ "$ROOT" == /opt/jdy2 ]]; then
  [[ "$DB" == jdy2_newcube ]] || { echo "[jdy2] 生产模式库名只能是 jdy2_newcube" >&2; exit 2; }
  RUN_DIR=/run
  TEST_MODE=0
else
  [[ "$ROOT" =~ ^/tmp/jdy2-[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$ && "$ROOT" != *..* ]] || { echo "[jdy2] CFGEXEC_ROOT 只能是 /tmp/jdy2-* 下的目录" >&2; exit 2; }
  [[ "$DB" =~ ^jdy2_tmp_[A-Za-z0-9_]{1,40}$ ]] || { echo "[jdy2] 测试模式库名只能是 jdy2_tmp_*" >&2; exit 2; }
  RUN_DIR=$ROOT/run
  TEST_MODE=1
fi
CONF=$ROOT/jdy2.conf
BIN=$ROOT/bin
REG=$BIN/config-registry.json
BAKDIR=$ROOT/backup/config-changes
LOGDIR=$ROOT/logs/config-executor
GW_ENV=$ROOT/newcube/backend/.env
LOCK=$RUN_DIR/jdy2-config-executor.lock
CONF_LOCK=$RUN_DIR/jdy2-conf.lock
MYSQL_ROOT_CNF=$ROOT/mysql-root.cnf

log()  { printf '[jdy2-37] %s\n' "$*"; }
warn() { printf '[jdy2-37] %s\n' "$*" >&2; }
die()  { printf '[jdy2-37] %s\n' "$*" >&2; exit 1; }

[[ "$(id -u)" == 0 ]] || die "要 root"

sql() {   # sql <语句>：本函数的调用方只拼进校验过的整数和写死的字面值
  local args=(-N -B)
  if [[ -f "$MYSQL_ROOT_CNF" ]]; then args=("--defaults-extra-file=$MYSQL_ROOT_CNF" "${args[@]}"); else args=(-uroot "${args[@]}"); fi
  mysql "${args[@]}" "$DB" -e "$1" 2>/dev/null
}
now_utc() { date -u '+%Y-%m-%d %H:%M:%S'; }

conf_get() {   # conf_get <文件> <键>：最后一个生效行的值（不 source 整个文件，口令不进环境）；没有该键返回 1
  local f="$1" k="$2" line val found=1
  [[ -f "$f" ]] || return 1
  while IFS= read -r line || [[ -n "$line" ]]; do
    if [[ "$line" == "$k="* ]]; then val=${line#"$k="}; found=0; fi
  done < "$f"
  (( found == 0 )) || return 1
  printf '%s' "$val"
}

conf_put() {   # conf_put <文件> <键> <值|--delete>：只动这个键的生效行（第一行替换、其余同名删掉；没有就追加），原子替换、保留权限属主
  local f="$1" k="$2" v="$3" tmp line done_=0
  [[ -f "$f" && ! -L "$f" ]] || return 1
  tmp=$(mktemp "$f.cfgexec.XXXXXX") || return 1
  chmod --reference="$f" "$tmp" && chown --reference="$f" "$tmp" || { rm -f "$tmp"; return 1; }
  {
    while IFS= read -r line || [[ -n "$line" ]]; do
      if [[ "$line" == "$k="* ]]; then
        if [[ "$v" != --delete ]] && (( ! done_ )); then printf '%s=%s\n' "$k" "$v"; done_=1; fi
      else
        printf '%s\n' "$line"
      fi
    done < "$f"
    if [[ "$v" != --delete ]] && (( ! done_ )); then printf '%s=%s\n' "$k" "$v"; fi
  } > "$tmp" || { rm -f "$tmp"; return 1; }
  mv -f "$tmp" "$f"
}

conf_put_locked() {   # 与 lib.sh 的 ensure_conf_secret 用同一把锁，别的脚本同时补键时不互相覆盖
  local rc=0
  exec 8>>"$CONF_LOCK" || return 1
  flock -w 60 8 || { exec 8>&-; return 1; }
  conf_put "$@" || rc=1
  flock -u 8; exec 8>&-
  return $rc
}

policy_of() {   # policy_of <键> → 输出「脚本|值…」，不在名单返回 1
  local e
  for e in "${KEY_ALLOW[@]}"; do
    if [[ "${e%%|*}" == "$1" ]]; then printf '%s' "${e#*|}"; return 0; fi
  done
  return 1
}

in_words() {   # in_words <词> <空格分隔的列表>
  local w
  for w in $2; do [[ "$w" == "$1" ]] && return 0; done
  return 1
}

registry_change() {   # registry_change <键> → 「脚本<TAB>值 值…」（登记表里 conf:<键> 第一处带 change 的非密钥项）
  [[ -f "$REG" && ! -L "$REG" ]] || return 1
  jq -r --arg k "conf:$1" '
    [ .modules[]? | .keys[]? | select(type == "object" and .k == $k and (.secret // false) != true and (.change | type) == "object") ][0].change
    | select(. != null) | [ (.script // "" | tostring), ((.values // []) | map(tostring) | join(" ")) ] | @tsv' "$REG" 2>/dev/null
}

check_key_value() {   # check_key_value <键> <值> → 成功时设 CK_SCRIPT；失败返回 1 并设 CK_WHY
  local k="$1" v="$2" pol script allowed reg rscript rvalues
  CK_SCRIPT=; CK_WHY=
  [[ "$k" =~ $KEY_RE ]] || { CK_WHY=bad_key; return 1; }
  [[ ! "$k" =~ $KEY_DENY_RE ]] || { CK_WHY=key_denied; return 1; }
  pol=$(policy_of "$k") || { CK_WHY=key_not_allowed; return 1; }
  script=${pol%%|*}; allowed=${pol#*|}
  in_words "$script" "${SCRIPT_ALLOW[*]}" || { CK_WHY=script_not_allowed; return 1; }
  [[ "$v" =~ $VALUE_RE ]] || { CK_WHY=bad_value; return 1; }
  in_words "$v" "$allowed" || { CK_WHY=value_not_allowed; return 1; }
  reg=$(registry_change "$k") || reg=
  [[ -n "$reg" ]] || { CK_WHY=registry_missing; return 1; }
  rscript=${reg%%$'\t'*}; rvalues=${reg#*$'\t'}
  [[ "$rscript" == "$script" ]] || { CK_WHY=registry_script_mismatch; return 1; }
  in_words "$v" "$rvalues" || { CK_WHY=registry_value_missing; return 1; }
  [[ -f "$BIN/$script" && ! -L "$BIN/$script" ]] || { CK_WHY=script_missing; return 1; }
  CK_SCRIPT=$script
}

health_url() {   # health_url <脚本> → 该服务的健康地址
  local port
  if (( TEST_MODE )); then printf '%s' "${CFGEXEC_HEALTH_URL:-http://127.0.0.1:1/}"; return; fi
  case "$1" in
    08-ai-service.sh|18-ai-tool-worker.sh) port=$(conf_get "$CONF" JDY2_AI_PORT || true); printf 'http://127.0.0.1:%s/up' "${port:-9213}" ;;
    31-log-service.sh) port=$(conf_get "$CONF" JDY2_LOG_PORT || true); printf 'http://127.0.0.1:%s/health' "${port:-9231}" ;;
    32-custops-service.sh) port=$(conf_get "$CONF" JDY2_CUSTOPS_PORT || true); printf 'http://127.0.0.1:%s/health' "${port:-9232}" ;;
    *) printf 'http://127.0.0.1:1/' ;;
  esac
}

healthy() {   # healthy <脚本>：服务健康地址 + 网关 /up 都 200（最多等 60 秒）
  local u g i c1 c2
  u=$(health_url "$1")
  if (( TEST_MODE )); then g=$u; else g=http://127.0.0.1:8081/up; fi
  for i in $(seq 1 12); do
    c1=$(curl -s -o /dev/null -m 5 -w '%{http_code}' "$u" || true)
    c2=$(curl -s -o /dev/null -m 5 -w '%{http_code}' "$g" || true)
    [[ "$c1" == 200 && "$c2" == 200 ]] && return 0
    (( i < 12 )) && sleep "${CFGEXEC_HEALTH_SLEEP:-5}"
  done
  return 1
}

run_script() {   # run_script <脚本> <单号>：输出只进 600 日志；返回脚本退出码
  local s="$1" id="$2" out rc=0
  [[ ! -L "$LOGDIR" && ! -L "$LOGDIR/$id.log" ]] || return 1
  mkdir -p "$LOGDIR"; chmod 700 "$LOGDIR"
  out="$LOGDIR/$id.log"
  { printf '==== %s UTC  %s\n' "$(now_utc)" "$s"; } >> "$out"; chmod 600 "$out"
  timeout --kill-after=60 "$SCRIPT_TIMEOUT" bash "$BIN/$s" < /dev/null >> "$out" 2>&1 || rc=$?
  printf '==== rc=%s\n' "$rc" >> "$out"
  return "$rc"
}

finish() {   # finish <单号> <状态> <结果码> <rc> <固定文字>：只从 running 推进
  local id="$1" st="$2" res="$3" rc="$4" detail="$5" t
  t=$(now_utc)
  sql "UPDATE ops_config_changes SET status='$st', open_key=NULL, exec_finished_at='$t', exec_result='$res', exec_rc=$rc,
       exec_detail='$detail', updated_at='$t', version=version+1 WHERE id=$id AND status='running'" >/dev/null
  # 让 W4 快照（config-status.json）尽快重算，界面上的「当前值」跟上（33 的触发目录；文件内容不被读取）
  #   目录对运行用户可写：不往已有路径里写（可能是软链），建临时文件再 rename（rename 不跟随软链）
  local pd="$ROOT/run/config-probe" pt
  if [[ -d "$pd" && ! -L "$pd" ]] && pt=$(mktemp "$pd/.cfgexec.XXXXXX" 2>/dev/null); then mv -f -T "$pt" "$pd/request" 2>/dev/null || rm -f "$pt"; fi
}

close_invalid() {   # 已批准但校验不过：不认领，直接 failed
  local id="$1" why="$2" t
  t=$(now_utc)
  sql "UPDATE ops_config_changes SET status='failed', open_key=NULL, exec_finished_at='$t', exec_result='rejected_invalid',
       exec_detail='执行器拒绝：$why', updated_at='$t', version=version+1 WHERE id=$id AND status='approved'" >/dev/null
  warn "单 $id 校验不过（$why），已关单，没有改 jdy2.conf"
}

state_get() {   # state_get <状态文件> <字段>
  local line
  while IFS= read -r line || [[ -n "$line" ]]; do
    if [[ "$line" == "$2="* ]]; then printf '%s' "${line#"$2="}"; return 0; fi
  done < "$1"
  return 1
}

restore_key() {   # restore_key <状态文件>：把键恢复成执行前的样子（原来没有 → 删掉）
  local sf="$1" k os ov
  k=$(state_get "$sf" key) || return 1
  [[ "$k" =~ $KEY_RE ]] && policy_of "$k" >/dev/null || return 1
  os=$(state_get "$sf" old_state) || return 1
  if [[ "$os" == MISSING ]]; then conf_put_locked "$CONF" "$k" --delete
  else ov=$(state_get "$sf" old_value) || ov=; conf_put_locked "$CONF" "$k" "$ov"; fi
}

rollback() {   # rollback <单号> <脚本> <状态文件> <第一次 rc> <原因码前缀>
  local id="$1" s="$2" sf="$3" rc1="$4" pre="$5"
  if restore_key "$sf" && run_script "$s" "$id" && healthy "$s"; then
    finish "$id" failed "${pre}_restored" "$rc1" "执行失败，已恢复原值并重跑 $s，健康检查通过"
    warn "单 $id 执行失败（rc=$rc1），已恢复原值并重跑 $s"
  else
    finish "$id" failed "${pre}_restore_failed" "$rc1" "执行失败且恢复后重跑 $s 仍不正常，需人工处理（备份见 exec_backup）"
    warn "单 $id 执行失败，恢复后仍不正常：人工检查 jdy2.conf（备份 $BAKDIR）与 $LOGDIR/$id.log"
  fi
}

sync_gw_switch() {   # 网关 .env 的开关跟着 jdy2.conf 走（网关不开 config:cache，下一个请求生效）
  local want have
  want=$1
  [[ -f "$GW_ENV" && ! -L "$GW_ENV" ]] || return 0
  have=$(conf_get "$GW_ENV" OPS_CONFIG_EXECUTOR_ENABLED || true)
  [[ "$have" == "$want" ]] && return 0
  conf_put "$GW_ENV" OPS_CONFIG_EXECUTOR_ENABLED "$want" && log "网关 .env：OPS_CONFIG_EXECUTOR_ENABLED=$want"
}

prune_backups() {
  local n=0 f
  while IFS= read -r f; do
    n=$((n + 1))
    (( n > KEEP_BACKUPS )) && rm -f -- "$BAKDIR/$f"
  done < <(find "$BAKDIR" -maxdepth 1 -type f -name 'jdy2.conf.*' -printf '%T@ %f\n' 2>/dev/null | sort -rn | cut -d' ' -f2-)
  find "$BAKDIR" -maxdepth 1 -type f -name '*.state' -mtime +30 -delete 2>/dev/null || true
}

# ------------------------------------------------------------------ run
do_run() {
  mkdir -p "$RUN_DIR"
  exec 9>>"$LOCK"
  flock -n 9 || exit 75
  [[ -f "$CONF" && ! -L "$CONF" ]] || die "缺 $CONF"
  local sw
  sw=$(conf_get "$CONF" JDY2_OPS_CONFIG_EXECUTOR_ENABLED || true)
  [[ "$sw" == true ]] || sw=false
  sync_gw_switch "$sw" || warn "网关 .env 开关没写进去"
  [[ "$sw" == true ]] || exit 0
  command -v jq >/dev/null || die "缺 jq"
  [[ "$(sql 'SELECT 1')" == 1 ]] || die "连不上库 $DB"
  [[ ! -L "$BAKDIR" && ! -L "$LOGDIR" ]] || die "$BAKDIR / $LOGDIR 不能是软链"
  mkdir -p "$BAKDIR"; chmod 700 "$BAKDIR"

  # 1a. 孤儿 running（持锁时还在 running = 上一轮被杀）
  local id k v rb ru r1 r1u r2 r2u row sf s t
  while IFS=$'\t' read -r id k; do
    [[ "$id" =~ ^[0-9]{1,18}$ ]] || continue
    sf="$BAKDIR/$id.state"
    if [[ -f "$sf" ]]; then
      s=$(state_get "$sf" script || true)
      if in_words "$s" "${SCRIPT_ALLOW[*]}"; then rollback "$id" "$s" "$sf" 1 interrupted
      else finish "$id" failed interrupted_unknown 1 "执行中断，状态文件不完整，需人工核对 jdy2.conf"; fi
    else
      finish "$id" failed interrupted 1 "执行中断（尚未改动 jdy2.conf）"
    fi
  done < <(sql "SELECT id, config_key FROM ops_config_changes WHERE status='running' ORDER BY id")

  # 1b. 过期
  t=$(now_utc)
  sql "UPDATE ops_config_changes SET status='expired', open_key=NULL, exec_result='expired', exec_detail='批准后 $APPROVE_TTL_HOURS 小时内未执行，已作废',
       closed_at='$t', exec_finished_at='$t', updated_at='$t', version=version+1
       WHERE status='approved' AND approved_at < (UTC_TIMESTAMP() - INTERVAL $APPROVE_TTL_HOURS HOUR)" >/dev/null

  # 2. 最早一张已批准的
  row=$(sql "SELECT id, config_key, new_value, requested_by, requested_user, IFNULL(review1_by,0), IFNULL(review1_user,0), IFNULL(review2_by,0), IFNULL(review2_user,0)
             FROM ops_config_changes WHERE status='approved' ORDER BY id LIMIT 1")
  [[ -n "$row" ]] || exit 0
  IFS=$'\t' read -r id k v rb ru r1 r1u r2 r2u <<< "$row"
  [[ "$id" =~ ^[0-9]{1,18}$ ]] || die "库里的单号不合法"
  local n
  for n in "$rb" "$ru" "$r1" "$r1u" "$r2" "$r2u"; do [[ "$n" =~ ^[0-9]{1,18}$ ]] || { close_invalid "$id" bad_reviewer; exit 0; }; done
  if (( r1 == 0 || r2 == 0 || r1 == r2 || r1 == rb || r2 == rb )) \
     || (( r1u > 0 && r2u > 0 && r1u == r2u )) || (( ru > 0 && (r1u == ru || r2u == ru) )); then
    close_invalid "$id" two_person_rule; exit 0
  fi
  check_key_value "$k" "$v" || { close_invalid "$id" "$CK_WHY"; exit 0; }
  s=$CK_SCRIPT

  # 3. 认领
  t=$(now_utc)
  local got
  got=$(sql "UPDATE ops_config_changes SET status='running', exec_claimed_at='$t', exec_result='running', updated_at='$t', version=version+1
             WHERE id=$id AND status='approved'; SELECT ROW_COUNT();")
  [[ "$got" == 1 ]] || { log "单 $id 已被别处改了状态，跳过"; exit 0; }

  local stamp bak os ov
  stamp=$(date -u '+%Y%m%dT%H%M%SZ')
  bak="jdy2.conf.$id.$stamp"
  cp -p -- "$CONF" "$BAKDIR/$bak" && chmod 600 "$BAKDIR/$bak" || { finish "$id" failed backup_failed 1 "备份 jdy2.conf 失败，未改动"; die "单 $id：备份失败"; }
  if ov=$(conf_get "$CONF" "$k"); then
    if [[ -n "$ov" ]]; then os=SET; else os=EMPTY; fi
  else os=MISSING; ov=; fi
  sf="$BAKDIR/$id.state"
  printf 'key=%s\nscript=%s\nold_state=%s\nold_value=%s\nbackup=%s\n' "$k" "$s" "$os" "$ov" "$bak" > "$sf"
  chmod 600 "$sf"
  sql "UPDATE ops_config_changes SET exec_backup='$bak' WHERE id=$id" >/dev/null
  log "单 $id：$k → 新值（脚本 $s；备份 $bak）"

  if ! conf_put_locked "$CONF" "$k" "$v"; then
    restore_key "$sf" || true
    finish "$id" failed write_failed 1 "写 jdy2.conf 失败，已恢复"
    die "单 $id：写 jdy2.conf 失败"
  fi

  # 4. 跑脚本 + 健康
  local rc=0
  run_script "$s" "$id" || rc=$?
  if (( rc == 0 )) && healthy "$s"; then
    finish "$id" succeeded ok 0 "已写入并重跑 $s，健康检查通过"
    log "单 $id 执行成功"
  elif (( rc == 0 )); then
    rollback "$id" "$s" "$sf" 0 unhealthy
  else
    rollback "$id" "$s" "$sf" "$rc" failed
  fi
  prune_backups
}

# ------------------------------------------------------------------ status
do_status() {
  local sw
  sw=$(conf_get "$CONF" JDY2_OPS_CONFIG_EXECUTOR_ENABLED || true)
  log "开关 JDY2_OPS_CONFIG_EXECUTOR_ENABLED=${sw:-（未设置 = false）}；网关 .env=$(conf_get "$GW_ENV" OPS_CONFIG_EXECUTOR_ENABLED || echo 未设置)"
  log "定时任务：$([[ -f /etc/cron.d/jdy2-config-executor ]] && echo 已装 || echo 没装)；首批键：$(for e in "${KEY_ALLOW[@]}"; do printf '%s ' "${e%%|*}"; done)"
  log "各状态单数："
  sql "SELECT status, COUNT(*) FROM ops_config_changes GROUP BY status" | sed 's/^/   /' || warn "读不了 $DB.ops_config_changes（install 建过表吗？）"
  log "最近 10 张（单号 / 键 / 状态 / 结果码 / 完成时间 UTC）："
  sql "SELECT id, config_key, status, IFNULL(exec_result,'-'), IFNULL(exec_finished_at,'-') FROM ops_config_changes ORDER BY id DESC LIMIT 10" | sed 's/^/   /' || true
}

# ------------------------------------------------------------------ install（生产）
do_install() {
  (( ! TEST_MODE )) || die "install 只在生产路径用（测试直接跑 run）"
  # shellcheck source=lib.sh
  source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
  need_code_host   # jdy2-multihost: 只有应用机、任务机放代码；每分钟那条任务只在任务机跑（lib.sh 的 cron_filter）
  ensure_conf_default JDY2_OPS_CONFIG_EXECUTOR_ENABLED false
  local sw
  sw=$(conf_get "$CONF" JDY2_OPS_CONFIG_EXECUTOR_ENABLED || true)
  [[ "$sw" == true || "$sw" == false ]] || die "JDY2_OPS_CONFIG_EXECUTOR_ENABLED 只能是 true 或 false"
  # jdy2-multihost: 执行器只会改它所在那台机器的 jdy2.conf 并重跑那一台的脚本；多机里各台的配置要一起改（cluster.sh），所以多机不许打开
  if [[ "$sw" == true ]] && ! is_single_host; then die "多机布局下不能打开配置执行器（它只改得了一台机器的配置）：JDY2_OPS_CONFIG_EXECUTOR_ENABLED 保持 false，配置变更用 cluster.sh 统一下发"; fi
  command -v jq >/dev/null || die "缺 jq（apt install jq）"
  [[ -f "$REG" ]] || die "缺 $REG（先跑 33-config-status.sh 装登记表）"
  local k n=0
  for e in "${KEY_ALLOW[@]}"; do k=${e%%|*}; [[ -n "$(registry_change "$k")" ]] && n=$((n + 1)); done
  log "登记表里带 change 的首批键：$n / ${#KEY_ALLOW[@]}（不足 5 说明 $REG 是旧版，重跑 33-config-status.sh）"

  local be="$JDY2_BE/backend" mig=database/migrations/2026_12_08_700001_create_ops_config_changes_table.php
  [[ -f "$be/$mig" ]] || die "网关缺 $mig（先 apply-overlay.sh backend）"
  artisan "$be" migrate --path="$mig" --force > "$JDY2_LOG/migrate-config-changes.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-config-changes.log"; die "建表失败"; }
  [[ "$(sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name='ops_config_changes'")" == 1 ]] || die "$DB 里没有 ops_config_changes"
  chown -R "$RUN_USER:$RUN_GROUP" "$be/storage" 2>/dev/null || true
  log "网关表 ops_config_changes：就绪"

  if [[ -f "$GW_ENV" ]]; then
    set_env "$GW_ENV" OPS_CONFIG_EXECUTOR_ENABLED "$sw"
    chmod 640 "$GW_ENV"; chown "root:$RUN_GROUP" "$GW_ENV"
    log "网关 .env：OPS_CONFIG_EXECUTOR_ENABLED=$sw"
  else
    warn "没有 $GW_ENV（先跑 03 / apply-overlay.sh backend）"
  fi

  mkdir -p "$BAKDIR" "$LOGDIR"; chmod 700 "$BAKDIR" "$LOGDIR"
  local self="$JDY2_BIN/37-config-executor.sh" cron=/etc/cron.d/jdy2-config-executor
  [[ -f "$self" ]] || die "缺 $self（sync-src.sh bin 同步脚本后再装）"
  guard_path "$cron"
  cron_filter > "$cron" <<EOF
# jdy2：配置变更单 root 执行器（平台后台 Y5）。由 37-config-executor.sh install 生成，别手改。
# 开关在 jdy2.conf 的 JDY2_OPS_CONFIG_EXECUTOR_ENABLED（缺省 false：每分钟只对齐网关开关，什么都不执行）。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * root $JDY2_BIN/jdy2-cronwrap.sh config-executor -k 75 -- $self run >> $JDY2_LOG/config-executor.log 2>&1
EOF
  chmod 644 "$cron"
  ensure_cron_running || true
  log "定时任务：$cron（每分钟；开关=$sw）"
  echo JDY2_37_DONE
}

case "${1:-}" in
  run) do_run ;;
  status) do_status ;;
  install) do_install ;;
  *) echo "用法：$0 install | run | status" >&2; exit 2 ;;
esac
