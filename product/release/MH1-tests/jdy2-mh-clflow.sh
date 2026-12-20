#!/usr/bin/env bash
# Offline flow test of server/cluster.sh: ssh / git / curl are replaced by fakes that only record what would be run where.
# Checks the order of hosts and steps for init / release / rollback / secrets / static on 5-host, 3-host and satellite layouts,
# and what happens when a step fails. Usage: bash jdy2-mh-clflow.sh <repo dir>
set -uo pipefail
REPO="${1:?repo dir}"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAIL=0
mkdir -p "$T/bin" "$T/work"

cat > "$T/bin/ssh" <<'EOF'
#!/usr/bin/env bash
# fake ssh: record "host<TAB>via<TAB>command", drain stdin, answer the few commands whose output cluster.sh reads
via=direct
while [[ "${1:-}" == -* ]]; do
  case "$1" in -o) [[ "$2" == ProxyCommand=* ]] && via=jump; shift 2 ;; -p|-i|-b) shift 2 ;; *) shift ;; esac
done
host=${1#*@}; shift; cmd="$*"
cat > /dev/null
printf '%s\t%s\t%s\n' "$host" "$via" "$cmd" >> "$FAKE_LOG"
if [[ -n "${FAKE_FAIL:-}" && "$host $cmd" =~ $FAKE_FAIL ]]; then
  # a step can be made to fail only the first N times (FAKE_FAIL_TIMES), to test the retry path
  n=$(cat "$FAKE_LOG.fails" 2>/dev/null || echo 0)
  if [[ -z "${FAKE_FAIL_TIMES:-}" || "$n" -lt "$FAKE_FAIL_TIMES" ]]; then echo $((n+1)) > "$FAKE_LOG.fails"; echo "fake failure"; exit 1; fi
fi
case "$cmd" in
  *"cluster-secrets.sh verify"*)
    case "$host" in
      10.0.0.5|10.0.0.2|10.0.0.3) echo "conf:JDY2_DB_PASS aaa"; echo "env:x:APP_KEY ${FAKE_APPKEY_FP:-bbb}" ;;
    esac
    case "$host" in 10.0.0.3) echo "mark:imported yes" ;; 10.0.0.2) [[ "${FAKE_LAYOUT:-5}" == 5 ]] && echo "mark:imported yes" ;; esac
    [[ "$host" == 10.0.0.3 && -n "${FAKE_VERIFY_BAD:-}" ]] && echo "conf:JDY2_EXTRA zzz"
    ;;
  *"cluster-sync.sh stamp"*) echo "upstream=u1 vueweb/dist=d1 survey-service/h5/dist=d2 mobile-h5/dist=d3 src=r1" ;;
  *"export"*|*"pack "*) echo DATA ;;
  *"src.prev-"*"换回"*|*"mv \"\$p\" src"*) echo "prev-release" ;;
esac
exit 0
EOF
cat > "$T/bin/git" <<'EOF'
#!/usr/bin/env bash
# fake git: only what cluster.sh calls
[[ "$1" == -C ]] && shift 2
case "$1" in
  rev-parse) echo abc123def456 ;;
  status) ;;
  archive) shift; printf 'local\tgit\tarchive %s\n' "$*" >> "$FAKE_LOG"; echo TAR ;;
esac
EOF
cat > "$T/bin/curl" <<'EOF'
#!/usr/bin/env bash
printf '%s' "${FAKE_CURL:-200}"
EOF
chmod +x "$T/bin"/*

BASE=$'CL_EDGE_SSH=root@203.0.113.10\nCL_DOMAIN=cloud.example.com\nCL_TIMEZONE=America/New_York\nCL_SSH_STRICT=yes'
C5="$BASE"$'\nCL_EDGE=10.0.0.1\nCL_APPS=10.0.0.2,10.0.0.3\nCL_DB=10.0.0.4\nCL_WORKER=10.0.0.5'
C3="$BASE"$'\nCL_EDGE=10.0.0.1\nCL_APPS=10.0.0.2\nCL_WORKER=10.0.0.2\nCL_DB=10.0.0.3'
CS="$C5"$'\nCL_ZHENYIN=10.0.0.9'

# cl <conf body> <args...>: run cluster.sh with the fakes; leaves the call log in $T/log and stderr in $T/err; prints rc=N
cl() {
  local body="$1"; shift
  printf '%s\n' "$body" > "$T/work/cluster.conf"; : > "$T/log"; rm -f "$T/log.fails"
  ( cd "$T/work" && PATH="$T/bin:$PATH" FAKE_LOG="$T/log" bash "$REPO/server/cluster.sh" "$@" > "$T/out" 2> "$T/err" ); echo "rc=$?"
}
# flow: the call log reduced to "host:what" tokens, one per line (script name of a step, or a short tag for the other calls)
flow() {
  awk -F'\t' '{
    h=$1; c=$3; t="";
    if (h=="local") t="archive[" substr(c, index(c,"abc123def456")+13) "]";
    else if (c ~ /src\.new/) t=(c ~ /sync-src\.sh bin/ ? "put-src+bin" : "put-src+ALL");
    else if (c ~ /jdy2conf/) t="conf";
    else if (c ~ /sync-src\.sh bin/) t="rollback-src+bin";
    else if (c ~ /src\/server\/sync-src\.sh$/) t="sync-code";
    else if (c ~ /cluster-secrets\.sh/) { t=c; sub(/^.*cluster-secrets\.sh /,"secrets:",t); if (c ~ /ENV_REPLACE=1/) t=t "(replace)" }
    else if (c ~ /cluster-sync\.sh/) { t=c; sub(/^.*cluster-sync\.sh /,"sync:",t) }
    else if (c ~ /gitee-credentials/) t="has-gitee-cred";
    else if (c ~ /health\.sh/) t="health";
    else if (c ~ /^cd \/opt\/jdy2\/bin && env/) { t=c; sub(/^cd \/opt\/jdy2\/bin && env ?/,"",t); sub(/bash \.\//,"",t) }
    else t="?" c;
    gsub(/ +$/,"",t); print h ":" t
  }' "$T/log"
}
eq() { if [[ "$2" == "$3" ]]; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); printf 'FAIL %s\n  want: %s\n  got:  %s\n' "$1" "$2" "$3"; fi; }
# has <name> <token>: the flow contains this exact line
has() { if flow | grep -qxF -- "$2"; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); echo "FAIL $1: no line [$2]"; fi; }
hasnt() { if flow | grep -qxF -- "$2"; then FAIL=$((FAIL+1)); echo "FAIL $1: unexpected line [$2]"; else PASS=$((PASS+1)); fi; }
# before <name> <token a> <token b>: first a comes before first b
before() {
  local a b; a=$(flow | grep -nxF -- "$2" | head -1 | cut -d: -f1); b=$(flow | grep -nxF -- "$3" | head -1 | cut -d: -f1)
  if [[ -n "$a" && -n "$b" && "$a" -lt "$b" ]]; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); echo "FAIL $1: [$2]@${a:-none} should come before [$3]@${b:-none}"; fi
}
# hosts_in_order: hosts in order of first appearance among lines matching a pattern
order() { flow | grep -E -- "$1" | cut -d: -f1 | awk '!s[$0]++' | tr '\n' ' '; }

# scenarios live in a second file
source "$(dirname "${BASH_SOURCE[0]}")/jdy2-mh-clflow-cases.sh"
printf 'PASS=%s FAIL=%s\n' "$PASS" "$FAIL"
(( FAIL == 0 ))
