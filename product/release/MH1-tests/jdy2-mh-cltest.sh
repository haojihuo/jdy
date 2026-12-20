#!/usr/bin/env bash
# Offline test of server/cluster.sh (operator side): conf output for 5-host / 3-host / satellite layouts, config validation,
# step list parsing. No ssh is made. Usage: bash jdy2-mh-cltest.sh <repo dir>
set -uo pipefail
REPO="${1:?repo dir}"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAIL=0
# eq <name> <expected> <actual>: compare and count.
eq() { if [[ "$2" == "$3" ]]; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); printf 'FAIL %s\n  want: %q\n  got:  %q\n' "$1" "$2" "$3"; fi; }
# cl <conf body> <args...>: run cluster.sh against a temp cluster.conf, print stdout (stderr dropped), then "rc=N".
cl() { local body="$1"; shift; printf '%s\n' "$body" > "$T/cluster.conf"; (cd "$T" && CLUSTER_CONF="$T/cluster.conf" bash "$REPO/server/cluster.sh" "$@" 2>"$T/err"); echo "rc=$?"; }

BASE=$'CL_EDGE_SSH=root@203.0.113.10\nCL_DOMAIN=cloud.example.com\nCL_TIMEZONE=America/New_York'
C5="$BASE"$'\nCL_EDGE=10.0.0.1\nCL_APPS=10.0.0.2,10.0.0.3\nCL_DB=10.0.0.4\nCL_WORKER=10.0.0.5'
C3="$BASE"$'\nCL_EDGE=10.0.0.1\nCL_APPS=10.0.0.2\nCL_WORKER=10.0.0.2\nCL_DB=10.0.0.3'

out=$(cl "$C5" conf)
eq c5.rc rc=0 "$(tail -1 <<<"$out")"
eq c5.order '10.0.0.4（db） 10.0.0.5（worker） 10.0.0.2（app） 10.0.0.3（app） 10.0.0.1（edge） ' "$(grep '^# ----' <<<"$out" | sed 's/^# ---- //' | tr '\n' ' ')"
eq c5.roles 'JDY2_ROLES=db JDY2_ROLES=worker JDY2_ROLES=app JDY2_ROLES=app JDY2_ROLES=edge ' "$(grep '^JDY2_ROLES=' <<<"$out" | tr '\n' ' ')"
eq c5.one "$(printf '%s\n' '# ---- 10.0.0.2（app）' JDY2_ROLES=app JDY2_BIND_ADDR=10.0.0.2 JDY2_APP_HOSTS=10.0.0.2,10.0.0.3 JDY2_WORKER_HOST=10.0.0.5 JDY2_DB_HOST=10.0.0.4 JDY2_EDGE_HOST=10.0.0.1 JDY2_DOMAIN=cloud.example.com JDY2_PUBLIC_BASE=https://cloud.example.com JDY2_ENV=production JDY2_TIMEZONE=America/New_York JDY2_HS_MENU_INJECT=false rc=0)" "$(cl "$C5" conf 10.0.0.2)"
out=$(cl "$C3" conf)
eq c3.order '10.0.0.3（db） 10.0.0.2（app,worker） 10.0.0.1（edge） ' "$(grep '^# ----' <<<"$out" | sed 's/^# ---- //' | tr '\n' ' ')"
out=$(cl "$C5"$'\nCL_ZHENYIN=10.0.0.9\nCL_ADMIN_CIDRS=198.51.100.7\nCL_BACKUP_REMOTE=cos:bucket/prod\nCL_SHARED_DIR=/data/shared' conf 10.0.0.9)
eq sat.roles JDY2_ROLES=worker "$(grep '^JDY2_ROLES=' <<<"$out")"
eq sat.svc JDY2_SVC_HOST_ZHENYIN=10.0.0.9 "$(grep '^JDY2_SVC_HOST' <<<"$out")"
eq sat.extra 'JDY2_ADMIN_CIDRS=198.51.100.7 JDY2_BACKUP_REMOTE=cos:bucket/prod JDY2_SHARED_DIR=/data/shared ' "$(grep -E '^JDY2_(ADMIN|BACKUP|SHARED)' <<<"$out" | tr '\n' ' ')"

# every generated conf must be accepted by lib.sh's own checks (source the topology block against it)
sed -n '/jdy2-multihost: MH-A/,$p' "$REPO/server/lib.sh" > "$T/topo.sh"
for layout in C5 C3; do
  body=${!layout}
  for ip in $(cl "$body" conf | grep '^JDY2_BIND_ADDR=' | cut -d= -f2); do
    cl "$body" conf "$ip" | grep '^JDY2_' > "$T/jdy2.conf"
    r=$( ( JDY2_CONF="$T/jdy2.conf"; JDY2_ROOT="$T/root"; JDY2_FE=$T/fe; JDY2_BE=$T/be; die() { echo "DIE $*"; exit 9; }; warn() { :; }; log() { :; }
           source "$T/topo.sh"; printf 'ok master=%s code=%s' "$(is_master && echo y || echo n)" "$(code_host && echo y || echo n)" ) 2>&1 )
    case "$layout:$ip" in
      C5:10.0.0.5|C3:10.0.0.2) want='ok master=y code=y' ;;
      C5:10.0.0.2|C5:10.0.0.3) want='ok master=n code=y' ;;
      *) want='ok master=n code=n' ;;
    esac
    eq "lib.$layout.$ip" "$want" "$r"
  done
done

# validation
eq bad.noconf rc=1 "$( (cd "$T" && CLUSTER_CONF="$T/nope" bash "$REPO/server/cluster.sh" conf >/dev/null 2>&1); echo "rc=$?")"
eq bad.tz rc=1 "$(cl "${C5/CL_TIMEZONE=America\/New_York/}" conf | tail -1)"
eq bad.ip rc=1 "$(cl "${C5/CL_DB=10.0.0.4/CL_DB=db.internal}" conf | tail -1)"
eq bad.single rc=1 "$(cl "$BASE"$'\nCL_EDGE=10.0.0.1\nCL_APPS=10.0.0.1\nCL_WORKER=10.0.0.1\nCL_DB=10.0.0.1' conf | tail -1)"
printf 'JDY2_SMS_BAO_USER=abc\nJDY2_SMS_BAO_PASS=secret\n' > "$T/common.conf"
eq bad.secret rc=1 "$(cl "$C5"$'\nCL_COMMON_CONF='"$T/common.conf" conf 10.0.0.2 | tail -1)"
eq bad.secret.noleak 0 "$(grep -c secret "$T/err")"
printf '# c\nJDY2_SMS_BAO_USER=abc\nJDY2_REGISTER_MODE=open\n' > "$T/common.conf"
eq ok.common 'JDY2_SMS_BAO_USER=abc JDY2_REGISTER_MODE=open ' "$(cl "$C5"$'\nCL_COMMON_CONF='"$T/common.conf" conf 10.0.0.2 | grep -E 'SMS|REGISTER' | tr '\n' ' ')"
printf 'JDY2_ROLES=app\n' > "$T/common.conf"
eq bad.topokey rc=1 "$(cl "$C5"$'\nCL_COMMON_CONF='"$T/common.conf" conf 10.0.0.2 | tail -1)"
eq help.rc rc=0 "$(cl "$C5" help | tail -1)"
eq help.last '每类机器跑哪些脚本在 server/cluster.steps。日志在当前目录的 cluster-logs/<时间>/。' "$(cl "$C5" help | tail -2 | head -1)"
eq bad.cmd rc=1 "$(cl "$C5" nosuch | tail -1)"
eq bad.from rc=1 "$(cl "$C5" release --from nosuch | tail -1)"

# step list: every script named in cluster.steps exists; sections present
for s in $(grep -vE '^(#|\[|$)' "$REPO/server/cluster.steps" | tr ' ' '\n' | grep -E '\.sh$' | sort -u); do
  if [[ -f "$REPO/server/$s" ]]; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); echo "FAIL step script missing: $s"; fi
done
eq steps.sections '[db] [code] [sat] [edge] [finish] ' "$(grep -E '^\[' "$REPO/server/cluster.steps" | tr '\n' ' ')"
# scripts in server/NN-*.sh that no section runs (must be an explicit, known list)
used=$(grep -vE '^(#|\[|$)' "$REPO/server/cluster.steps" | tr ' ' '\n' | grep -E '^[0-9].*\.sh$' | sort -u)
unused=$(cd "$REPO/server" && ls [0-9]*.sh | grep -vxF "$used" | tr '\n' ' ')
eq steps.unused '00-os.sh 03b-company-bootstrap.sh 06-account.sh 10-hardsys.sh 28-partner-batch2.sh 39-shared-storage.sh ' "$unused"

printf 'PASS=%s FAIL=%s\n' "$PASS" "$FAIL"
(( FAIL == 0 ))
