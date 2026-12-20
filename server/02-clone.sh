#!/usr/bin/env bash
# 02：clone 两个 Gitee 仓库到 /opt/jdy2（幂等：已存在则 fetch）。凭据只在 /opt/jdy2/.gitee-credentials（600）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
# jdy2-multihost: 上游代码只在任务机上取一次，别的应用机由 cluster.sh 从任务机原样带过去（cluster-sync.sh）：
# 各机各取的话可能取到不同的提交；码云凭据也只需要放在任务机一台上。
if ! is_master; then
  log "跳过 $(basename "$0")：上游代码只在任务机上取，这台的由 cluster.sh 从任务机带过来（cluster-sync.sh unpack upstream）"
  [[ -d "$JDY2_BE/backend" ]] || warn "这台还没有 $JDY2_BE：先 cluster.sh 带过来，再跑后面的脚本"
  exit 0
fi
[[ -f "$JDY2_GIT_CRED" ]] || die "缺 $JDY2_GIT_CRED"
chmod 600 "$JDY2_GIT_CRED"

BRANCH="${BRANCH:-master}"
GITC=(-c "credential.helper=store --file $JDY2_GIT_CRED" -c core.quotepath=false)

clone_or_fetch() {   # <url> <dir>
  local url="$1" dir="$2"
  guard_path "$dir"
  if [[ -d "$dir/.git" ]]; then
    log "fetch $dir"
    git -C "$dir" "${GITC[@]}" fetch --depth 50 origin "$BRANCH"
  else
    log "clone $url → $dir"
    git "${GITC[@]}" clone --depth 50 --branch "$BRANCH" "$url" "$dir"
    git -C "$dir" config credential.helper "store --file $JDY2_GIT_CRED"
    git -C "$dir" config core.quotepath false
    git -C "$dir" config core.fileMode false
  fi
  # clone 若被中断（ssh 掉线）工作区会残缺；统一 reset --hard 保证工作区 == origin/$BRANCH
  git -C "$dir" reset -q --hard "origin/$BRANCH"
  printf '   HEAD=%s  origin/%s=%s  tracked=%s  dirty=%s\n' "$(git -C "$dir" rev-parse --short HEAD)" "$BRANCH" \
    "$(git -C "$dir" rev-parse --short "origin/$BRANCH")" "$(git -C "$dir" ls-files | wc -l)" "$(git -C "$dir" status --porcelain | wc -l)"
}

clone_or_fetch https://gitee.com/jdy_ddjfb/newcube.git "$JDY2_BE"
clone_or_fetch https://gitee.com/jdy_ddjfb/vueweb.git  "$JDY2_FE"

log "凭据未泄漏自检（远端 URL 里不能带 token）"
git -C "$JDY2_BE" remote get-url origin
git -C "$JDY2_FE" remote get-url origin
du -sh "$JDY2_BE" "$JDY2_FE"
log "完成"
