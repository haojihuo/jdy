# XH 内部口令检查。guard-log.sh status（只读） | apply（写「只记录」档并记下开始日期）。R18 不切拦截：jdy2.conf 里写了拦截就停，由人处理
source "$(dirname "$0")/common.sh"; export JDY2_BIN=$J/bin
m=$(grep -E '^JDY2_INTERNAL_GUARD_MODES?=' $J/jdy2.conf | cut -d= -f2- || true); [[ $m != *enforce* ]] || { echo "$ME jdy2.conf 里有服务写了拦截，R18 只能是只记录，停"; exit 1; }
case "${1:-}" in status) ;; apply) bash $J/bin/41-internal-guard.sh apply > "$B/guard.log" 2>&1 || { tail -5 "$B/guard.log"; exit 1; };; *) exit 2;; esac
o=$(bash $J/bin/41-internal-guard.sh status 2>&1) || { echo "$o" | tail -5; exit 1; }; echo "== $ME"; echo "$o"
if grep -qE '没接上|不正常|enforce|拦截' <<< "$o"; then echo "  不对：$ME 有服务没接好或在拦截档"; exit 1; fi
