#!/usr/bin/env bash
# jdy2 每日自动更新：fetch → 无新提交则退出 → 备份 jdy2_* 库 → reset --hard → composer/migrate → 前端 build 原子切换 → 健康检查 → 失败回退。
#   /opt/jdy2/bin/update.sh            # cron 用
#   /opt/jdy2/bin/update.sh --force    # 没新提交也完整跑一遍（排障）
#   /opt/jdy2/bin/update.sh --dry-run  # 只 fetch 看有没有新提交
# 只碰 /opt/jdy2 与 jdy2_* 库；php-fpm / nginx 只 reload。现网 5173 不受影响。
# 2026-12 审计后：备份目录 700；库名先校验再拼进 SQL 和路径；storage 不再放开成全员可写；登录探测的口令不进进程参数；
# 前端产物切换前扫密钥；迁移后给每个企业补 Mongo 索引；末尾跑 harden.sh 把权限归位。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
# jdy2-multihost: 这个脚本是「一台机器自己拉代码、自己重建」。多机里各台各更新各的，中间会有几分钟版本对不上
# （前端已经是新的、另一台的接口还是旧的），所以多机不用它：发布一律走 cluster.sh release（数据库机 → 任务机 → 应用机 → 入口机）。
if ! is_single_host; then
  log "多机布局不跑 update.sh：发布用 cluster.sh release（见 product/release 的多机部署说明）"
  exit 0
fi
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root CI=1
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

FORCE=0; DRY=0
for a in "$@"; do case "$a" in --force) FORCE=1;; --dry-run) DRY=1;; esac; done
BRANCH="${BRANCH:-master}"
TS() { date '+%F %T'; }
say() { printf '[%s] %s\n' "$(TS)" "$*"; }

exec 9>/run/jdy2-update.lock
flock -n 9 || { say "另一轮更新还在跑，跳过"; exit 0; }

GITC=(-c "credential.helper=store --file $JDY2_GIT_CRED")
say "========== jdy2 update start (force=$FORCE dry=$DRY 前端依赖升级=$JDY2_FRONTEND_DEP_UPGRADES)"

# ---- 1. fetch & compare -------------------------------------------------------
for d in "$JDY2_BE" "$JDY2_FE"; do git -C "$d" "${GITC[@]}" fetch -q --depth 50 origin "$BRANCH" || { say "fetch 失败：$d"; exit 1; }; done
OLD_BE=$(git -C "$JDY2_BE" rev-parse HEAD); NEW_BE=$(git -C "$JDY2_BE" rev-parse "origin/$BRANCH")
OLD_FE=$(git -C "$JDY2_FE" rev-parse HEAD); NEW_FE=$(git -C "$JDY2_FE" rev-parse "origin/$BRANCH")
BE_CHANGED=0; FE_CHANGED=0
[[ "$OLD_BE" != "$NEW_BE" ]] && BE_CHANGED=1
[[ "$OLD_FE" != "$NEW_FE" ]] && FE_CHANGED=1
say "newcube ${OLD_BE:0:7} → ${NEW_BE:0:7} (changed=$BE_CHANGED)   vueweb ${OLD_FE:0:7} → ${NEW_FE:0:7} (changed=$FE_CHANGED)"
if (( BE_CHANGED )); then git -C "$JDY2_BE" log --oneline "$OLD_BE..$NEW_BE" | sed 's/^/   be: /' | head -40; fi
if (( FE_CHANGED )); then git -C "$JDY2_FE" log --oneline "$OLD_FE..$NEW_FE" | sed 's/^/   fe: /' | head -40; fi
if (( DRY )); then say "dry-run 结束"; exit 0; fi
if (( !BE_CHANGED && !FE_CHANGED && !FORCE )); then say "无新提交，结束"; exit 0; fi

# ---- 2. backup ----------------------------------------------------------------
# 备份是全部企业的库（含密码哈希、token 表）：目录只有 root 能进
install -d -m 700 -o root -g root "$JDY2_BAK"
BK="$JDY2_BAK/$(date +%Y%m%d-%H%M%S)"; install -d -m 700 "$BK"
umask 077
printf 'OLD_BE=%s\nOLD_FE=%s\nNEW_BE=%s\nNEW_FE=%s\n' "$OLD_BE" "$OLD_FE" "$NEW_BE" "$NEW_FE" > "$BK/commits"
# 库名逐行读、先校验再用：jdy2 账号能建出名字里带空格 / 反引号 / 斜杠的库，原先按空白分词后直接拼进 root 的 SQL 和文件路径。
# 名字不合规的库不备份、不参与回退，只报出来（它不可能是脚本建的）。
DBS=()
while IFS= read -r db; do
  [[ -n "$db" ]] || continue
  if valid_db_name "$db"; then DBS+=("$db"); else say "警告：库名不合规，跳过（请人工检查是谁建的）：$(printf '%q' "$db")"; fi
done < <(mysql_root -N -e "SHOW DATABASES LIKE 'jdy2\\_%'")
(( ${#DBS[@]} )) || { say "没列出任何 jdy2_* 库（MySQL root 连不上？），停"; exit 1; }
for db in "${DBS[@]}"; do
  mysqldump_root --single-transaction --skip-lock-tables --no-tablespaces --skip-triggers --routines=false --events=false "$db" 2>/dev/null | gzip > "$BK/$db.sql.gz" \
    || { say "备份失败：$db"; exit 1; }
done
umask 022
say "备份完成：$BK（${#DBS[@]} 个库，$(du -sh "$BK" | cut -f1)）"
# 只留 7 份。只清本脚本自己建的（名字是 年月日-时分秒 的目录）：备份目录里还有人工留的和上线脚本留的备份，不能按时间一起删
find "$JDY2_BAK" -mindepth 1 -maxdepth 1 -type d -regextype posix-extended -regex '.*/[0-9]{8}-[0-9]{6}' -printf '%f\n' 2>/dev/null \
  | sort -r | tail -n +8 | while IFS= read -r old; do rm -rf "${JDY2_BAK:?}/$old"; done

MIGRATED=0; FAIL=""
health_backend() {
  local bad=""
  chk() {
    local name="$1" port="$2" url
    url="http://127.0.0.1:$port/health"; [[ "$name" == gateway ]] && url="http://127.0.0.1:$port/up"
    [[ "$(http_code "$url" 15)" == 200 ]] || bad="$bad $name"
    return 0
  }
  each_app chk
  # AI 微服务不在上游 git 树里（/opt/jdy2/ai-service），不随本脚本更新，但它挂了网关的 AI 入口就是 502，一并检查
  if [[ -f "$JDY2_ROOT/ai-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_AI_PORT:-9213}/up" 15)" == 200 ]] || bad="$bad ai"
  fi
  # 身份桥同样独立部署（/opt/jdy2/bridge-service），只检查活着；它依赖 users-service 的 overlay 路由（apply-overlay 里校验）
  if [[ -f "$JDY2_ROOT/bridge-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_BRIDGE_PORT:-9216}/up" 15)" == 200 ]] || bad="$bad bridge"
  fi
  # 计费同样独立部署（/opt/jdy2/billing-service，23 脚本），不随本脚本更新；上游各服务和网关的计量接入都问它，挂了大任务一律被拒
  if [[ -f "$JDY2_ROOT/billing-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_BILLING_PORT:-9225}/up" 15)" == 200 ]] || bad="$bad billing"
  fi
  # 合作伙伴 / 安装器同样独立部署（24 / 25），只检查活着
  if [[ -f "$JDY2_ROOT/partner-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_PARTNER_PORT:-9229}/up" 15)" == 200 ]] || bad="$bad partner"
  fi
  if [[ -f "$JDY2_ROOT/installer-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_INSTALLER_PORT:-9227}/up" 15)" == 200 ]] || bad="$bad installer"
  fi
  # jdy2-market: MD —— 应用市场（26）同样独立部署，只检查活着；网关的市场闸门 / 菜单由 apply-overlay.sh 的 market_selfcheck 管
  if [[ -f "$JDY2_ROOT/market-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_MARKET_PORT:-9226}/up" 15)" == 200 ]] || bad="$bad market"
  fi
  # jdy2-admin: FD3 —— 日志中心（31）、客户中心（32）同样独立部署，只检查活着
  if [[ -f "$JDY2_ROOT/log-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_LOG_PORT:-9231}/health" 15)" == 200 ]] || bad="$bad log"
  fi
  if [[ -f "$JDY2_ROOT/custops-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_CUSTOPS_PORT:-9232}/health" 15)" == 200 ]] || bad="$bad custops"
  fi
  [[ -z "$bad" ]] || { FAIL="后端健康检查失败:$bad"; return 1; }
}

# AI 接入 overlay：上游 reset --hard 之后把新增文件和锚点小改动重新叠上去（见 apply-overlay.sh / patch-upstream.mjs）。
# 只看文件在不在、用 bash 显式调用，不依赖执行位：2026-10-20 一次 push 丢了 +x，-x 判成「没有 overlay」，
# 整轮更新没叠 overlay → 前端 build 缺依赖失败 → 回退时同样没叠 → 网关 AI 路由全没了（见实施记录坑位）。
HAS_OVERLAY=0; [[ -f "$JDY2_ROOT/overlay/patch-upstream.mjs" && -f "$JDY2_BIN/apply-overlay.sh" ]] && HAS_OVERLAY=1
# reset --hard 会把上游文件里的补丁全部冲掉（网关守卫的注册行、users / forms / oss 的补丁都在上游文件里）。
# 原先是 reset → 9 个服务 composer install → 再叠，中间几分钟线上跑的是没有任何守卫的代码。
# 现在 reset 之后立刻把文件和补丁叠回去（几秒），composer 和完整的叠加、自检放在后面。
overlay_files_now() {
  (( HAS_OVERLAY )) || return 0
  bash "$JDY2_BIN/apply-overlay.sh" backend-files > "$JDY2_LOG/overlay-backend-files.log" 2>&1 \
    || { say "overlay(backend-files) 失败：$(tail -3 "$JDY2_LOG/overlay-backend-files.log" | tr '\n' ' ')"; return 1; }
  say "overlay(backend-files) OK（reset 之后立刻叠回补丁）"
}
apply_overlay() {   # backend|frontend
  (( HAS_OVERLAY )) || { say "overlay($1)：没有 overlay 目录或 apply-overlay.sh，跳过（若本机本该有 AI 接入，这是故障）"; return 0; }
  bash "$JDY2_BIN/apply-overlay.sh" "$1" > "$JDY2_LOG/overlay-$1.log" 2>&1 || { say "overlay($1) 失败：$(tail -3 "$JDY2_LOG/overlay-$1.log" | tr '\n' ' ')"; return 1; }
  say "overlay($1) OK"
}
health_frontend() {
  # 回退演练：JDY2_SIMULATE_FAIL=1 /opt/jdy2/bin/update.sh --force  → 走一遍完整回退（含库恢复）
  [[ -z "${JDY2_SIMULATE_FAIL:-}" ]] || { MIGRATED=1; FAIL="模拟失败（JDY2_SIMULATE_FAIL）"; return 1; }
  [[ "$(http_code "http://127.0.0.1:$FRONT_PORT/" 15)" == 200 ]] || { FAIL="前端首页非 200"; return 1; }
  [[ "$(http_code "http://127.0.0.1:$FRONT_PORT/up" 15)" == 200 ]] || { FAIL="5174 → 8081 反代失败"; return 1; }
  if [[ -n "${JDY2_DEMO_MOBILE:-}" ]]; then
    # 口令走标准输入（printf 是 bash 内建），不出现在 curl 的命令行参数里——原先 ps 一下就能看到
    local code p="${JDY2_DEMO_PASS:-}"
    p=${p//\\/\\\\}; p=${p//\"/\\\"}
    code=$(printf '{"username":"%s","password":"%s","company_id":%s}' "$JDY2_DEMO_MOBILE" "$p" "${JDY2_DEMO_COMPANY:-2}" \
      | curl -s -o /dev/null -w '%{http_code}' -m 30 -X POST "http://127.0.0.1:$FRONT_PORT/api/v1/auth/login" -H 'Content-Type: application/json' -H 'Accept: application/json' --data-binary @- || true)
    [[ "$code" == 200 ]] || { FAIL="测试账号登录返回 $code"; return 1; }
  fi
}

restore_db() {
  # 恢复 = 把备份里的每个库删掉重建再导入：备份之后（$BK 的时间点）到现在这段时间里用户写进 MySQL 的数据会丢；
  # 表单数据本体在 MongoDB，不在这份备份里，恢复后两边可能对不上（要跑表单对账）。所以只在「本轮确实跑过迁移」时才走到这里。
  say "回退数据库（从 $BK 恢复）。注意：$(basename "$BK") 之后写入 MySQL 的数据会丢；MongoDB 不在恢复范围内"
  local f db bad=""
  for f in "$BK"/*.sql.gz; do
    db=$(basename "$f" .sql.gz)
    valid_db_name "$db" || { say "   跳过名字不合规的备份文件：$f"; continue; }   # 严格校验过的名字才拼进下面的 SQL
    # 计费库（钱包、订单、支付回调）不随上游回退：本脚本从不迁移它，回退到更新前的备份只会把这段时间的充值、扣费、
    # 已到账的支付回调一起抹掉（钱已经收了，账却没了）。备份照做（在 $BK 里），需要时由人工判断。
    [[ "$db" == "${DB_PREFIX}billing" ]] && { say "   不回退 $db（计费库不随上游更新变化；备份在 $f）"; continue; }
    # 合作伙伴库（钱包、分润、代运营记录）和安装器库（沙箱任务）同理：不随上游迁移，回退只会丢数据
    [[ "$db" == "${DB_PREFIX}partner" || "$db" == "${DB_PREFIX}installer" ]] && { say "   不回退 $db（自研服务库不随上游更新变化；备份在 $f）"; continue; }
    # jdy2-market: MD —— 市场库（订单、授权、安装记录）同理：回退会让已付款的订单和已发的授权消失
    [[ "$db" == "${DB_PREFIX}market" ]] && { say "   不回退 $db（自研服务库不随上游更新变化；备份在 $f）"; continue; }
    # jdy2-admin: FD3 —— 日志库（只追加的审计 / 登录日志）、客户中心库（快照、标签）同理：不随上游迁移，回退只会丢记录
    [[ "$db" == "${DB_PREFIX}log" || "$db" == "${DB_PREFIX}custops" ]] && { say "   不回退 $db（自研服务库不随上游更新变化；备份在 $f）"; continue; }
    gzip -t "$f" 2>/dev/null || { say "   备份文件损坏，这个库不动：$db"; bad="$bad $db"; continue; }   # 先验备份能用，再删库
    # 一个库恢复失败不能让脚本停在「后面的库还没恢复、php-fpm 没 reload」的状态：记下来，继续恢复其余的
    if mysql_root -e "DROP DATABASE IF EXISTS \`$db\`; CREATE DATABASE \`$db\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" \
       && gunzip -c "$f" | mysql_root "$db"; then :; else say "   恢复失败：$db"; bad="$bad $db"; fi
  done
  [[ -z "$bad" ]] || say "!!! 这些库没有恢复成功，需要人工处理（备份在 $BK）：$bad"
}
rollback() {
  say "!!! 回退：$FAIL"
  if (( BE_CHANGED || FORCE )); then
    git -C "$JDY2_BE" reset -q --hard "$OLD_BE"
    overlay_files_now || true
    be_apps_install || true
    apply_overlay backend || true
    (( MIGRATED )) && restore_db
    php-fpm -t >/dev/null 2>&1 && systemctl reload php-fpm
  fi
  if [[ -d "$JDY2_FE/dist.prev" ]]; then
    git -C "$JDY2_FE" reset -q --hard "$OLD_FE"
    apply_overlay frontend || true
    rm -rf "$JDY2_FE/dist.bad"; mv "$JDY2_FE/dist" "$JDY2_FE/dist.bad"; mv "$JDY2_FE/dist.prev" "$JDY2_FE/dist"
  fi
  say "========== jdy2 update FAILED (已回退到 ${OLD_BE:0:7}/${OLD_FE:0:7})"
  exit 1
}

be_apps_install() {   # composer + vendor 修复 + 权限（不跑 migrate）
  _one() { local root="$JDY2_BE/$3"
    (cd "$root" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3) || return 1
    fix_vendor_links "$root"
    mkdir -p "$root/storage/logs" "$root/storage/framework/"{cache,sessions,views} "$root/bootstrap/cache"
    fix_runtime_perms "$root"   # 和 harden.sh 同一口径（原先是 a+rwX，每次更新都把收紧的权限放开）
    artisan "$root" optimize:clear >/dev/null 2>&1 || true
  }
  each_app _one
}

# 表单数据在 Mongo 里，上游有补索引的命令（tenant:ensure-form-indexes，幂等）但没人调，线上每个集合都只有 _id 索引，
# 列表、子表、仪表盘全是全集合扫描。每次更新后给每个企业跑一遍；失败只记日志，不影响更新。
ensure_mongo_indexes() {
  local forms="$JDY2_BE/services/forms-service" cdb="${DB_PREFIX}newcube_company" id n=0 bad=0
  [[ -f "$forms/artisan" ]] || return 0
  while IFS= read -r id; do
    [[ "$id" =~ ^[0-9]+$ ]] || continue
    if artisan "$forms" tenant:ensure-form-indexes "$id" --apply >> "$JDY2_LOG/mongo-indexes.log" 2>&1; then n=$((n+1)); else bad=$((bad+1)); fi
  done < <(mysql_root -N -e "SELECT id FROM \`$cdb\`.companies ORDER BY id" || true)
  say "Mongo 索引：$n 个企业已检查$( (( bad )) && echo "，$bad 个失败（见 $JDY2_LOG/mongo-indexes.log）")"
}

# ---- 3. backend ---------------------------------------------------------------
if (( BE_CHANGED || FORCE )); then
  say "后端：reset --hard → composer → migrate"
  git -C "$JDY2_BE" reset -q --hard "origin/$BRANCH"
  overlay_files_now || { FAIL="overlay 文件叠加失败：上游改了锚点？见 $JDY2_LOG/overlay-backend-files.log"; rollback; }
  be_apps_install || { FAIL="composer install 失败"; rollback; }
  apply_overlay backend || { FAIL="AI overlay（网关）叠加失败：上游改了 bootstrap/providers.php 的锚点？见 $JDY2_LOG/overlay-backend.log"; rollback; }
  _mig() { local name="$1" root="$JDY2_BE/$3"
    if artisan "$root" migrate --force > "$JDY2_LOG/migrate-$name.log" 2>&1; then
      local n; n=$(grep -c 'DONE' "$JDY2_LOG/migrate-$name.log" || true)
      if (( n > 0 )); then say "   $name: $n 个迁移已执行"; MIGRATED=1; fi
    else
      FAIL="migrate 失败：$name（$JDY2_LOG/migrate-$name.log）"; return 1
    fi
    artisan "$root" optimize:clear >/dev/null 2>&1 || true
  }
  each_app _mig || rollback
  ensure_mongo_indexes
  if (( BE_CHANGED )); then
    seeds=$(git -C "$JDY2_BE" diff --name-only "$OLD_BE" "$NEW_BE" -- '*/database/seeders/*' | head -20)
    [[ -z "$seeds" ]] || say "注意：上游改了 seeder，需人工判断是否 db:seed：$(echo "$seeds" | tr '\n' ' ')"
  fi
  php-fpm -t >/dev/null 2>&1 || { FAIL="php-fpm -t 失败"; rollback; }
  systemctl reload php-fpm; sleep 2
  health_backend || rollback
  say "后端 OK"
fi

# ---- 4. frontend --------------------------------------------------------------
if (( FE_CHANGED || FORCE )); then
  say "前端：reset --hard → pnpm → build"
  cd "$JDY2_FE"
  git reset -q --hard "origin/$BRANCH"
  apply_overlay frontend || { FAIL="AI overlay（前端）叠加失败：上游改了 patch.ts / routes/index.ts / list.vue / package.json 的锚点？见 $JDY2_LOG/overlay-frontend.log"; rollback; }
  # overlay 往 package.json 加了 2 个依赖，lock 对不上，所以不能 --frozen-lockfile；没变化时这一步只要几秒
  if (( FORCE || HAS_OVERLAY )) || [[ ! -d node_modules ]] || ! git diff --quiet "$OLD_FE" "$NEW_FE" -- pnpm-lock.yaml; then
    pnpm install --no-frozen-lockfile --prefer-offline 2>&1 | tail -2 || { FAIL="pnpm install 失败"; rollback; }
  fi
  rm -rf dist.new
  if ! VITE_BUILD_OUT_DIR=dist.new pnpm exec vite build > "$JDY2_LOG/vite-build.log" 2>&1 || [[ ! -f dist.new/index.html ]]; then
    FAIL="vite build 失败（$JDY2_LOG/vite-build.log）"; rollback
  fi
  # 产物是公开文件：里面出现 jdy2.conf 的口令 / 密钥就不切换（和 05-frontend.sh 同一个检查）
  # 产物检查没过：只是「新前端不上线」，线上旧前端原样保留。不走整轮回退——回退会把后端也退回去，
  # 当晚跑过迁移的话还要删库恢复，为一条前端检查（而且可能是误报）付这个代价不值。
  # 前端源码退回旧提交，这样明晚还会当成「有新提交」重新构建一次。
  FE_HELD=""
  if ! dist_secret_scan dist.new >> "$JDY2_LOG/vite-build.log" 2>&1; then FE_HELD="前端产物里出现了密钥（jdy2.conf 或 .env 里键名以 PASS / SECRET / TOKEN 结尾的值）"
  elif ! dist_audit_check dist.new >> "$JDY2_LOG/vite-build.log" 2>&1; then FE_HELD="前端产物没过审计检查"; fi
  if [[ -n "$FE_HELD" ]]; then
    rm -rf dist.new
    git reset -q --hard "$OLD_FE"; apply_overlay frontend || true
    say "!!! $FE_HELD（$JDY2_LOG/vite-build.log 末尾写了是哪个键）：新前端没有切换，线上仍是旧前端；后端更新保留。需要人看一下"
  else
    rm -rf dist.prev; [[ -d dist ]] && mv dist dist.prev; mv dist.new dist; chmod -R a+rX,go-w dist
    say "前端 OK（$(find dist -type f | wc -l) 个文件）"
  fi
fi

# ---- 5. final check -----------------------------------------------------------
health_frontend || rollback
health_backend  || rollback
rm -rf "$JDY2_FE/dist.prev" "$JDY2_FE/dist.bad"
# 更新过程中 root 跑的 composer / artisan / 构建会留下属主、权限不对的文件，最后统一归位
if [[ -f "$JDY2_BIN/harden.sh" ]]; then
  bash "$JDY2_BIN/harden.sh" > "$JDY2_LOG/harden.log" 2>&1 || say "注意：harden.sh 没跑完（见 $JDY2_LOG/harden.log），权限可能没归位"
fi
if [[ -n "${FE_HELD:-}" ]]; then
  say "========== jdy2 update 部分完成：后端 ${NEW_BE:0:7} 已更新，前端没有切换（$FE_HELD）"
  exit 2
fi
say "========== jdy2 update OK  newcube=${NEW_BE:0:7}  vueweb=${NEW_FE:0:7}"
