#!/usr/bin/env bash
# 39：共享盘（多机、可选）—— 把「会在本地盘上留文件的服务」的文件目录挪到各机都挂着的共享盘上，原位置换成软链。幂等。
#     39-shared-storage.sh            挪（任务机上先跑，带着现有文件过去；别的应用机后跑，只换软链）
#     39-shared-storage.sh --check    只看每个目录现在是什么样，不改
#
# 什么时候需要：只有想让这些服务在**每台应用机**上都提供时才需要（jdy2.conf 写 JDY2_SHARED_DIR=<共享盘的挂载点>）。
# 不写 JDY2_SHARED_DIR 也是完整可用的布局：上传的文件（oss）只在第一台应用机，AI 附件 / 在线文档 / 问卷 / 安装包 / 推广素材 / 日志链
# 只在任务机，别的机器都指过去（lib.sh 的 svc_role）。用户 2026-12 定的是「先用本地盘，加第二台应用机时再定」，所以默认不用这个脚本。
#
# 共享盘本身（NFS、云文件存储 CFS 等）怎么建、怎么挂不归这个脚本管：每台放代码的机器先把它挂到同一个路径、写进 /etc/fstab，
# 这个脚本只检查「它是不是一个挂载点」。挂载点上要允许运行用户（nginx）读写，各机 nginx 用户的 uid / gid 要一样。
#
# 挪的目录（整个目录过去）：
#   oss        newcube/services/oss-service/storage/app        上传的文件
#   ai         ai-service/storage/app                          AI 附件、生成结果
#   weboffice  weboffice-service/storage/app                   在线文档
#   survey     survey-service/storage/app                      问卷导出、附件
#   installer  installer-service/storage/app                   安装包、导出、快照
#   partner    partner-service/storage/app                     推广素材
#   log-chain  /opt/jdy2/log-chain                             日志哈希链的库外锚点
# 这些目录里也有各服务「先落本机、定时再补交」的小文件（用量补账、审计缓冲）。挪到共享盘以后几台机器会写同一个文件，
# 它们靠文件锁排队——**NFS 上文件锁要能用（NFSv4，或开了 lockd）**。这一点没有在真环境里验过。
# 这个脚本没有在任何机器上跑过；用之前先在测试环境走一遍，并先备份。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
CHECK=0; [[ "${1:-}" == "--check" ]] && CHECK=1
[[ "$(id -u)" == 0 ]] || die "要 root"
if is_single_host; then log "单机布局不需要共享盘"; exit 0; fi
if ! code_host; then log "跳过 $(basename "$0")：这台（$JDY2_ROLES）不放应用代码"; exit 0; fi
SH=$JDY2_SHARED_DIR
if [[ -z "$SH" ]]; then log "jdy2.conf 没写 JDY2_SHARED_DIR：各机用本地盘（带本地文件的服务只在任务机 / 第一台应用机上），不用这个脚本"; exit 0; fi
need_secrets

PAIRS=(
  "oss:$JDY2_BE/services/oss-service/storage/app"
  "ai:$JDY2_ROOT/ai-service/storage/app"
  "weboffice:$JDY2_ROOT/weboffice-service/storage/app"
  "survey:$JDY2_ROOT/survey-service/storage/app"
  "installer:$JDY2_ROOT/installer-service/storage/app"
  "partner:$JDY2_ROOT/partner-service/storage/app"
  "log-chain:$JDY2_ROOT/log-chain"
)
MARK=$SH/.jdy2-shared

# sh_state <本地目录> <共享盘上的目录>：这个目录现在的样子——linked（已经是指过去的软链）/ local（本地真目录）/ none（没有）/ other（指到别处的软链）。
sh_state() {
  local d="$1" t="$2"
  if [[ -L "$d" ]]; then if [[ "$(readlink -f "$d")" == "$(readlink -f "$t")" ]]; then echo linked; else echo other; fi
  elif [[ -d "$d" ]]; then echo local
  else echo none; fi
}

if (( CHECK )); then
  log "共享盘 $SH：$(mountpoint -q "$SH" && echo 已挂载 || echo '不是挂载点！')  记号 $([[ -f "$MARK" ]] && echo 有 || echo 没有)"
  for pair in "${PAIRS[@]}"; do
    name=${pair%%:*}; d=${pair#*:}
    printf '   %-10s %-8s %s\n' "$name" "$(sh_state "$d" "$SH/$name")" "$d"
  done
  exit 0
fi

mountpoint -q "$SH" || [[ "${JDY2_SHARED_ALLOW_LOCAL:-0}" == 1 ]] \
  || die "$SH 不是一个挂载点：先把共享盘挂上（并写进 /etc/fstab）。只是想在一台机器上试，用 JDY2_SHARED_ALLOW_LOCAL=1"
command -v rsync >/dev/null 2>&1 || die "没有 rsync"
sudo -u "$RUN_USER" test -w "$SH" || install -d -o "$RUN_USER" -g "$RUN_GROUP" -m 750 "$SH" 2>/dev/null || true
TS=$(date +%Y%m%d-%H%M%S)

log "把带本地文件的目录挪到共享盘 $SH（这台$(is_master && echo '是任务机：带着现有文件过去' || echo '不是任务机：只换软链，本地原有的留作备份')）"
for pair in "${PAIRS[@]}"; do
  name=${pair%%:*}; d=${pair#*:}; t=$SH/$name
  guard_path "$d"
  st=$(sh_state "$d" "$t")
  case "$st" in
    linked) echo "   $name：已经在共享盘上"; continue ;;
    other)  die "$d 是一个指到别处的软链（$(readlink "$d")），不敢动：先看清楚" ;;
    none)   [[ -d "$(dirname "$d")" ]] || { echo "   $name：这个服务没装，跳过"; continue; } ;;
  esac
  if [[ ! -d "$t" ]]; then
    is_master || die "共享盘上还没有 $t：先在任务机上跑这个脚本（它带着现有文件过去），再跑这台"
    install -d -o "$RUN_USER" -g "$RUN_GROUP" -m 750 "$t"
  fi
  if [[ "$st" == local ]]; then
    if is_master; then
      # 带着属主、权限、时间过去；不带 --delete（共享盘上已有的不删）
      rsync -a "$d/" "$t/" || die "拷 $d 到 $t 失败（本地目录没动）"
    fi
    mv "$d" "$d.local-$TS"
    echo "   $name：本地原来的目录留在 $d.local-$TS（确认无误后手工删）"
  fi
  ln -s "$t" "$d"
  chown -h "$RUN_USER:$RUN_GROUP" "$d" 2>/dev/null || true
  sudo -u "$RUN_USER" test -w "$d/" || die "运行用户 $RUN_USER 写不了 $t：看共享盘的导出选项和各机 nginx 用户的 uid / gid"
  echo "   $name：$d → $t"
done
if is_master && [[ ! -f "$MARK" ]]; then date '+%F %T' > "$MARK"; fi
log "完成。每台放代码的机器都跑过以后，各机重跑一遍 04-fpm-nginx.sh 和各服务的安装脚本（地址会从「指向任务机」改回「本机」）"
echo JDY2_39_DONE
