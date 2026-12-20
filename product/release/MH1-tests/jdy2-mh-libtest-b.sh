#!/usr/bin/env bash
# Stage B static test for the role helpers in server/lib.sh (runs in Git Bash, touches nothing outside a temp dir).
# Usage: bash jdy2-mh-libtest-b.sh <path to server dir>
set -uo pipefail
SRV="${1:?server dir}"
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
sed -n '/jdy2-multihost: MH-A/,$p' "$SRV/lib.sh" > "$T/topo.sh"
[[ -s "$T/topo.sh" ]] || { echo "FAIL: topology block not found"; exit 1; }
PASS=0; FAIL=0
mkdir -p "$T/root"

# run <conf body> <bash snippet>: source the topology block against a fake jdy2.conf in a subshell, print the snippet's output.
run() {
  printf '%s\n' "$1" > "$T/jdy2.conf"
  (
    JDY2_CONF="$T/jdy2.conf"; JDY2_ROOT="$T/root"; JDY2_FE="$T/root/vueweb"; JDY2_BE="$T/root/newcube"
    die() { printf 'DIE'; exit 9; }
    warn() { :; }
    log() { :; }
    mysql_root() { cat >/dev/null; }
    mkt_env() { printf '%s=%s\n' "$2" "$3"; }
    # shellcheck disable=SC1090
    source "$T/topo.sh"
    eval "$2"
  ) 2>/dev/null
}

# eq <name> <expected> <actual>: compare and count.
eq() {
  if [[ "$2" == "$3" ]]; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); printf 'FAIL %s\n  want: %q\n  got:  %q\n' "$1" "$2" "$3"; fi
}

# yn <snippet>: wrap a predicate so it prints y / n.
yn() { printf 'if %s; then echo y; else echo n; fi' "$1"; }

CRON=$'SHELL=/bin/bash\n# c\n* * * * * root /opt/jdy2/bin/jdy2-cronwrap.sh log-flush -- x\n*/5 * * * * root /opt/jdy2/bin/jdy2-cronwrap.sh billing-settle -- x\n* * * * * root /opt/jdy2/bin/jdy2-cronwrap.sh ai-log-flush -- x\n* * * * * root /opt/jdy2/bin/jdy2-cronwrap.sh billing-flush -- x\n*/5 * * * * root /opt/jdy2/bin/jdy2-cronwrap.sh ops-schedule -- x\n30 2 * * * root /opt/jdy2/bin/jdy2-cronwrap.sh backup -- x\n* * * * * nginx /opt/jdy2/bin/ai-worker.sh >/dev/null'
# kept <conf>: names of the cron jobs that survive cron_filter, space separated
kept() { run "$1" "printf '%s\n' \"\$CRON_IN\" | cron_filter | grep -E '^[*0-9]' | sed -E 's/.*cronwrap\.sh ([a-z-]+).*/\1/; s/.*\/([a-z-]+)\.sh.*/\1/' | tr '\n' ' '"; }
export CRON_IN="$CRON"

TOPO5=$'JDY2_APP_HOSTS=10.0.0.2,10.0.0.3\nJDY2_WORKER_HOST=10.0.0.5\nJDY2_DB_HOST=10.0.0.4\nJDY2_EDGE_HOST=10.0.0.1'
ALLJOBS='log-flush billing-settle ai-log-flush billing-flush ops-schedule backup ai-worker '

# ---- single host ----
C=""
eq s.code_host y "$(run "$C" "$(yn code_host)")"
eq s.master y "$(run "$C" "$(yn is_master)")"
eq s.sat n "$(run "$C" "$(yn is_satellite)")"
eq s.cache n "$(run "$C" "$(yn cache_shared)")"
eq s.skip_build n "$(run "$C" "$(yn 'skip_build_here x')")"
eq s.need_secrets ok "$(run "$C" 'need_secrets; echo ok')"
eq s.cron_identity "$CRON" "$(run "$C" 'printf "%s\n" "$CRON_IN" | cron_filter')"
eq s.cache_env '' "$(run "$C" 'JDY2_REDIS_PASS=x; cache_env f gateway')"
eq s.trusted '' "$(run "$C" mh_trusted_proxy)"
eq s.hardsys y "$(run "$C" "$(yn 'svc_here hardsys')")"
eq s.inner_port 443 "$(run "$C" 'echo $JDY2_INNER_PORT')"

# ---- five hosts: app A 10.0.0.2 ----
C=$'JDY2_ROLES=app\nJDY2_BIND_ADDR=10.0.0.2\n'"$TOPO5"
eq a.code_host y "$(run "$C" "$(yn code_host)")"
eq a.master n "$(run "$C" "$(yn is_master)")"
eq a.primary y "$(run "$C" "$(yn is_primary_app)")"
eq a.cache y "$(run "$C" "$(yn cache_shared)")"
eq a.ai 10.0.0.5 "$(run "$C" 'svc_host ai')"
eq a.oss 127.0.0.1 "$(run "$C" 'svc_host oss')"
eq a.gateway 127.0.0.1 "$(run "$C" 'svc_host gateway')"
eq a.docgen 10.0.0.5 "$(run "$C" 'svc_host docgen')"
eq a.zhenyin 10.0.0.5 "$(run "$C" 'svc_host zhenyin')"
eq a.hardsys n "$(run "$C" "$(yn 'svc_here hardsys')")"
eq a.redis 10.0.0.4 "$(run "$C" redis_host)"
eq a.cron 'log-flush billing-flush ops-schedule backup ' "$(kept "$C")"
eq a.trusted 10.0.0.1 "$(run "$C" mh_trusted_proxy)"
eq a.need_secrets DIE "$(run "$C" 'need_secrets; echo ok')"
eq a.need_secrets_marked ok "$(run "$C" 'touch "$JDY2_SECRETS_MARK"; need_secrets; echo ok; rm -f "$JDY2_SECRETS_MARK"')"
eq a.skip_build y "$(run "$C" "$(yn 'skip_build_here x')")"
eq a.cache_env $'CACHE_STORE=redis\nREDIS_CLIENT=phpredis\nREDIS_HOST=10.0.0.4\nREDIS_PORT=6379\nREDIS_PASSWORD=pw\nREDIS_PREFIX=jdy2_gateway_\nCACHE_PREFIX=jdy2_gateway_cache_\nSCHEDULE_CACHE_DRIVER=file' "$(run "$C" 'JDY2_REDIS_PASS=pw; cache_env f gateway')"
eq a.cache_env_nopass DIE "$(run "$C" 'cache_env f gateway')"
eq a.listen $'    listen 127.0.0.1:9206;\n    listen 10.0.0.2:9206;' "$(run "$C" 'jdy2_listen 9206')"
eq a.app_hosts $'10.0.0.2\n10.0.0.3' "$(run "$C" app_hosts)"
# ---- app B 10.0.0.3 ----
C=$'JDY2_ROLES=app\nJDY2_BIND_ADDR=10.0.0.3\n'"$TOPO5"
eq b.primary n "$(run "$C" "$(yn is_primary_app)")"
eq b.oss 10.0.0.2 "$(run "$C" 'svc_host oss')"
eq b.users 127.0.0.1 "$(run "$C" 'svc_host users')"
eq b.cron 'log-flush billing-flush ops-schedule backup ' "$(kept "$C")"
C2="$C"$'\nJDY2_SHARED_DIR=/data/jdy2-shared'
eq b.shared.ai 127.0.0.1 "$(run "$C2" 'svc_host ai')"
eq b.shared.cron 'log-flush ai-log-flush billing-flush ops-schedule backup ' "$(kept "$C2")"
eq b.shared.bad DIE "$(run "$C"$'\nJDY2_SHARED_DIR=relative/x' 'echo ok')"
# ---- worker 10.0.0.5 ----
C=$'JDY2_ROLES=worker\nJDY2_BIND_ADDR=10.0.0.5\n'"$TOPO5"
eq w.code_host y "$(run "$C" "$(yn code_host)")"
eq w.master y "$(run "$C" "$(yn is_master)")"
eq w.sat n "$(run "$C" "$(yn is_satellite)")"
eq w.ai 127.0.0.1 "$(run "$C" 'svc_host ai')"
eq w.gateway 10.0.0.2 "$(run "$C" 'svc_host gateway')"
eq w.oss 10.0.0.2 "$(run "$C" 'svc_host oss')"
eq w.cron "$ALLJOBS" "$(kept "$C")"
eq w.trusted 10.0.0.1,10.0.0.2,10.0.0.3 "$(run "$C" mh_trusted_proxy)"
eq w.need_secrets ok "$(run "$C" 'need_secrets; echo ok')"
eq w.skip_build n "$(run "$C" "$(yn 'skip_build_here x')")"
eq w.cache y "$(run "$C" "$(yn cache_shared)")"
# ---- db 10.0.0.4 ----
C=$'JDY2_ROLES=db\nJDY2_BIND_ADDR=10.0.0.4\n'"$TOPO5"
eq d.code_host n "$(run "$C" "$(yn code_host)")"
eq d.cron 'ops-schedule backup ' "$(kept "$C")"
eq d.extra $'10.0.0.2\n10.0.0.3\n10.0.0.5\n10.0.0.4' "$(run "$C" db_extra_hosts)"
eq d.db_host 127.0.0.1 "$(run "$C" db_host)"
# ---- edge 10.0.0.1 ----
C=$'JDY2_ROLES=edge\nJDY2_BIND_ADDR=10.0.0.1\n'"$TOPO5"
eq e.code_host n "$(run "$C" "$(yn code_host)")"
eq e.cron 'ops-schedule backup ' "$(kept "$C")"
eq e.trusted '' "$(run "$C" mh_trusted_proxy)"
eq e.gateway 10.0.0.2 "$(run "$C" 'svc_host gateway')"
# ---- three hosts: app+worker 10.0.0.2 ----
C=$'JDY2_ROLES=app,worker\nJDY2_BIND_ADDR=10.0.0.2\nJDY2_APP_HOSTS=10.0.0.2\nJDY2_WORKER_HOST=10.0.0.2\nJDY2_DB_HOST=10.0.0.3\nJDY2_EDGE_HOST=10.0.0.1'
eq t.master y "$(run "$C" "$(yn is_master)")"
eq t.cache n "$(run "$C" "$(yn cache_shared)")"
eq t.cron "$ALLJOBS" "$(kept "$C")"
eq t.cache_env '' "$(run "$C" 'cache_env f gateway')"
eq t.trusted 10.0.0.1 "$(run "$C" mh_trusted_proxy)"
eq t.hardsys n "$(run "$C" "$(yn 'svc_here hardsys')")"
eq t.skip_build n "$(run "$C" "$(yn 'skip_build_here x')")"
# ---- consistency checks ----
eq x.app_not_listed DIE "$(run $'JDY2_ROLES=app\nJDY2_BIND_ADDR=10.0.0.9\n'"$TOPO5" 'echo ok')"
eq x.worker_not_host DIE "$(run $'JDY2_ROLES=worker\nJDY2_BIND_ADDR=10.0.0.9\n'"$TOPO5" 'echo ok')"
C=$'JDY2_ROLES=worker\nJDY2_BIND_ADDR=10.0.0.9\nJDY2_SVC_HOST_ZHENYIN=10.0.0.9\n'"$TOPO5"
eq sat.ok ok "$(run "$C" 'echo ok')"
eq sat.is y "$(run "$C" "$(yn is_satellite)")"
eq sat.code n "$(run "$C" "$(yn code_host)")"
eq sat.zy y "$(run "$C" "$(yn 'svc_here zhenyin')")"
eq sat.cron 'ops-schedule backup ' "$(kept "$C")"
eq sat.need_secrets ok "$(run "$C" 'need_secrets; echo ok')"
C=$'JDY2_ROLES=app\nJDY2_BIND_ADDR=10.0.0.2\nJDY2_SVC_HOST_ZHENYIN=10.0.0.9\n'"$TOPO5"
eq sat.from_app 10.0.0.9 "$(run "$C" 'svc_host zhenyin')"
eq x.inner_port_bad DIE "$(run $'JDY2_INNER_PORT=abc' 'echo ok')"

printf 'PASS=%s FAIL=%s\n' "$PASS" "$FAIL"
(( FAIL == 0 ))
