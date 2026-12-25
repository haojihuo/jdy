#!/usr/bin/env bash
# 会改公网入口 nginx 文件的脚本（04、10、30、35、40；13 是调用 04）都 source 这个文件：写完入口文件、nginx -t 和重载之前，
# 自动补上「清掉外面带进来的内部请求头」（44-strip-headers.py --write）。补不上就停，不重载。
# 用法一（30、35、40）：strip_snap <目录>（改写之前）→ 改写 → strip_run <目录> → nginx -t、重载 → strip_done。
#   中间任何一步退出，都把目录里的 jdy2-* 放回改写之前的样子：没补清头的文件留在盘上，别人一重载就生效了。
# 用法二（04、10 自己有快照和还原）：只调 strip_run <目录>。
# 多机（正式）的入口还没核对过，先跳过并提醒；核对完再放开。
STRIP_PY=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/44-strip-headers.py
[[ -f "$STRIP_PY" ]] || die "缺 $STRIP_PY（公网入口清头脚本），什么都没改"
STRIP_CHANGED=0; STRIP_SNAP=""; STRIP_DIR=""; STRIP_OLD_TRAP=""

strip_run() {   # <目录>：补齐。补过东西时 STRIP_CHANGED=1，调用方据此决定要不要重载
  local out
  if ! is_single_host; then warn "多机的公网入口还没核对过清头，这次没有补（44-strip-headers.py）"; return 0; fi
  out=$(python3 "$STRIP_PY" --dir "$1" --write 2>&1) || die "公网入口清头没补上，未重载：$out"
  python3 "$STRIP_PY" --dir "$1" --check >/dev/null || die "公网入口清头补完核对不过，未重载"
  if [[ "$out" != "改了：没有要改的" ]]; then STRIP_CHANGED=1; fi
  echo "   公网入口清头：$out"
}

strip_snap() {   # <目录>
  STRIP_DIR=$1; STRIP_SNAP=$(mktemp -d /tmp/jdy2-strip-snap.XXXXXX)
  cp -a "$STRIP_DIR"/jdy2-* "$STRIP_SNAP"/
  STRIP_OLD_TRAP=$(trap -p EXIT)
  trap strip_on_exit EXIT
}

strip_on_exit() {
  local rc=$?
  trap - EXIT
  mkdir -p "$STRIP_SNAP/没通过的"; cp -a "$STRIP_DIR"/jdy2-* "$STRIP_SNAP/没通过的/" 2>/dev/null || true
  rm -f "$STRIP_DIR"/jdy2-*; cp -a "$STRIP_SNAP"/jdy2-* "$STRIP_DIR"/
  warn "没有走完（退出码 $rc）：已把 $STRIP_DIR/jdy2-* 放回改写之前的样子（原样和没通过的都在 $STRIP_SNAP）"
  if [[ -n "$STRIP_OLD_TRAP" ]]; then eval "set -- $STRIP_OLD_TRAP"; eval "$3"; fi   # 形如 trap -- '命令' EXIT：退出途中再设 trap 不会执行，直接跑那条命令
  exit "$rc"
}

strip_done() {   # 重载之后（或确定不用重载时）调用：以后的失败不再放回
  [[ -n "$STRIP_SNAP" ]] || return 0
  trap - EXIT
  if [[ -n "$STRIP_OLD_TRAP" ]]; then eval "$STRIP_OLD_TRAP"; fi
  [[ "$STRIP_SNAP" == /tmp/jdy2-strip-snap.* ]] && rm -rf "$STRIP_SNAP"
  STRIP_SNAP=""
}
