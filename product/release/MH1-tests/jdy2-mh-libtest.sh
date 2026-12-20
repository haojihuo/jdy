#!/usr/bin/env bash
# Stage A static test for the topology layer in server/lib.sh (runs in Git Bash, touches nothing outside a temp dir).
# Usage: bash jdy2-mh-libtest.sh <path to server dir>
set -uo pipefail
SRV="${1:?server dir}"
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
sed -n '/jdy2-multihost: MH-A/,$p' "$SRV/lib.sh" > "$T/topo.sh"
[[ -s "$T/topo.sh" ]] || { echo "FAIL: topology block not found"; exit 1; }
PASS=0; FAIL=0

# run <conf body> <bash snippet>: source the topology block against a fake jdy2.conf in a subshell, print the snippet's output.
run() {
  printf '%s\n' "$1" > "$T/jdy2.conf"
  (
    JDY2_CONF="$T/jdy2.conf"; JDY2_ROOT="$T/root"; JDY2_FE="$T/root/vueweb"; JDY2_BE="$T/root/newcube"; log() { :; }
    die() { printf 'DIE: %s\n' "$*"; exit 9; }
    warn() { printf 'WARN: %s\n' "$*" >&2; }
    mysql_root() { printf 'SQL<<\n'; cat; printf '>>\n'; }
    # shellcheck disable=SC1090
    source "$T/topo.sh"
    eval "$2"
  ) 2>/dev/null
}

# eq <name> <expected> <actual>: compare and count.
eq() {
  if [[ "$2" == "$3" ]]; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); printf 'FAIL %s\n  want: %q\n  got:  %q\n' "$1" "$2" "$3"; fi
}

ALL="gateway users company forms workflow rules print datafactory ai weboffice survey bridge ops billing market installer partner log custops oss docgen page crontab qrstudio mqtt hardsys zhenyin site"

# ---- 1. single host (no topology keys) ----
C=""
eq single.db_host 127.0.0.1 "$(run "$C" db_host)"
eq single.mongo 127.0.0.1 "$(run "$C" mongo_host)"
eq single.pg 127.0.0.1 "$(run "$C" pg_host)"
eq single.redis 127.0.0.1 "$(run "$C" redis_host)"
eq single.svc_url http://127.0.0.1:9206 "$(run "$C" 'svc_url users 9206')"
for n in $ALL; do eq "single.svc_host.$n" 127.0.0.1 "$(run "$C" "svc_host $n")"; done
eq single.listen '    listen 127.0.0.1:9213;' "$(run "$C" 'jdy2_listen 9213')"
eq single.extra '' "$(run "$C" db_extra_hosts)"
eq single.acct $'localhost\n127.0.0.1' "$(run "$C" db_account_hosts)"
eq single.grant '' "$(run "$C" "db_grant_extra_hosts u p 'GRANT X TO u@@HOST@'")"
eq single.is_single yes "$(run "$C" 'is_single_host && echo yes')"
eq single.extra_addr '' "$(run "$C" jdy2_extra_addr)"
eq single.unknown 'rc=1' "$(run "$C" 'svc_host nosuch; echo rc=$?')"
# heredoc placement: the listen line inside a heredoc must render exactly like the old literal line
eq single.heredoc $'server {\n    listen 127.0.0.1:9213;\n    server_name _;' "$(run "$C" 'port=9213; cat <<EOF
server {
$(jdy2_listen "$port")
    server_name _;
EOF')"

# ---- 2. three hosts: edge 10.0.0.1 / app+worker 10.0.0.2 / db 10.0.0.3 ----
C=$'JDY2_ROLES=app,worker\nJDY2_BIND_ADDR=10.0.0.2\nJDY2_APP_HOSTS=10.0.0.2\nJDY2_WORKER_HOST=10.0.0.2\nJDY2_DB_HOST=10.0.0.3\nJDY2_EDGE_HOST=10.0.0.1'
eq h3.app.db 10.0.0.3 "$(run "$C" db_host)"
eq h3.app.mongo 10.0.0.3 "$(run "$C" mongo_host)"
for n in $ALL; do eq "h3.app.svc_host.$n" 127.0.0.1 "$(run "$C" "svc_host $n")"; done
eq h3.app.listen $'    listen 127.0.0.1:9213;\n    listen 10.0.0.2:9213;' "$(run "$C" 'jdy2_listen 9213')"
eq h3.app.extra 10.0.0.2 "$(run "$C" db_extra_hosts)"
eq h3.app.grant $'SQL<<\nCREATE USER IF NOT EXISTS \'u\'@\'10.0.0.2\' IDENTIFIED BY \'p\';\nALTER USER \'u\'@\'10.0.0.2\' IDENTIFIED BY \'p\';\nGRANT X TO \'u\'@\'10.0.0.2\';\n\n>>' "$(run "$C" "db_grant_extra_hosts u p \"GRANT X TO 'u'@'@HOST@'\"")"
eq h3.app.grant_nopass $'SQL<<\nGRANT X TO \'u\'@\'10.0.0.2\';\n\n>>' "$(run "$C" "db_grant_extra_hosts u '' \"GRANT X TO 'u'@'@HOST@'\"")"
C=$'JDY2_ROLES=edge\nJDY2_BIND_ADDR=10.0.0.1\nJDY2_APP_HOSTS=10.0.0.2'
eq h3.edge.gateway 10.0.0.2 "$(run "$C" 'svc_host gateway')"
eq h3.edge.oss 10.0.0.2 "$(run "$C" 'svc_host oss')"
eq h3.edge.single no "$(run "$C" 'is_single_host || echo no')"
C=$'JDY2_ROLES=db\nJDY2_BIND_ADDR=10.0.0.3\nJDY2_APP_HOSTS=10.0.0.2\nJDY2_WORKER_HOST=10.0.0.2'
eq h3.db.db_host 127.0.0.1 "$(run "$C" db_host)"
eq h3.db.extra $'10.0.0.2\n10.0.0.3' "$(run "$C" db_extra_hosts)"

# ---- 3. five hosts: edge .1 / app .2 + .5 / db .3 / worker .4 ----
B=$'JDY2_APP_HOSTS=10.0.0.2,10.0.0.5\nJDY2_WORKER_HOST=10.0.0.4\nJDY2_DB_HOST=10.0.0.3\nJDY2_EDGE_HOST=10.0.0.1'
C=$'JDY2_ROLES=app\nJDY2_BIND_ADDR=10.0.0.2\n'"$B"
eq h5.app1.gateway 127.0.0.1 "$(run "$C" 'svc_host gateway')"
eq h5.app1.oss 127.0.0.1 "$(run "$C" 'svc_host oss')"
eq h5.app1.crontab 10.0.0.4 "$(run "$C" 'svc_host crontab')"
eq h5.app1.url http://10.0.0.4:9223 "$(run "$C" 'svc_url docgen 9223')"
eq h5.app1.extra $'10.0.0.2\n10.0.0.5\n10.0.0.4' "$(run "$C" db_extra_hosts)"
eq h5.app1.acct $'localhost\n127.0.0.1\n10.0.0.2\n10.0.0.5\n10.0.0.4' "$(run "$C" db_account_hosts)"
C=$'JDY2_ROLES=app\nJDY2_BIND_ADDR=10.0.0.5\n'"$B"
eq h5.app2.gateway 127.0.0.1 "$(run "$C" 'svc_host gateway')"
eq h5.app2.oss 10.0.0.2 "$(run "$C" 'svc_host oss')"
eq h5.app2.db 10.0.0.3 "$(run "$C" db_host)"
C=$'JDY2_ROLES=worker\nJDY2_BIND_ADDR=10.0.0.4\n'"$B"
eq h5.worker.gateway 10.0.0.2 "$(run "$C" 'svc_host gateway')"
eq h5.worker.docgen 127.0.0.1 "$(run "$C" 'svc_host docgen')"
eq h5.worker.oss 10.0.0.2 "$(run "$C" 'svc_host oss')"
eq h5.worker.listen $'    listen 127.0.0.1:9223;\n    listen 10.0.0.4:9223;' "$(run "$C" 'jdy2_listen 9223')"
C=$'JDY2_ROLES=worker\nJDY2_BIND_ADDR=10.0.0.4\nJDY2_APP_VIP=10.0.0.100\nJDY2_SVC_HOST_ZHENYIN=10.0.0.9\nJDY2_PG_HOST=10.0.0.8\n'"$B"
eq h5.worker.vip 10.0.0.100 "$(run "$C" 'svc_host users')"
eq h5.worker.zhenyin 10.0.0.9 "$(run "$C" 'svc_host zhenyin')"
eq h5.worker.pg 10.0.0.8 "$(run "$C" pg_host)"
eq h5.worker.mongo 10.0.0.3 "$(run "$C" mongo_host)"
C=$'JDY2_ROLES=db\nJDY2_BIND_ADDR=10.0.0.3\nJDY2_DB_CLIENT_HOSTS=10.0.0.%\n'"$B"
eq h5.db.clients '10.0.0.%' "$(run "$C" db_extra_hosts)"
C=$'JDY2_ROLES=edge\nJDY2_BIND_ADDR=10.0.0.1\n'"$B"
eq h5.edge.gateway 10.0.0.2 "$(run "$C" 'svc_host gateway')"
eq h5.edge.crontab 10.0.0.4 "$(run "$C" 'svc_host crontab')"

# ---- 4. invalid configs must die at source time ----
isdie() { [[ "$(run "$2" 'echo alive')" == DIE:* ]] && PASS=$((PASS+1)) || { FAIL=$((FAIL+1)); echo "FAIL $1 (did not die)"; }; }
isdie bad.role 'JDY2_ROLES=app,foo'
isdie bad.nobind $'JDY2_ROLES=app,worker\nJDY2_DB_HOST=10.0.0.3'
isdie bad.bind0 'JDY2_BIND_ADDR=0.0.0.0'
isdie bad.nodb $'JDY2_ROLES=app,worker\nJDY2_BIND_ADDR=10.0.0.2'
isdie bad.noworker $'JDY2_ROLES=app\nJDY2_BIND_ADDR=10.0.0.2\nJDY2_DB_HOST=10.0.0.3'
isdie bad.noapp $'JDY2_ROLES=edge\nJDY2_BIND_ADDR=10.0.0.1'
isdie bad.host 'JDY2_DB_HOST=db.internal'
isdie bad.clients 'JDY2_DB_CLIENT_HOSTS=abc'
eq ok.alive alive "$(run 'JDY2_ROLES=edge,app,db,worker' 'echo alive')"

# ---- 5. bash -n on every script; every svc_host / svc_url name must be registered ----
for f in "$SRV"/*.sh; do
  if bash -n "$f" 2>"$T/err"; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); echo "FAIL bash -n $(basename "$f"): $(head -3 "$T/err")"; fi
done
names=$(grep -ohE 'svc_(host|url) "?[a-z0-9-]+' "$SRV"/*.sh | awk '{print $2}' | tr -d '"' | sort -u)
for n in $names; do
  [[ "$n" == name ]] && continue
  if [[ " $ALL " == *" $n "* ]]; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); echo "FAIL unknown service name used in scripts: $n"; fi
done
echo "names used: $(echo $names)"
echo "scripts: $(ls "$SRV"/*.sh | wc -l)"
echo "PASS=$PASS FAIL=$FAIL"
[[ "$FAIL" == 0 ]]
