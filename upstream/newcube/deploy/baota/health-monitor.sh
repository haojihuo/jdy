#!/usr/bin/env bash
#
# 宝塔 / 原生 LNMP 环境：对标 Kubernetes 存活探测 + 失败重启的简易自愈。
# 由宝塔「计划任务」每隔 N 分钟执行；无需在集群内运行 kubectl。
#
set -u

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${NEWCUBE_HEALTH_ENV:-$SCRIPT_DIR/health-monitor.env}"

if [[ -f "$ENV_FILE" ]]; then
  set -a
  # shellcheck disable=SC1090
  source "$ENV_FILE"
  set +a
fi

FAILURE_THRESHOLD="${FAILURE_THRESHOLD:-3}"
COOLDOWN_SEC="${COOLDOWN_SEC:-120}"
CURL_TIMEOUT="${CURL_TIMEOUT:-5}"
LOG_FILE="${LOG_FILE:-/var/log/newcube-health-monitor.log}"
STATE_DIR="${STATE_DIR:-/var/lib/newcube-health}"
DEFAULT_RESTART_CMD="${DEFAULT_RESTART_CMD:-}"

log() {
  local line="[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] $*"
  mkdir -p "$(dirname "$LOG_FILE")" 2>/dev/null || true
  echo "$line" >>"$LOG_FILE" 2>/dev/null || echo "$line"
}

load_urls() {
  local urls=()
  if [[ -n "${TARGETS_FILE:-}" && -f "$TARGETS_FILE" ]]; then
    while IFS= read -r line || [[ -n "$line" ]]; do
      [[ -z "$line" || "$line" =~ ^[[:space:]]*# ]] && continue
      line="${line#$'\r'}"
      urls+=("$line")
    done <"$TARGETS_FILE"
  fi
  if [[ ${#urls[@]} -eq 0 && -n "${TARGET_URLS:-}" ]]; then
    read -r -a urls <<<"$TARGET_URLS"
  fi
  if [[ ${#urls[@]} -eq 0 ]]; then
    log "WARN no targets: set TARGET_URLS or TARGETS_FILE in $ENV_FILE"
    return 1
  fi
  printf '%s\n' "${urls[@]}"
  return 0
}

url_state_path() {
  printf '%s/fail_%s' "$STATE_DIR" "$(echo -n "$1" | sha256sum | cut -c1-16)"
}

read_int_file() {
  local f="$1"
  [[ -f "$f" ]] && cat "$f" || echo "0"
}

write_int_file() {
  mkdir -p "$STATE_DIR"
  echo "$2" >"$1"
}

need_restart_allowed() {
  local last
  last="$(read_int_file "$STATE_DIR/last_restart_ts")"
  local now
  now="$(date +%s)"
  if [[ "$last" != "0" && $((now - last)) -lt $COOLDOWN_SEC ]]; then
    return 1
  fi
  return 0
}

mark_restarted() {
  mkdir -p "$STATE_DIR"
  date +%s >"$STATE_DIR/last_restart_ts"
}

reset_all_failures() {
  local url list
  list="$(load_urls)" || return 0
  while IFS= read -r url; do
    [[ -z "$url" ]] && continue
    write_int_file "$(url_state_path "$url")" 0
  done <<<"$list"
}

check_one() {
  local url="$1"
  local st path n
  path="$(url_state_path "$url")"
  n="$(read_int_file "$path")"

  if curl -fsS --max-time "$CURL_TIMEOUT" "$url" >/dev/null 2>&1; then
    if [[ "$n" != "0" ]]; then
      write_int_file "$path" 0
      log "OK $url (counter reset)"
    fi
    return 0
  fi

  n=$((n + 1))
  write_int_file "$path" "$n"
  log "FAIL $url consecutive=$n (threshold=$FAILURE_THRESHOLD)"
  if [[ "$n" -ge "$FAILURE_THRESHOLD" ]]; then
    return 1
  fi
  return 0
}

run_self_heal() {
  if [[ -z "$DEFAULT_RESTART_CMD" ]]; then
    log "ERROR would restart but DEFAULT_RESTART_CMD is empty; set it in $ENV_FILE"
    return 1
  fi
  log "SELF-HEAL executing: $DEFAULT_RESTART_CMD"
  bash -c "$DEFAULT_RESTART_CMD"
  local ec=$?
  if [[ "$ec" -ne 0 ]]; then
    log "ERROR restart command exit=$ec"
  else
    log "SELF-HEAL finished exit=0"
  fi
  mark_restarted
  reset_all_failures
  return "$ec"
}

main() {
  mkdir -p "$STATE_DIR" 2>/dev/null || true

  local any_trigger=0
  local url list
  list="$(load_urls)" || exit 0

  while IFS= read -r url; do
    [[ -z "$url" ]] && continue
    if ! check_one "$url"; then
      any_trigger=1
    fi
  done <<<"$list"

  if [[ "$any_trigger" -eq 0 ]]; then
    exit 0
  fi

  if ! need_restart_allowed; then
    log "SKIP self-heal: cooldown (${COOLDOWN_SEC}s) after last restart"
    exit 0
  fi

  run_self_heal
}

main "$@"
