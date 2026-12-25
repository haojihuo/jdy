#!/usr/bin/env bash
# 把仓库（默认 /opt/jdy2/src，就是本脚本所在的那份 git clone）里的东西同步到运行位置。幂等。
#   bash /opt/jdy2/src/server/sync-src.sh              # 全部：脚本 + overlay + 四个自有服务
#   bash /opt/jdy2/src/server/sync-src.sh bin          # 只同步脚本（→ /opt/jdy2/bin，含 seed/、entry/、crontab-patches/）
#   bash /opt/jdy2/src/server/sync-src.sh overlay      # 只同步 overlay（→ /opt/jdy2/overlay，镜像）
#   bash /opt/jdy2/src/server/sync-src.sh ai-service   # 只同步一个服务（ai-service / weboffice-service / survey-service / bridge-service / docgen-service / billing-service / hardsys）
# 只拷文件，不重启、不迁移：同步完按提示重跑对应编号的脚本。
# 服务目录用镜像方式同步（仓库里删掉的文件这边也删），但不动服务器上自己生成的东西：
#   .env、vendor、node_modules、storage、bootstrap/cache、dist。
# 写死系统（hardsys）默认不同步（这次不部署），要用时单独指定。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
command -v rsync >/dev/null 2>&1 || die "没有 rsync（dnf / apt install rsync）"

SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
# jdy2-multihost: 入口机、数据库机上的 src 只有 server/（cluster.sh 只给它们脚本），不要求有 overlay
[[ -f "$SRC/server/lib.sh" ]] && { ! code_host || [[ -d "$SRC/overlay" ]]; } || die "$SRC 不像是本仓库的根目录"
[[ "$SRC" != "$JDY2_ROOT" ]] || die "仓库不能直接 clone 在 $JDY2_ROOT，放到 $JDY2_ROOT/src"
SERVICES=("${OWN_SERVICES[@]}")   # 清单在 lib.sh（原先这里漏了 docgen-service）

sync_bin() {
  guard_path "$JDY2_BIN"
  mkdir -p "$JDY2_BIN"
  install -d -o root -g root -m 755 "$JDY2_BIN"
  install -o root -g root -m 755 "$SRC"/server/*.sh "$JDY2_BIN/"
  for d in seed entry crontab-patches; do   # crontab-patches：14-crontab.sh 要用的补丁文件，和脚本放在一起
    # 不带仓库里的属主和权限过去：落地一律归 root、别人不可写
    [[ -d "$SRC/server/$d" ]] && rsync -rlt --delete --chmod=D755,F644 "$SRC/server/$d/" "$JDY2_BIN/$d/"
  done
  # jdy2-sitebox: D2 —— 官网专用机的安装包源文件（43-sitebox-push.sh 用）
  [[ -d "$SRC/server/sitebox" ]] && rsync -rlt --delete --chmod=D755,F644 "$SRC/server/sitebox/" "$JDY2_BIN/sitebox/"
  # jdy2-market: MD —— 应用市场的 qrstudio 补丁（27-market-installer.sh 调 market-patches/qrstudio/apply.sh）；首批商品种子在 seed/market/ 已随 seed 同步
  [[ -d "$SRC/server/market-patches" ]] && rsync -rlt --delete --chmod=D755,F644 "$SRC/server/market-patches/" "$JDY2_BIN/market-patches/"
  # jdy2-admin: FD3 —— 功能配置总览的登记表（33-config-status.sh 先找自己目录里的这份；不同步的话从 bin 跑 33 会装上旧表）
  [[ -f "$SRC/server/config-registry.json" ]] && install -o root -g root -m 644 "$SRC/server/config-registry.json" "$JDY2_BIN/config-registry.json"
  log "脚本 → $JDY2_BIN（$(ls "$JDY2_BIN"/*.sh | wc -l) 个）"
}

sync_overlay() {
  guard_path "$JDY2_ROOT/overlay"
  mkdir -p "$JDY2_ROOT/overlay"
  # WPS 的前端 SDK（vueweb/src/vendor/wps/）有授权限制，不进仓库，只放在服务器的 overlay 里；
  # 镜像同步时必须把它排除掉，否则一同步就被删，在线文档页面随之打不开。
  rsync -rlt --delete --chmod=Dgo-w,Fgo-w --exclude '/vueweb/src/vendor/wps/' "$SRC/overlay/" "$JDY2_ROOT/overlay/"
  [[ -d "$JDY2_ROOT/overlay/vueweb/src/vendor/wps" ]] || warn "服务器 overlay 里没有 WPS SDK（overlay/vueweb/src/vendor/wps/）：在线文档页面需要它，要另行放上去"
  log "overlay → $JDY2_ROOT/overlay（$(find "$JDY2_ROOT/overlay" -type f | wc -l) 个文件）；接着跑：apply-overlay.sh all，再 05-frontend.sh"
}

# 共享 PHP 包（packages/jdy-tenant-kit 等，partner-service / installer-service 的 composer.json 用 path 仓库引用 ../packages/...）
# → /opt/jdy2/packages。仓库里还没有就跳过（不中断）。
sync_packages() {
  local dst="$JDY2_ROOT/packages"
  [[ -d "$SRC/packages" ]] || { warn "仓库里没有 packages/，跳过"; return 0; }
  guard_path "$dst"
  mkdir -p "$dst"
  rsync -rlt --delete --chmod=Dgo-w,Fgo-w \
    --exclude 'vendor' --exclude 'node_modules' --exclude '.phpunit.result.cache' --exclude '.phpunit.cache' \
    "$SRC/packages/" "$dst/"
  chown -R root:root "$dst"
  log "packages → $dst；用到它的服务重跑各自脚本（24 / 25）让 composer 重新装"
}

sync_service() {   # <name>
  local name="$1" dst="$JDY2_ROOT/$1"
  [[ -d "$SRC/$name" ]] || die "仓库里没有 $name"
  guard_path "$dst"
  mkdir -p "$dst"
  # 写死系统的 Laravel 应用在 console/ 子目录下，它的 .env（APP_KEY、合并进去的模型密钥）、storage、bootstrap/cache 不在服务根目录；
  # 用下面那套锚在根目录的排除规则做镜像同步，会把这几样连同运行数据一起删掉。所以它单独一套排除规则。
  # 对照过开发服务器上的实际目录：workspaces（各系统的工作区）、gateway、build（构建产物，不在仓库里）、.env.secrets 整个不碰；
  # base-kit 的 storage、bootstrap/cache 照常同步仓库里的骨架文件，但不删服务器上多出来的（P = 只保护不排除）。
  if [[ "$name" == hardsys ]]; then
    rsync -rlt --delete --chmod=Dgo-w,Fgo-w \
      --exclude '/.env' --exclude '/.env.secrets' --exclude '/workspaces' --exclude '/gateway' --exclude '/build' \
      --exclude '/console/.env' --exclude '/console/storage' --exclude '/console/bootstrap/cache' \
      --filter 'P /base-kit/storage/***' --filter 'P /base-kit/bootstrap/cache/***' \
      --exclude 'vendor' --exclude 'node_modules' --exclude 'dist' --exclude '.phpunit.result.cache' --exclude '.phpunit.cache' \
      "$SRC/$name/" "$dst/"
    [[ -f "$dst/console/.env" ]] || warn "$dst/console/.env 不存在（首次部署正常；已部署的机器上不该出现，检查一下）"
    log "$name → $dst；接着跑：10-hardsys.sh"
    return 0
  fi
  rsync -rlt --delete --chmod=Dgo-w,Fgo-w \
    --exclude '/.env' --exclude '/storage' --exclude '/bootstrap/cache' --exclude '/.env.secrets' --exclude '/workspaces' \
    --exclude 'vendor' --exclude 'node_modules' --exclude 'dist' --exclude '.phpunit.result.cache' --exclude '.phpunit.cache' \
    "$SRC/$name/" "$dst/"
  case "$name" in
    ai-service)        log "$name → $dst；接着跑：08-ai-service.sh，再 18-ai-tool-worker.sh（让队列 worker 换上新代码）" ;;
    weboffice-service) log "$name → $dst；接着跑：09-weboffice-service.sh" ;;
    survey-service)    log "$name → $dst；接着跑：11-survey-service.sh" ;;
    bridge-service)    log "$name → $dst；接着跑：12-bridge-service.sh" ;;
    docgen-service)    log "$name → $dst；接着跑：21-docgen-service.sh" ;;
    billing-service)   log "$name → $dst；接着跑：23-billing-service.sh（再 apply-overlay.sh backend）" ;;
    partner-service)   log "$name → $dst；接着跑：24-partner-service.sh（再 apply-overlay.sh backend）" ;;
    installer-service) log "$name → $dst；接着跑：25-installer-service.sh" ;;
    market-service)    log "$name → $dst；接着跑：26-market-service.sh（再 apply-overlay.sh backend、27-market-installer.sh）" ;;   # jdy2-market: MD
    log-service)       log "$name → $dst；接着跑：31-log-service.sh（再 apply-overlay.sh backend；packages/jdy-log-client 用 sync-src.sh packages）" ;;   # jdy2-admin: FD3
    custops-service)   log "$name → $dst；接着跑：32-custops-service.sh（在 31 之后；再 apply-overlay.sh backend）" ;;   # jdy2-admin: FD3
    ops-service)       log "$name → $dst；接着跑：36-ops-service.sh（packages/jdy-ops-client 用 sync-src.sh packages；再 apply-overlay.sh backend）" ;;   # jdy2-admin: FD5
    hardsys)           log "$name → $dst；接着跑：10-hardsys.sh" ;;
  esac
}

# jdy2-multihost: 自定义页面（page-service）、手机 H5（mobile-h5）原先不归这个脚本管——单机上是 push-dir / 手工 rsync 放上去的。
# 多机头一回装是从空机器装起，所以加这两个目标：多机的 all 带上它们，单机的 all 和原来一样不带（要用时单独点名）。
# 排除的东西照 22-page-service.sh、29-mobile-h5.sh 开头写的 push-dir 排除清单；被排除的东西（各机自己装出来 / 构建出来的）不会被删。
sync_extra() {   # <page-service|mobile-h5>
  local name="$1" dst="$JDY2_ROOT/$1"
  [[ -d "$SRC/$name" ]] || die "仓库里没有 $name"
  guard_path "$dst"
  mkdir -p "$dst"
  case "$name" in
    page-service)
      rsync -rlt --delete --chmod=Dgo-w,Fgo-w \
        --exclude '/.env' --exclude '/storage' --exclude '/bootstrap/cache' --exclude '/tests' --exclude '/_overlay' \
        --exclude 'vendor' --exclude 'node_modules' --exclude 'dist' --exclude '.npm-cache' --exclude '.phpunit.result.cache' --exclude '.phpunit.cache' \
        "$SRC/$name/" "$dst/"
      log "$name → $dst；接着跑：22-page-service.sh" ;;
    mobile-h5)
      rsync -rlt --delete --chmod=Dgo-w,Fgo-w \
        --exclude 'node_modules' --exclude '/dist' --exclude '/dist.new' --exclude '/dist.old' --exclude '/unpackage' --exclude '.npm-cache' \
        "$SRC/$name/" "$dst/"
      log "$name → $dst；接着跑：29-mobile-h5.sh" ;;
    *) die "sync_extra：不认识 $name" ;;
  esac
}

# jdy2-multihost: 入口机、数据库机不放应用代码，只要 bin 里的脚本（04 的入口站点、38-db-host.sh、backup.sh、harden.sh、health.sh）
if ! code_host && [[ "${1:-all}" != bin ]]; then
  log "这台机器不放应用代码（角色 $JDY2_ROLES）：只同步脚本"
  sync_bin
  exit 0
fi

case "${1:-all}" in
  # 全量同步时仓库里还没有的服务（比如 billing-service 合进来之前）只提醒、不中断；单独点名同步时没有仍然报错
  all)     sync_bin; sync_overlay; sync_packages
           for s in "${SERVICES[@]}"; do
             if [[ -d "$SRC/$s" ]]; then sync_service "$s"; else warn "仓库里没有 $s，跳过"; fi
           done
           # jdy2-site: FD7 —— 企业官网（只在装过的机器上随 all 同步；首次安装用 sync-src.sh site-service 再跑 40）
           [[ -d "$SRC/site-service" && -f "$JDY2_ROOT/site-service/artisan" ]] && sync_service site-service
           # jdy2-multihost: 多机的 all 连自定义页面、手机 H5 一起放（单机不带，和原来一样）
           if ! is_single_host; then
             for s in page-service mobile-h5; do
               if [[ -d "$SRC/$s" ]]; then sync_extra "$s"; else warn "仓库里没有 $s，跳过"; fi
             done
           fi ;;
  page-service|mobile-h5) sync_extra "$1" ;;   # jdy2-multihost
  bin)     sync_bin ;;
  market-service) sync_service "$1" ;;   # jdy2-market: MD（OWN_SERVICES 已含它，all 时随清单同步）
  log-service|custops-service) sync_service "$1" ;;   # jdy2-admin: FD3（OWN_SERVICES 已含它们，all 时随清单同步）
  ops-service) sync_service "$1" ;;   # jdy2-admin: FD5（OWN_SERVICES 已含它，all 时随清单同步）
  site-service) sync_service "$1" ;;   # jdy2-site: FD7 企业官网（40-site-service.sh 要求先同步代码；不在 OWN_SERVICES 里，all 时下面单独带上）
  overlay) sync_overlay ;;
  packages) sync_packages ;;
  ai-service|weboffice-service|survey-service|bridge-service|docgen-service|billing-service|partner-service|installer-service|hardsys) sync_service "$1" ;;
  *) die "用法：sync-src.sh [all|bin|overlay|packages|ai-service|weboffice-service|survey-service|bridge-service|docgen-service|billing-service|partner-service|installer-service|market-service|log-service|custops-service|ops-service|site-service|page-service|mobile-h5|hardsys]" ;;
esac
log "仓库版本：$(git -C "$SRC" log -1 --format='%h %cd' --date=short 2>/dev/null || echo '?')"
