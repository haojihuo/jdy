#!/usr/bin/env bash
# 多机：把「全集群只做一次」的产物从任务机带到别的机器（不含任何密钥；密钥走 cluster-secrets.sh）。幂等。
#   cluster-sync.sh pack upstream     任务机上：上游后端代码（/opt/jdy2/newcube，已叠好 overlay 的那棵树）打成 tar.gz 写到标准输出
#   cluster-sync.sh unpack upstream   别的应用机上：从标准输入读，镜像到本机的 /opt/jdy2/newcube
#   cluster-sync.sh pack static       任务机上：三份前端产物（lib.sh 的 JDY2_STATIC_DIRS）打成 tar.gz 写到标准输出
#   cluster-sync.sh unpack static     别的应用机、入口机上：从标准输入读，整目录换上
#   cluster-sync.sh stamp             输出本机这两样东西的版本记号（各机互相比，cluster.sh health 用）
# 用法（cluster.sh 替你做）：
#   ssh 任务机 /opt/jdy2/bin/cluster-sync.sh pack upstream | ssh 应用机 /opt/jdy2/bin/cluster-sync.sh unpack upstream
#   ssh 任务机 /opt/jdy2/bin/cluster-sync.sh pack static   | ssh 入口机 /opt/jdy2/bin/cluster-sync.sh unpack static
#
# 为什么不让每台各取各的：
#   · 上游代码 02-clone.sh 取的是分支最新的提交，各机各取可能不是同一个提交；码云凭据也只需要放在任务机一台。
#   · 前端各机各自构建的话，带哈希的文件名可能对不上——页面从这台拿、脚本到那台取就是 404。
# 上游代码这一包不带：各服务的 .env（密钥）、vendor（那台自己 composer install，锁文件一样装出来就一样）、node_modules、
# storage 里的运行数据、bootstrap/cache 里的缓存。镜像到对方时这些东西对方原有的都不动、不删。
# 这个脚本没有在真的多机环境里跑过。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=${1:-}; WHAT=${2:-}

# say <话>：说明写到标准错误（标准输出在 pack 时是包本身）。
say() { printf '[jdy2] %s\n' "$*" >&2; }

# 上游代码里各机各有、不带也不删的东西（tar 和 rsync 共用这一份；路径相对 newcube）
UP_EXCLUDES=(
  --exclude='.env' --exclude='.env.backup' --exclude='vendor' --exclude='node_modules'
  --exclude='storage/logs/*' --exclude='storage/app/*' --exclude='storage/framework/cache/*'
  --exclude='storage/framework/sessions/*' --exclude='storage/framework/views/*' --exclude='storage/framework/testing/*'
  --exclude='bootstrap/cache/*' --exclude='.phpunit.result.cache'
)

# stage_dir：在 /opt/jdy2 下建一个只有 root 能进的临时目录（和目标在同一个盘上，换目录时是改名不是拷贝），退出时删掉。
stage_dir() {
  STAGE=$(umask 077 && mktemp -d "$JDY2_ROOT/.cluster-sync.XXXXXX") || die "建不了临时目录"
  trap 'rm -rf "$STAGE"' EXIT
  trap 'exit 129' HUP; trap 'exit 130' INT; trap 'exit 143' TERM
}

# up_rev：本机上游后端代码的提交号（短）；没有就输出 none。
up_rev() { git -C "$JDY2_BE" rev-parse --short=12 HEAD 2>/dev/null || echo none; }

# static_stamp：三份前端产物各自的记号 = 入口页 index.html 的 sha256 前 12 位（构建一次一个样）；没有的记 none。
static_stamp() {
  local d
  for d in "${JDY2_STATIC_DIRS[@]}"; do
    if [[ -f "$d/index.html" ]]; then printf '%s=%s ' "${d#"$JDY2_ROOT"/}" "$(sha256sum < "$d/index.html" | cut -c1-12)"
    else printf '%s=none ' "${d#"$JDY2_ROOT"/}"; fi
  done
}

case "$MODE:$WHAT" in
# ------------------------------------------------------------------------------------------------
pack:upstream)
  is_master || die "上游代码只从任务机带出去；这台是 $JDY2_ROLES / ${JDY2_BIND_ADDR:-?}"
  [[ -t 1 ]] && die "标准输出是终端：这个命令的输出要接到 ssh 管道里"
  [[ -d "$JDY2_BE/backend" && -d "$JDY2_BE/services" ]] || die "任务机上还没有 $JDY2_BE（先跑 02-clone.sh）"
  say "打包上游后端代码：提交 $(up_rev)（不带 .env、vendor、运行数据）"
  tar -czf - -C "$JDY2_ROOT" "${UP_EXCLUDES[@]}" newcube
  ;;
# ------------------------------------------------------------------------------------------------
unpack:upstream)
  is_single_host && die "单机布局不用这个"
  is_master && die "这台是任务机：上游代码是从它带出去的"
  code_host || die "上游代码只给放代码的机器；这台是 $JDY2_ROLES"
  [[ -t 0 ]] && die "标准输入是终端：包要从 ssh 管道里来"
  command -v rsync >/dev/null 2>&1 || die "没有 rsync"
  guard_path "$JDY2_BE"
  stage_dir
  # 包里只该有 newcube/ 一棵树：先看清单
  tar -xzf - -C "$STAGE" --no-same-owner || die "解包失败（上一段 pack 失败了？）"
  [[ -d "$STAGE/newcube/backend" && -d "$STAGE/newcube/services" ]] || die "包里没有 newcube/backend、newcube/services：不是 pack upstream 出来的"
  extra=$(find "$STAGE" -mindepth 1 -maxdepth 1 ! -name newcube | head -3)
  [[ -z "$extra" ]] || die "包里有 newcube 以外的东西，不解：$(basename "$extra")"
  mkdir -p "$JDY2_BE"
  # 镜像：包里没有的文件本机删掉（上游删了文件、overlay 撤了文件）；本机自己的 .env、vendor、运行数据受 --exclude 保护，不动不删
  rsync -a --delete "${UP_EXCLUDES[@]}" "$STAGE/newcube/" "$JDY2_BE/" || die "镜像到 $JDY2_BE 失败"
  # 运行数据没带过来，Laravel 要的那几个空目录在这里补上（已有的不动）；权限口径同 lib.sh 的 fix_runtime_perms
  for app in "$JDY2_BE/backend" "$JDY2_BE"/services/*/; do
    app=${app%/}
    [[ -f "$app/artisan" ]] || continue
    for sub in storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; do
      [[ -d "$app/$sub" ]] || install -d -o "$RUN_USER" -g "$RUN_GROUP" -m 2770 "$app/$sub"
    done
    fix_runtime_perms "$app"
  done
  say "上游后端代码已对齐到提交 $(up_rev)。接着跑 03-backend.sh（装依赖、写 .env）和后面的脚本"
  echo JDY2_SYNC_UPSTREAM_DONE >&2
  ;;
# ------------------------------------------------------------------------------------------------
pack:static)
  is_master || die "前端产物只从任务机带出去（只有它构建）；这台是 $JDY2_ROLES / ${JDY2_BIND_ADDR:-?}"
  [[ -t 1 ]] && die "标准输出是终端：这个命令的输出要接到 ssh 管道里"
  rels=()
  for d in "${JDY2_STATIC_DIRS[@]}"; do
    if [[ -f "$d/index.html" ]]; then rels+=("${d#"$JDY2_ROOT"/}"); else say "   注意：$d 还没有构建出来，没带"; fi
  done
  (( ${#rels[@]} )) || die "一份前端产物都没有：先在任务机上构建（05-frontend.sh、11-survey-service.sh、29-mobile-h5.sh）"
  say "打包前端产物：$(static_stamp)"
  tar -czf - -C "$JDY2_ROOT" "${rels[@]}"
  ;;
# ------------------------------------------------------------------------------------------------
unpack:static)
  is_single_host && die "单机布局不用这个"
  is_master && die "这台是任务机：前端产物是从它带出去的"
  code_host || has_role edge || die "前端产物只给应用机和入口机；这台是 $JDY2_ROLES"
  [[ -t 0 ]] && die "标准输入是终端：包要从 ssh 管道里来"
  stage_dir
  tar -xzf - -C "$STAGE" --no-same-owner || die "解包失败（上一段 pack 失败了？）"
  n=0
  for d in "${JDY2_STATIC_DIRS[@]}"; do
    rel=${d#"$JDY2_ROOT"/}
    [[ -f "$STAGE/$rel/index.html" ]] || continue
    guard_path "$d"
    mkdir -p "$(dirname "$d")"
    # nginx 以运行用户读：目录 755、文件 644，属主 root
    chown -R root:root "$STAGE/$rel"; chmod -R u=rwX,go=rX "$STAGE/$rel"
    # 整目录换上：新的先改名到位，旧的留一份 .prev（回滚、以及换的那一瞬间还在取旧文件名的页面）
    rm -rf "$d.prev"
    if [[ -e "$d" ]]; then mv "$d" "$d.prev"; fi
    mv "$STAGE/$rel" "$d"
    n=$((n+1))
  done
  (( n )) || die "包里没有前端产物"
  say "前端产物已换上 $n 份：$(static_stamp)"
  echo JDY2_SYNC_STATIC_DONE >&2
  ;;
# ------------------------------------------------------------------------------------------------
stamp:)
  if code_host; then printf 'upstream=%s ' "$(up_rev)"; fi
  if code_host || has_role edge; then static_stamp; fi
  printf 'src=%s\n' "$(cat "$JDY2_ROOT/src/.jdy2-release" 2>/dev/null | head -1 || echo none)"
  ;;
*)
  die "用法：cluster-sync.sh pack upstream|static ｜ unpack upstream|static ｜ stamp"
  ;;
esac
