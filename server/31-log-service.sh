#!/usr/bin/env bash
# 31：日志中心微服务 log-service（平台后台第一波 W1；契约 product/22 D2 / D4 / D5 / D8，设计 product/admin-plan/A3 LG0–LG3）
#     —— /opt/jdy2/log-service、库 jdy2_log、池 jdy2-log、127.0.0.1:9231、定时任务 /etc/cron.d/jdy2-log。幂等，可反复跑。
#     库账号（X1 / 契约 product/23 E4 起拆成三个，都只对 localhost / 127.0.0.1）：
#       · jdy2_log         运行账号，**只追加**：本库 SELECT / INSERT，外加 sync_cursors 一张表的 UPDATE（汇聚器游标）。没有 ALTER / CREATE / UPDATE / DELETE / DROP。
#       · jdy2_log_ddl     迁移和补月分区用（SELECT / INSERT / CREATE / ALTER / INDEX / REFERENCES），口令只在 jdy2.conf，只由 root 跑的本脚本用；
#                          每天的补分区、归档后 DROP PARTITION、过期清理由 root 的 34-log-digest.sh maint 直接用 MySQL root 做。
#       · jdy2_log_reader  LG4 汇聚器只读账号：只对 log-service/ops/sync-sources.json 白名单里的表和列有 SELECT（由 34 maint grants 逐表逐列授权）。
#     用法：bash 31-log-service.sh             整套
#           bash 31-log-service.sh --dry-run   什么都不写，只列出会做什么（口令只报有没有，不打印值；生成的文件渲染到 /tmp 比差异）
#           bash 31-log-service.sh selftest    只做第 9 节的健康检查和自检（不改任何东西）
#           bash 31-log-service.sh issue-token <来源名>   给一个写日志的服务发专属口令（E4：口令与来源绑定）：jdy2.conf 加 JDY2_LOG_TOKEN_<来源>，
#                                              log-service 登记它的 sha256；随后把那个服务脚本里的 LOG_INTERNAL_TOKEN 改用这个键并重跑它
#     前置：代码已同步（sync-src.sh log-service + packages）；04-fpm-nginx.sh 已按含 jdy2_main 日志格式的新版跑过。
#     之后：apply-overlay.sh backend（网关 Jdy2AuditTap / Jdy2LogSpool / jdy2:log-flush）；32 custops 等用 jdy-log-client 的服务重跑各自脚本（读口令）。
#
#     口令（jdy2.conf，只生成一次，不打印）：
#       · JDY2_LOG_INTERNAL_TOKEN  共享写口令（W1）。X1 起只在 JDY2_LOG_SHARED_TOKEN_MODE=compat（默认，过渡期）有效，且不能自称 gateway、log-*、sync.*
#                                  或任何已有专属口令的来源；各服务换成专属口令后设 off。
#       · JDY2_LOG_TOKEN_<来源>     来源专属写口令（E4）：本脚本自动生成 GATEWAY（网关 .env 的 LOG_INTERNAL_TOKEN）和 LOG_DIGEST（root 的 34-log-digest），
#                                  其他来源用 issue-token 发。log-service .env 的 LOG_SOURCE_TOKENS 只存「来源:sha256」，不存原值。
#       · JDY2_LOG_DDL_DB_PASS / JDY2_LOG_READER_DB_PASS  上面两个账号的库口令
#       · JDY2_LOG_GATEWAY_TOKEN   网关 → log-service 平台端查询（X-Log-Gateway-Token）。网关转发是第二波（LG6），本波只写 log-service 这一侧。
#       · JDY2_LOG_HASH_KEY        登录日志账号 HMAC（log-service 与网关同值，按账号查登录日志用）
#       · JDY2_LOG_DB_PASS
#     开关：JDY2_LOG_CENTER_ENABLED（D8，默认 true）→ 网关 .env LOG_CENTER_ENABLED（false = 网关不采集；已有 spool 照样投递）。
#     顺带做的（A3 LG0）：
#       · 网关 .env：ATOMIC_LOG_URL、LOG_INTERNAL_TOKEN、LOG_HASH_KEY、LOG_CENTER_ENABLED（网关不开 config:cache，改完下一个请求就生效）；
#       · /etc/logrotate.d/jdy2-logs：/opt/jdy2/logs/*.log 每天轮转、留 30 份、压缩（copytruncate：cron 都是 >> 追加写）；
#       · /etc/logrotate.d/jdy2-php-fpm：补上周期（每天、留 14 份、压缩），其余照旧。
#     只写 /opt/jdy2/**、/etc/php-fpm.d/jdy2-log.conf、/etc/nginx/conf.d/jdy2-log.conf、/etc/cron.d/jdy2-log、/etc/logrotate.d/jdy2-{logs,php-fpm}。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=all
ISSUE_NAME=
while (( $# )); do
  case "$1" in
    --dry-run) MKT_DRY=1 ;;
    selftest) MODE=selftest ;;
    issue-token) MODE=issue; ISSUE_NAME=${2:-}; shift || true ;;
    *) die "用法：$0 [--dry-run | selftest | issue-token <来源名>]" ;;
  esac
  shift
done
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

LG_ROOT=$JDY2_ROOT/log-service
LG_PORT=${JDY2_LOG_PORT:-9231}
LG_DB=${DB_PREFIX}log
LG_DB_USER=jdy2_log
LG_DB_DDL=jdy2_log_ddl
LG_DB_READER=jdy2_log_reader
LG_NAME=log
GW_ROOT=$JDY2_BE/backend
GW_ENV=$GW_ROOT/.env
guard_path "$LG_ROOT"; guard_db "$LG_DB"
[[ "$LG_PORT" =~ ^92[0-9][0-9]$ ]] || die "JDY2_LOG_PORT 只能用 92xx，现在是 $LG_PORT"
if [[ ! -f "$LG_ROOT/artisan" ]]; then
  if (( MKT_DRY )); then warn "[dry-run] 缺 $LG_ROOT（真跑前先 sync-src.sh log-service）；下面按「全新部署」列计划"
  else die "缺 $LG_ROOT（先 sync-src.sh log-service）"; fi
fi
# composer.json 的 autoload-dev 指向 ../packages/jdy-log-client（只有测试用）；--no-dev 安装不需要它，但缺了要提醒一下
[[ -d "$JDY2_ROOT/packages/jdy-log-client" ]] || warn "缺 $JDY2_ROOT/packages/jdy-log-client（sync-src.sh packages）：log-service 不受影响，用客户端的服务（custops）装不上"

curl_tok() {   # curl_tok <头名> <口令> <其余 curl 参数...>：输出状态码；口令只进 600 临时文件。X-Service-Name 取 $LG_SVC（默认 deploy-selftest）
  local name=$1 tok=$2 hdr code; shift 2
  hdr=$(umask 077 && mktemp /run/jdy2-log-hdr.XXXXXX) || { echo 000; return 0; }
  printf '%s: %s\nX-Service-Name: %s\nAccept: application/json\n' "$name" "$tok" "${LG_SVC:-deploy-selftest}" > "$hdr"
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H @"$hdr" "$@" || true)
  rm -f "$hdr"; echo "${code:-000}"
}

# 来源专属口令（E4）：jdy2.conf 里每个 JDY2_LOG_TOKEN_<来源> → 「来源名:sha256」，逗号连起来给 log-service 的 LOG_SOURCE_TOKENS。
# 来源名 = 后缀转小写、_ 换 -（LOG_DIGEST → log-digest）。只输出 sha256，口令原值只经 printf 内建进 sha256sum 的标准输入。
source_tokens_env() {
  local k name v h out=()
  while IFS= read -r k; do
    v=${!k:-}; [[ -n "$v" ]] || continue
    name=$(printf '%s' "${k#JDY2_LOG_TOKEN_}" | tr 'A-Z_' 'a-z-')
    [[ "$name" =~ ^[a-z0-9][a-z0-9-]{1,47}$ ]] || { warn "忽略来源名不合法的键 $k"; continue; }
    h=$(printf '%s' "$v" | sha256sum | awk '{print $1}')
    out+=("$name:$h")
  done < <(compgen -v | grep -E '^JDY2_LOG_TOKEN_[A-Z0-9_]+$' | sort)
  local IFS=,; printf '%s' "${out[*]}"
}
env_get() {   # env_get <文件> <键>：把 .env 里最后一个 KEY= 的值放进 ENV_GOT（不打印）
  local line; ENV_GOT=""
  [[ -f "$1" ]] || return 1
  while IFS= read -r line || [[ -n "$line" ]]; do [[ "$line" == "$2="* ]] && ENV_GOT=${line#*=}; done < "$1"
  ENV_GOT=${ENV_GOT%\"}; ENV_GOT=${ENV_GOT#\"}
}
# 用 DDL 账号跑 artisan（迁移 / 补分区）：口令只进这个子 shell 的环境（root 进程）；APP_CONFIG_CACHE 指向不存在的文件 = 不用已缓存的配置；
# 日志走 stderr（不在 storage/logs 里留 root 属主的文件）。跑完不缓存这套配置（后面的 config:cache 在子 shell 外、用运行账号）。
ddl_artisan() {
  ( export DB_USERNAME="$LG_DB_DDL" DB_PASSWORD="$JDY2_LOG_DDL_DB_PASS" APP_CONFIG_CACHE="/run/jdy2-log-nocache-$$.php" LOG_CHANNEL=stderr
    artisan "$LG_ROOT" "$@" )
}

# ---- 9. 健康 + 自检（selftest 只跑这一节）-------------------------------------------------------------
selftest() {
  local rc=0 code h
  h=$(curl -s -m 10 "http://127.0.0.1:$LG_PORT/health" || true)
  code=$(http_code "http://127.0.0.1:$LG_PORT/health")
  log "健康：/health=$code $(printf '%s' "$h" | grep -oE '"(status|db)":[^,]*' | tr '\n' ' ')"
  [[ "$code" == 200 ]] || { warn "/health 不是 200"; rc=1; }
  printf '%s' "$h" | grep -q '"internal_token_configured":true' || { warn "log-service 没配 LOG_INTERNAL_TOKEN"; rc=1; }
  # 带专属口令 + 空批次：应为 422 LOG_BATCH_INVALID（口令对、且不往库里写任何东西）
  code=$(LG_SVC=log-digest curl_tok X-Log-Internal-Token "${JDY2_LOG_TOKEN_LOG_DIGEST:-}" -X POST -H 'Content-Type: application/json' --data-binary '{"records":[]}' \
    "http://127.0.0.1:$LG_PORT/api/v1/internal/log/ingest")
  log "自检：写入口带 log-digest 专属口令、空批次（应为 422）：$code"
  [[ "$code" == 422 ]] || { warn "写入口带专属口令不是 422（LOG_SOURCE_TOKENS 没登记？）"; rc=1; }
  # E4：专属口令冒充别的来源 → 403；共享口令自称 gateway → 403（compat 模式下）/ 共享口令被关掉时一律 403
  code=$(LG_SVC=gateway curl_tok X-Log-Internal-Token "${JDY2_LOG_TOKEN_LOG_DIGEST:-}" -X POST -H 'Content-Type: application/json' --data-binary '{"records":[]}' \
    "http://127.0.0.1:$LG_PORT/api/v1/internal/log/ingest")
  log "自检：log-digest 的口令自称 gateway（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "专属口令能冒充别的来源"; rc=1; }
  code=$(LG_SVC=gateway curl_tok X-Log-Internal-Token "$JDY2_LOG_INTERNAL_TOKEN" -X POST -H 'Content-Type: application/json' --data-binary '{"records":[]}' \
    "http://127.0.0.1:$LG_PORT/api/v1/internal/log/ingest")
  log "自检：共享口令自称 gateway（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "共享口令能冒充 gateway"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -X POST -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'X-Service-Name: deploy-selftest' \
    --data-binary '{"records":[]}' "http://127.0.0.1:$LG_PORT/api/v1/internal/log/ingest" || true)
  log "自检：写入口不带口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带口令的写入口不是 403"; rc=1; }
  code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H 'Accept: application/json' -H 'X-Platform-Admin: 1' -H 'X-User-Id: 1' \
    "http://127.0.0.1:$LG_PORT/api/v1/log/admin/audit" || true)
  log "自检：平台端查询不带网关口令（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "不带网关口令的查询不是 403"; rc=1; }
  code=$(curl_tok X-Log-Gateway-Token "$JDY2_LOG_GATEWAY_TOKEN" -H 'X-Platform-Admin: 0' -H 'X-User-Id: 1' "http://127.0.0.1:$LG_PORT/api/v1/log/admin/audit")
  log "自检：带网关口令但 X-Platform-Admin: 0（应为 403）：$code"
  [[ "$code" == 403 ]] || { warn "非平台管理员能查日志"; rc=1; }
  # 只追加（E4）：运行账号库级只能有 SELECT / INSERT，表级只能有 sync_cursors 的 UPDATE（只比权限名，不碰口令）
  local bad tbad
  bad=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$LG_DB_USER''@%' AND privilege_type NOT IN ('SELECT','INSERT')" 2>/dev/null || echo '?')
  tbad=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.table_privileges WHERE grantee LIKE '''$LG_DB_USER''@%' AND NOT (table_name='sync_cursors' AND privilege_type='UPDATE')" 2>/dev/null || echo '?')
  if [[ "$bad" == 0 && "$tbad" == 0 ]]; then log "自检：$LG_DB_USER 只有 SELECT / INSERT（+ sync_cursors 的 UPDATE），没有 ALTER / UPDATE / DELETE / DROP，OK"
  else warn "自检：$LG_DB_USER 有不该有的权限（库级 $bad 项、表级 $tbad 项）"; rc=1; fi
  bad=$(mysql_root -N -e "SELECT (SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$LG_DB_READER''@%') + (SELECT COUNT(*) FROM information_schema.table_privileges WHERE grantee LIKE '''$LG_DB_READER''@%') + (SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee LIKE '''$LG_DB_READER''@%' AND privilege_type <> 'USAGE') + (SELECT COUNT(*) FROM information_schema.column_privileges WHERE grantee LIKE '''$LG_DB_READER''@%' AND privilege_type <> 'SELECT')" 2>/dev/null || echo '?')
  if [[ "$bad" == 0 ]]; then log "自检：$LG_DB_READER 只有逐列 SELECT（$(mysql_root -N -e "SELECT COUNT(DISTINCT table_schema, table_name) FROM information_schema.column_privileges WHERE grantee LIKE '''$LG_DB_READER''@%'" 2>/dev/null || echo '?') 张表），OK"
  else warn "自检：$LG_DB_READER 有库级 / 表级 / 全局权限（$bad 项），应只有逐列 SELECT"; rc=1; fi
  if [[ -f "$GW_ENV" ]]; then
    # E4：网关用自己的专属口令；它的 sha256 必须作为 gateway 登记在 log-service 的 LOG_SOURCE_TOKENS 里
    env_get "$GW_ENV" LOG_INTERNAL_TOKEN; local gwh=""; [[ -n "$ENV_GOT" ]] && gwh=$(printf '%s' "$ENV_GOT" | sha256sum | awk '{print $1}'); ENV_GOT=""
    env_get "$LG_ROOT/.env" LOG_SOURCE_TOKENS
    if [[ -n "$gwh" && ",$ENV_GOT," == *",gateway:$gwh,"* ]]; then log "自检：网关的 LOG_INTERNAL_TOKEN 是登记过的 gateway 专属口令，OK"
    else warn "自检：网关的 LOG_INTERNAL_TOKEN 不是登记的 gateway 专属口令（网关审计投不进来；重跑本脚本）"; rc=1; fi
    env_same LOG_GATEWAY_TOKEN "$LG_ROOT/.env" "$GW_ENV" && log "自检：网关与 log-service 的 LOG_GATEWAY_TOKEN 一致，OK" || { warn "自检：网关与 log-service 的 LOG_GATEWAY_TOKEN 不一致或为空（日志中心菜单不下发、查询 503；重跑本脚本）"; rc=1; }   # jdy2-admin: FD4（X2）
    env_same LOG_HASH_KEY "$LG_ROOT/.env" "$GW_ENV" && log "自检：网关与 log-service 的 LOG_HASH_KEY 一致，OK" || { warn "自检：网关与 log-service 的 LOG_HASH_KEY 不一致或为空（按账号查登录日志查不到）"; rc=1; }
  fi
  log "对外端口上不应该有 $LG_PORT：$(ss -ltn 2>/dev/null | grep -E ":$LG_PORT\b" | awk '{print $4}' | tr '\n' ' ')"
  if [[ -f /etc/cron.d/jdy2-log ]]; then log "定时任务：已装（$(grep -cE '^[^#A-Z]' /etc/cron.d/jdy2-log) 条）；cron 服务=$(cron_service || echo 未运行)"
  else warn "没有 /etc/cron.d/jdy2-log（网关 spool 不会投递、分区不会补建）"; rc=1; fi
  local spool="$GW_ROOT/storage/app/jdy2-log-spool" n=0
  [[ -d "$spool" ]] && n=$(find "$spool" -maxdepth 1 -name 'log-*.jsonl' -mmin +5 2>/dev/null | wc -l)
  (( n == 0 )) && log "网关 spool：没有积压" || warn "网关 spool 有 $n 个超过 5 分钟没投出去的文件（看 $JDY2_LOG/log-flush.log）"
  return $rc
}
if [[ "$MODE" == selftest ]]; then
  [[ -n "${JDY2_LOG_INTERNAL_TOKEN:-}" && -n "${JDY2_LOG_GATEWAY_TOKEN:-}" && -n "${JDY2_LOG_TOKEN_LOG_DIGEST:-}" ]] || die "jdy2.conf 里没有 log 的口令（先整套跑一遍）"
  if selftest; then echo JDY2_31_SELFTEST_OK; exit 0; else die "自检没过（见上）"; fi
fi
if [[ "$MODE" == issue ]]; then
  [[ "$ISSUE_NAME" =~ ^[a-z0-9][a-z0-9-]{1,40}$ ]] || die "来源名只能是小写字母数字和 -（2–41 位），例如 custops、ai、page"
  case "$ISSUE_NAME" in gateway|log-*|sync*) die "$ISSUE_NAME 是保留名（gateway / log-digest 的口令由本脚本整套跑时自动生成）" ;; esac
  [[ -f "$LG_ROOT/.env" ]] || die "log-service 还没装（先整套跑一遍）"
  key="JDY2_LOG_TOKEN_$(printf '%s' "$ISSUE_NAME" | tr 'a-z-' 'A-Z_')"
  ensure_conf_secret "$key" 32
  chmod 600 "$JDY2_CONF"; load_conf
  set_env "$LG_ROOT/.env" LOG_SOURCE_TOKENS "$(source_tokens_env)"
  artisan "$LG_ROOT" config:cache >/dev/null || die "config:cache 失败"
  chown -R $RUN_USER:$RUN_GROUP "$LG_ROOT/bootstrap/cache"; fix_runtime_perms "$LG_ROOT"
  log "来源 $ISSUE_NAME 的专属口令已登记（jdy2.conf 键 $key；值不打印）。"
  log "下一步：把 $ISSUE_NAME 部署脚本里写 LOG_INTERNAL_TOKEN 的那行改成 \${$key:-\${JDY2_LOG_INTERNAL_TOKEN:-}} 并重跑它。"
  log "在那之前它用共享口令自称 $ISSUE_NAME 会被拒（403，日志留在它自己的 outbox 里退避重投，重跑后自动补上，不丢）。"
  echo JDY2_31_ISSUE_DONE
  exit 0
fi
mkt_dry_init 31

# ---- 0. jdy2.conf：端口、口令、库口令、开关 -------------------------------------------------------------
if ! grep -qE '^JDY2_LOG_PORT=' "$JDY2_CONF"; then
  if (( MKT_DRY )); then log "[dry-run] jdy2.conf：会追加 JDY2_LOG_PORT=$LG_PORT"; else printf 'JDY2_LOG_PORT=%s\n' "$LG_PORT" >> "$JDY2_CONF"; fi
fi
mkt_conf_secret JDY2_LOG_INTERNAL_TOKEN 32
mkt_conf_secret JDY2_LOG_GATEWAY_TOKEN 32
mkt_conf_secret JDY2_LOG_HASH_KEY 32
mkt_conf_secret JDY2_LOG_DB_PASS 24
mkt_conf_secret JDY2_LOG_DDL_DB_PASS 24
mkt_conf_secret JDY2_LOG_READER_DB_PASS 24
mkt_conf_secret JDY2_LOG_TOKEN_GATEWAY 32
mkt_conf_secret JDY2_LOG_TOKEN_LOG_DIGEST 32
mkt_conf_default JDY2_LOG_CENTER_ENABLED true
mkt_conf_default JDY2_LOG_SHARED_TOKEN_MODE compat
mkt_conf_default JDY2_LOG_SYNC_ENABLED true
(( MKT_DRY )) || { chmod 600 "$JDY2_CONF"; load_conf; }
case "$JDY2_LOG_CENTER_ENABLED" in true|false) ;; *) die "JDY2_LOG_CENTER_ENABLED 只能是 true 或 false（现在是 $JDY2_LOG_CENTER_ENABLED）" ;; esac
case "$JDY2_LOG_SHARED_TOKEN_MODE" in compat|off) ;; *) die "JDY2_LOG_SHARED_TOKEN_MODE 只能是 compat 或 off（现在是 $JDY2_LOG_SHARED_TOKEN_MODE）" ;; esac
case "$JDY2_LOG_SYNC_ENABLED" in true|false) ;; *) die "JDY2_LOG_SYNC_ENABLED 只能是 true 或 false" ;; esac
# jdy2-admin: FD4：共享口令关掉（off）之前，用 jdy-log-client 写日志的服务都要先有专属口令（issue-token），否则它们的审计投不进来（留在各自 outbox 退避重投）
if [[ "$JDY2_LOG_SHARED_TOKEN_MODE" == off ]]; then
  for _s in CUSTOPS AI PAGE SURVEY; do _k=JDY2_LOG_TOKEN_$_s; [[ -n "${!_k:-}" ]] || warn "JDY2_LOG_SHARED_TOKEN_MODE=off，但 jdy2.conf 没有 $_k：先 issue-token $(printf %s "$_s" | tr A-Z a-z) 并重跑那个服务的脚本"; done
  # jdy2-admin: FD5：第三波 ops-service（36）也用 jdy-log-client 写审计
  [[ ! -f "$JDY2_ROOT/ops-service/artisan" || -n "${JDY2_LOG_TOKEN_OPS:-}" ]] || warn "JDY2_LOG_SHARED_TOKEN_MODE=off，但 jdy2.conf 没有 JDY2_LOG_TOKEN_OPS：先 issue-token ops 并重跑 36-ops-service.sh"
  unset _s _k
fi
# 所有写口令两两不同，也不能和查询口令 / 别的服务口令相同（只在 bash 里比，不打印）
_lg_toks=(JDY2_LOG_INTERNAL_TOKEN JDY2_LOG_GATEWAY_TOKEN $(compgen -v | grep -E '^JDY2_LOG_TOKEN_[A-Z0-9_]+$' | sort))
for ((_i = 0; _i < ${#_lg_toks[@]}; _i++)); do
  for ((_j = _i + 1; _j < ${#_lg_toks[@]}; _j++)); do
    [[ -z "${!_lg_toks[_i]:-}" || "${!_lg_toks[_i]}" != "${!_lg_toks[_j]:-}" ]] || die "${_lg_toks[_i]} 和 ${_lg_toks[_j]} 不能相同"
  done
done
unset _lg_toks _i _j
[[ "$JDY2_LOG_INTERNAL_TOKEN" != "$JDY2_LOG_GATEWAY_TOKEN" ]] || die "JDY2_LOG_INTERNAL_TOKEN 和 JDY2_LOG_GATEWAY_TOKEN 不能相同"
for o in JDY2_INTERNAL_SERVICE_TOKEN JDY2_BILLING_INTERNAL_TOKEN JDY2_PARTNER_INTERNAL_TOKEN JDY2_MARKET_INTERNAL_TOKEN JDY2_CUSTOPS_GATEWAY_TOKEN; do
  for k in JDY2_LOG_INTERNAL_TOKEN JDY2_LOG_GATEWAY_TOKEN; do
    [[ -z "${!o:-}" || "${!k}" != "${!o}" ]] || die "$k 不能和 $o 相同"
  done
done

# ---- 1. 数据库 + 三个账号（E4：运行账号收回 ALTER / CREATE）---------------------------------------------------
# 运行账号 jdy2_log：写日志只要 INSERT、查询只要 SELECT，外加汇聚器游标表 sync_cursors 的 UPDATE（第 3 节迁移建表后再授）。
#   没有 CREATE / ALTER / UPDATE / DELETE / DROP：哪怕 log-service 被攻破，也改不了表结构、改不了删不掉已经落库的日志。
# DDL 账号 jdy2_log_ddl：只给本脚本跑迁移 / 补分区用（口令只在 jdy2.conf，不进任何 .env）。
# 只读账号 jdy2_log_reader：这里只建账号、设口令、清掉库级 / 全局权限；逐表逐列的 SELECT 由 34-log-digest.sh maint grants 按白名单授。
if (( MKT_DRY )); then
  log "[dry-run] 库 $LG_DB：$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$LG_DB'" | sed 's/^1$/已有/;s/^0$/没有 → 会建/')"
  for u in "$LG_DB_USER" "$LG_DB_DDL" "$LG_DB_READER"; do
    log "[dry-run] 账号 $u：$(mysql_root -N -e "SELECT IFNULL(GROUP_CONCAT(CONCAT(user,'@',host)),'没有 → 会建') FROM mysql.user WHERE user='$u'" || echo '?')"
  done
  log "[dry-run] 会：$LG_DB_USER REVOKE ALL → GRANT SELECT, INSERT（迁移后 + sync_cursors UPDATE）；$LG_DB_DDL 只对本库 DDL；$LG_DB_READER 清库级 / 全局权限（列权限由 34 管）"
  log "[dry-run] $LG_DB_USER 现有库级权限：$(mysql_root -N -e "SELECT IFNULL(GROUP_CONCAT(DISTINCT privilege_type),'无') FROM information_schema.schema_privileges WHERE grantee LIKE '''$LG_DB_USER''@%'" || echo '?')"
else
  mysql_root <<SQL || die "建库 / 建账号失败"
CREATE DATABASE IF NOT EXISTS \`$LG_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$LG_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_LOG_DB_PASS';
CREATE USER IF NOT EXISTS '$LG_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_LOG_DB_PASS';
ALTER USER '$LG_DB_USER'@'localhost' IDENTIFIED BY '$JDY2_LOG_DB_PASS';
ALTER USER '$LG_DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_LOG_DB_PASS';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$LG_DB_USER'@'localhost';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$LG_DB_USER'@'127.0.0.1';
GRANT SELECT, INSERT ON \`$LG_DB\`.* TO '$LG_DB_USER'@'localhost';
GRANT SELECT, INSERT ON \`$LG_DB\`.* TO '$LG_DB_USER'@'127.0.0.1';
CREATE USER IF NOT EXISTS '$LG_DB_DDL'@'localhost' IDENTIFIED BY '$JDY2_LOG_DDL_DB_PASS';
CREATE USER IF NOT EXISTS '$LG_DB_DDL'@'127.0.0.1' IDENTIFIED BY '$JDY2_LOG_DDL_DB_PASS';
ALTER USER '$LG_DB_DDL'@'localhost' IDENTIFIED BY '$JDY2_LOG_DDL_DB_PASS';
ALTER USER '$LG_DB_DDL'@'127.0.0.1' IDENTIFIED BY '$JDY2_LOG_DDL_DB_PASS';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$LG_DB_DDL'@'localhost';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$LG_DB_DDL'@'127.0.0.1';
GRANT SELECT, INSERT, CREATE, ALTER, INDEX, REFERENCES ON \`$LG_DB\`.* TO '$LG_DB_DDL'@'localhost';
GRANT SELECT, INSERT, CREATE, ALTER, INDEX, REFERENCES ON \`$LG_DB\`.* TO '$LG_DB_DDL'@'127.0.0.1';
CREATE USER IF NOT EXISTS '$LG_DB_READER'@'localhost' IDENTIFIED BY '$JDY2_LOG_READER_DB_PASS';
CREATE USER IF NOT EXISTS '$LG_DB_READER'@'127.0.0.1' IDENTIFIED BY '$JDY2_LOG_READER_DB_PASS';
ALTER USER '$LG_DB_READER'@'localhost' IDENTIFIED BY '$JDY2_LOG_READER_DB_PASS';
ALTER USER '$LG_DB_READER'@'127.0.0.1' IDENTIFIED BY '$JDY2_LOG_READER_DB_PASS';
FLUSH PRIVILEGES;
SQL
  # jdy2-multihost: 多机时给内网来源补同样的三个账号（单机什么都不做），授权和上面逐条对应；只读账号照样不给库级权限
  db_grant_extra_hosts "$LG_DB_USER" "$JDY2_LOG_DB_PASS" \
    "REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$LG_DB_USER'@'@HOST@'" \
    "GRANT SELECT, INSERT ON \`$LG_DB\`.* TO '$LG_DB_USER'@'@HOST@'" || die "给内网来源建 $LG_DB_USER 账号失败"
  db_grant_extra_hosts "$LG_DB_DDL" "$JDY2_LOG_DDL_DB_PASS" \
    "REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$LG_DB_DDL'@'@HOST@'" \
    "GRANT SELECT, INSERT, CREATE, ALTER, INDEX, REFERENCES ON \`$LG_DB\`.* TO '$LG_DB_DDL'@'@HOST@'" || die "给内网来源建 $LG_DB_DDL 账号失败"
  db_grant_extra_hosts "$LG_DB_READER" "$JDY2_LOG_READER_DB_PASS" "FLUSH PRIVILEGES" || die "给内网来源建 $LG_DB_READER 账号失败"
  # 只读账号：库级 / 全局权限一律收回（列级 SELECT 留给 34 maint grants 按白名单精确对齐）
  while IFS=$'\t' read -r g sch priv; do
    [[ -n "$g" ]] || continue
    if [[ "$sch" == '*' ]]; then mysql_root -e "REVOKE $priv ON *.* FROM $g" || die "收回 $LG_DB_READER 全局权限失败"
    else mysql_root -e "REVOKE $priv ON \`$sch\`.* FROM $g" || die "收回 $LG_DB_READER 库级权限失败"; fi
  done < <(mysql_root -N -e "SELECT grantee, table_schema, privilege_type FROM information_schema.schema_privileges WHERE grantee LIKE '''$LG_DB_READER''@%' UNION ALL SELECT grantee, '*', privilege_type FROM information_schema.user_privileges WHERE grantee LIKE '''$LG_DB_READER''@%' AND privilege_type <> 'USAGE'")
  for u in "$LG_DB_USER" "$LG_DB_DDL"; do
    others=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$u''@%' AND table_schema <> '$LG_DB'" || echo '?')
    globals=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.user_privileges WHERE grantee LIKE '''$u''@%' AND privilege_type <> 'USAGE'" || echo '?')
    [[ "$others" == 0 && "$globals" == 0 ]] || die "账号权限超出预期（$u 别的库 $others 项、全局 $globals 项），先查清楚"
  done
  extra=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee LIKE '''$LG_DB_USER''@%' AND privilege_type NOT IN ('SELECT','INSERT')" || echo '?')
  [[ "$extra" == 0 ]] || die "$LG_DB_USER 库级多出 $extra 项权限"
  log "库 $LG_DB；账号 $LG_DB_USER（SELECT / INSERT）、$LG_DB_DDL（本库 DDL，只给部署脚本）、$LG_DB_READER（列级只读，34 授权）就绪"
fi

# ---- 2. log-service .env --------------------------------------------------------------------------
f="$LG_ROOT/.env"
if [[ ! -f "$f" ]] && (( ! MKT_DRY )); then
  if [[ -f "$LG_ROOT/.env.example" ]]; then cp "$LG_ROOT/.env.example" "$f"; else warn "没有 .env.example，从空文件开始"; : > "$f"; fi
fi
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }     # 先收紧再写口令
mkt_env "$f" APP_NAME jdy2-log
mkt_env "$f" APP_ENV production
mkt_env "$f" APP_DEBUG false
mkt_env "$f" APP_TIMEZONE UTC                  # D5：存 UTC，查询按 LOG_DISPLAY_TIMEZONE 展示
mkt_env "$f" APP_URL "http://127.0.0.1:$LG_PORT"
mkt_env "$f" LOG_CHANNEL daily
mkt_env "$f" LOG_LEVEL info
mkt_env "$f" LOG_DAILY_DAYS 30
mkt_env "$f" DB_CONNECTION mysql
mkt_env "$f" DB_HOST "$(db_host)"
mkt_env "$f" DB_PORT 3306
mkt_env "$f" DB_DATABASE "$LG_DB"
mkt_env "$f" DB_USERNAME "$LG_DB_USER"
mkt_env "$f" DB_PASSWORD "$JDY2_LOG_DB_PASS"
mkt_env "$f" CACHE_STORE file                  # 限流计数走文件：运行账号没有 UPDATE / DELETE，不能用 database 缓存
cache_env "$f" log   # jdy2-multihost: 放代码的机器不止一台时缓存改到共用的 Redis；单机什么都不做
mkt_env "$f" SESSION_DRIVER array
mkt_env "$f" QUEUE_CONNECTION sync
mkt_env "$f" FILESYSTEM_DISK local
mkt_env "$f" LOG_INTERNAL_TOKEN "$JDY2_LOG_INTERNAL_TOKEN"
mkt_env "$f" LOG_GATEWAY_TOKEN "$JDY2_LOG_GATEWAY_TOKEN"
mkt_env "$f" LOG_HASH_KEY "$JDY2_LOG_HASH_KEY"
mkt_env "$f" LOG_DISPLAY_TIMEZONE Asia/Shanghai
# X1（E4）：来源专属口令只登记 sha256；共享口令模式
mkt_env "$f" LOG_SOURCE_TOKENS "$(source_tokens_env)"
mkt_env "$f" LOG_SHARED_TOKEN_MODE "$JDY2_LOG_SHARED_TOKEN_MODE"
# X1（LG4）：汇聚器只读账号（逐列 SELECT，由 34 maint grants 授权）；LG5 快照目录；LG8 分区改由 root 维护
mkt_env "$f" LOG_READER_DB_USERNAME "$LG_DB_READER"
mkt_env "$f" LOG_READER_DB_PASSWORD "$JDY2_LOG_READER_DB_PASS"
mkt_env "$f" LOG_SYNC_ENABLED "$JDY2_LOG_SYNC_ENABLED"
mkt_env "$f" LOG_TAIL_DIR "$JDY2_ROOT/run/logtail"
mkt_env "$f" LOG_PARTITIONS_IN_APP false
for k in LOG_PARTITION_MONTHS_AHEAD LOG_BF_WINDOW_MINUTES LOG_BF_IP_THRESHOLD LOG_BF_ACCOUNT_THRESHOLD; do
  v="JDY2_$k"; [[ -n "${!v:-}" ]] && mkt_env "$f" "$k" "${!v}"
done
(( MKT_DRY )) || { chmod 640 "$f"; chown root:$RUN_GROUP "$f"; }
log ".env $( (( MKT_DRY )) && echo 已核对 || echo 已写)"

# ---- 3. composer / key / migrate（建表 + 月分区）/ config:cache -------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行：composer install --no-dev；APP_KEY 没有就 key:generate；optimize:clear；migrate --force（含月分区）；log:partitions；config:cache"
  if [[ -f "$f" && -d "$LG_ROOT/vendor" ]]; then
    pend=$(artisan "$LG_ROOT" migrate:status 2>/dev/null | grep -c 'Pending' || true)
    log "[dry-run] 待执行迁移：${pend:-?} 个（按现有 .env 查；库还没建时查不到）"
  fi
else
  mkdir -p "$LG_ROOT/storage/logs" "$LG_ROOT/storage/app/private" "$LG_ROOT/storage/framework/"{cache/data,sessions,views} "$LG_ROOT/bootstrap/cache"
  log "composer install"
  if ! (cd "$LG_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
    composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
    (cd "$LG_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
  fi
  (cd "$LG_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
  chown -R $RUN_USER:$RUN_GROUP "$LG_ROOT/storage" "$LG_ROOT/bootstrap/cache"
  chmod -R u+rwX,g+rwX "$LG_ROOT/storage" "$LG_ROOT/bootstrap/cache"
  if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$LG_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
  artisan "$LG_ROOT" optimize:clear >/dev/null
  # 迁移 / 补分区用 DDL 账号（运行账号已没有 CREATE / ALTER）
  ddl_artisan migrate --force > "$JDY2_LOG/migrate-log.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-log.log"; die "log-service migrate 失败"; }
  log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-log.log" || true) 个已执行"
  ddl_artisan log:partitions > "$JDY2_LOG/log-partitions.log" 2>&1 || { tail -10 "$JDY2_LOG/log-partitions.log"; die "log:partitions 失败"; }
  log "月分区：$(tail -1 "$JDY2_LOG/log-partitions.log")"
  # 汇聚器游标表：运行账号唯一的 UPDATE（表级）。表级权限只留这一条
  mysql_root <<SQL || die "授 sync_cursors UPDATE 失败"
GRANT UPDATE ON \`$LG_DB\`.\`sync_cursors\` TO '$LG_DB_USER'@'localhost';
GRANT UPDATE ON \`$LG_DB\`.\`sync_cursors\` TO '$LG_DB_USER'@'127.0.0.1';
SQL
  db_grant_extra_hosts "$LG_DB_USER" "" "GRANT UPDATE ON \`$LG_DB\`.\`sync_cursors\` TO '$LG_DB_USER'@'@HOST@'" || die "给内网来源的 $LG_DB_USER 授 sync_cursors UPDATE 失败"   # jdy2-multihost
  tbl=$(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.table_privileges WHERE grantee LIKE '''$LG_DB_USER''@%' AND NOT (table_name='sync_cursors' AND privilege_type='UPDATE')" || echo '?')
  [[ "$tbl" == 0 ]] || die "$LG_DB_USER 有多余的表级权限（$tbl 项），先查清楚"
  artisan "$LG_ROOT" config:cache >/dev/null || die "config:cache 失败"
  chown -R $RUN_USER:$RUN_GROUP "$LG_ROOT/storage" "$LG_ROOT/bootstrap/cache"
  fix_runtime_perms "$LG_ROOT"    # bootstrap/cache/config.php 里有库口令和三把口令：属组 nginx、去掉 other 位
  chown -R root:root "$LG_ROOT/app" "$LG_ROOT/config" "$LG_ROOT/routes" "$LG_ROOT/database" "$LG_ROOT/public" "$LG_ROOT/bootstrap/app.php" "$LG_ROOT/bootstrap/providers.php" 2>/dev/null || true
  chmod -R go-w "$LG_ROOT/app" "$LG_ROOT/config" "$LG_ROOT/routes" "$LG_ROOT/database" "$LG_ROOT/public" 2>/dev/null || true
fi

# ---- 4. php-fpm 池 + nginx 站点（只听 127.0.0.1）；失败原样放回（写法照 26）------------------------------
CONF_FILES=("/etc/php-fpm.d/jdy2-$LG_NAME.conf" "/etc/nginx/conf.d/jdy2-$LG_NAME.conf")
if (( ! MKT_DRY )); then
  CONF_SNAP=$(mktemp -d /tmp/jdy2-31-snap.XXXXXX)
  for _cf in "${CONF_FILES[@]}"; do [[ -f "$_cf" ]] && cp -a "$_cf" "$CONF_SNAP/$(basename "$(dirname "$_cf")")-$(basename "$_cf")"; done
  CONF_DONE=0; FPM_RELOADED=0
  conf_restore_on_exit() {
    local rc=$? cf bak
    (( CONF_DONE )) && return 0
    trap - EXIT
    warn "31 没有走完配置这一步（退出码 $rc）：还原本服务的 php-fpm 池文件和 nginx 站点文件"
    for cf in "${CONF_FILES[@]}"; do
      bak="$CONF_SNAP/$(basename "$(dirname "$cf")")-$(basename "$cf")"
      if [[ -f "$bak" ]]; then cp -a "$bak" "$cf"; else rm -f "$cf"; fi
    done
    if (( FPM_RELOADED )) && php-fpm -t >/dev/null 2>&1; then systemctl reload php-fpm || true; warn "php-fpm 已按还原后的配置 reload"; fi
    warn "快照留在 $CONF_SNAP 备查"
    exit "$rc"
  }
  trap conf_restore_on_exit EXIT
fi

# 写入口每分钟各服务各投一两批、查询只有平台员工：进程数 8 够用
mkt_put "/etc/php-fpm.d/jdy2-$LG_NAME.conf" 644 root:root <<EOF
; php-fpm 池：jdy2-$LG_NAME  （第二套实例的日志中心微服务，/opt/jdy2/log-service）
; 由 /opt/jdy2/bin/31-log-service.sh 生成，别手改。
[jdy2-$LG_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$LG_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 60s
request_slowlog_timeout = 5s
slowlog = /var/log/php-fpm/jdy2-$LG_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$LG_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
; 一批最多 500 条、2MB
php_admin_value[upload_max_filesize] = 1M
php_admin_value[post_max_size] = 3M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
pool_changed=$MKT_PUT_CHANGED
if (( ! MKT_DRY )); then
  php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
  if (( pool_changed )) || [[ ! -S /run/php-fpm/jdy2-$LG_NAME.sock ]]; then systemctl reload php-fpm; FPM_RELOADED=1; fi
  for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$LG_NAME.sock ]] && break; sleep 0.5; done
  [[ -S /run/php-fpm/jdy2-$LG_NAME.sock ]] || die "池 jdy2-$LG_NAME socket 没起来"
fi

sec_php_inc=""
if [[ -f /etc/nginx/conf.d/jdy2-sec-php.inc ]]; then sec_php_inc="include /etc/nginx/conf.d/jdy2-sec-php.inc;"
else warn "缺 /etc/nginx/conf.d/jdy2-sec-php.inc（先按新版跑 04-fpm-nginx.sh，再重跑本脚本），本次站点配置未带上传目录防护"; fi
access_fmt=main
if grep -qs 'log_format jdy2_main' /etc/nginx/conf.d/jdy2-00-maps.conf; then access_fmt=jdy2_main
else warn "nginx 还没有 jdy2_main 日志格式（先按新版跑 04-fpm-nginx.sh），本次站点先用 main"; fi
mkt_put "/etc/nginx/conf.d/jdy2-$LG_NAME.conf" 644 root:root <<EOF
# nginx 站点：jdy2-$LG_NAME → php-fpm 池 jdy2-$LG_NAME（第二套实例的日志中心微服务，仅本机可达）
# 写入口由网关（jdy2:log-flush）和各服务（jdy-log-client）直连（带 X-Log-Internal-Token）；查询只由网关转发（带 X-Log-Gateway-Token，第二波）。没有公开入口。
# 由 /opt/jdy2/bin/31-log-service.sh 生成，别手改。
upstream jdy2_${LG_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$LG_NAME.sock;
}
server {
$(jdy2_listen "$LG_PORT")
    server_name _;
    root $LG_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$LG_NAME.access.log $access_fmt;
    error_log  /var/log/nginx/jdy2-$LG_NAME.error.log warn;
    client_max_body_size 3m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${LG_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${LG_NAME}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    $sec_php_inc
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${LG_NAME}_fpm;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    60s;
        fastcgi_read_timeout    60s;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
site_changed=$MKT_PUT_CHANGED
if (( ! MKT_DRY )); then
  nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
  (( site_changed )) && { systemctl reload nginx; sleep 1; }
  CONF_DONE=1; trap - EXIT
  rm -rf "$CONF_SNAP"
fi

# ---- 5. 网关 .env：写入口地址、口令、HMAC 密钥、采集开关（网关不开 config:cache，改完下一个请求就生效）----------------
if [[ -f "$GW_ENV" ]]; then
  mkt_env "$GW_ENV" ATOMIC_LOG_URL "$(svc_url log "$LG_PORT")"
  mkt_env "$GW_ENV" LOG_INTERNAL_TOKEN "$JDY2_LOG_TOKEN_GATEWAY"     # E4：网关用 gateway 专属口令（共享口令不能再自称 gateway）
  mkt_env "$GW_ENV" LOG_GATEWAY_TOKEN "$JDY2_LOG_GATEWAY_TOKEN"     # jdy2-admin: FD4（X2）：网关日志中心桥 → log-service 查询口令（没配时日志中心菜单不下发、接口 503）
  mkt_env "$GW_ENV" LOG_HASH_KEY "$JDY2_LOG_HASH_KEY"
  mkt_env "$GW_ENV" LOG_CENTER_ENABLED "$JDY2_LOG_CENTER_ENABLED"
  (( MKT_DRY )) || { chmod 640 "$GW_ENV"; chown root:$RUN_GROUP "$GW_ENV"; }
  [[ -f "$GW_ROOT/bootstrap/cache/config.php" ]] && warn "网关有配置缓存（bootstrap/cache/config.php）：这套部署不该开 config:cache，执行 php artisan config:clear"
  log "网关 .env：ATOMIC_LOG_URL / LOG_INTERNAL_TOKEN / LOG_GATEWAY_TOKEN / LOG_HASH_KEY / LOG_CENTER_ENABLED=$JDY2_LOG_CENTER_ENABLED $( (( MKT_DRY )) && echo 已核对 || echo 已写)"
else
  warn "没有 $GW_ENV：网关审计不会投递（先跑 03 / apply-overlay.sh backend，再重跑本脚本）"
fi

# ---- 6. 定时任务 -----------------------------------------------------------------------------------
# log-service schedule:run：每天补建月分区（routes/console.php）。
# 网关 jdy2:log-flush：每分钟把 spool（storage/app/jdy2-log-spool）投给 log-service。网关的 schedule:run 不在 cron 里，所以单列一条。
# 每个任务一把 flock 锁，上一轮没完就跳过。
runner="$JDY2_BIN/log-task.sh"
mkt_put "$runner" 755 root:root <<EOF
#!/usr/bin/env bash
# jdy2 日志中心定时任务。由 /etc/cron.d/jdy2-log 拉起；参数是任务名（只认下面两个），每个任务一把 flock 锁。
# 由 31-log-service.sh 生成，别手改。
t="\${1:-}"
case "\$t" in
  schedule) dir=$LG_ROOT; cmd=(schedule:run); lim=900; out=$JDY2_LOG/log-cron.log ;;
  flush)    dir=$GW_ROOT; cmd=(jdy2:log-flush); lim=300; out=$JDY2_LOG/log-flush.log ;;
  *) echo "未知任务：\$t" >&2; exit 2 ;;
esac
exec 9>>$JDY2_ROOT/run/log-\$t.lock || exit 1
flock -n 9 || exit 0
cd "\$dir" || exit 1
exec timeout -k 30 "\$lim" /usr/bin/php -d memory_limit=512M artisan "\${cmd[@]}" --no-interaction >> "\$out" 2>&1 </dev/null
EOF
if (( ! MKT_DRY )); then
  for t in schedule flush; do ensure_run_lock "log-$t.lock"; done
  for lf in log-cron.log log-flush.log; do touch "$JDY2_LOG/$lf"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/$lf"; done
fi
mkt_put /etc/cron.d/jdy2-log 644 root:root <<EOF
# jdy2（5174）日志中心定时任务。由 /opt/jdy2/bin/31-log-service.sh 生成，别手改。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
# log-service schedule:run（每天补建月分区；时间按 UTC 写在 routes/console.php）
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh log-schedule -- $runner schedule
# 网关日志 spool → log-service（登录日志、操作审计、安全事件）
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh log-flush -- $runner flush
EOF
(( MKT_DRY )) || ensure_cron_running || true
log "定时任务：/etc/cron.d/jdy2-log（log-service schedule:run、网关 jdy2:log-flush）"

# ---- 7. logrotate（A3 LG0）---------------------------------------------------------------------------
# lib.sh 的 guard_path 白名单里没有 /etc/logrotate.d（W1 不改 lib.sh），这里用一个只认 /etc/logrotate.d/jdy2-* 的小写入函数，行为同 mkt_put。
put_logrotate() {   # put_logrotate <目标文件>：内容从标准输入来
  local dst="$1" tmp n
  case "$dst" in /etc/logrotate.d/jdy2-*) ;; *) die "红线：拒绝写入 $dst" ;; esac
  if (( MKT_DRY )); then
    tmp="$MKT_DRY_DIR/$(printf '%s' "$dst" | tr '/' '_')"
    cat > "$tmp"
    if [[ ! -f "$dst" ]]; then log "[dry-run] 会新建 $dst（$(wc -l < "$tmp") 行）"
    elif cmp -s "$tmp" "$dst"; then log "[dry-run] $dst 不变"
    else n=$(diff "$dst" "$tmp" 2>/dev/null | grep -cE '^[<>]' || true); log "[dry-run] $dst 会更新（差 $n 行，渲染结果 $tmp）"; fi
    return 0
  fi
  tmp=$(mktemp "$dst.jdy2-tmp.XXXXXX") || return 1
  cat > "$tmp" || { rm -f "$tmp"; return 1; }
  if [[ -f "$dst" ]] && cmp -s "$tmp" "$dst"; then rm -f "$tmp"; return 0; fi
  [[ -f "$dst" && ! -f "$JDY2_BAK/$(basename "$dst").pre-31" ]] && { mkdir -p "$JDY2_BAK"; cp -a "$dst" "$JDY2_BAK/$(basename "$dst").pre-31"; }
  chmod 644 "$tmp" && chown root:root "$tmp" && mv -f "$tmp" "$dst" || { rm -f "$tmp"; return 1; }
}
# /opt/jdy2/logs 下全是 cron / 部署脚本 >> 追加写的文件：copytruncate，不用通知谁重开。
put_logrotate /etc/logrotate.d/jdy2-logs <<'EOF'
# jdy2 运维日志（/opt/jdy2/logs：定时任务、部署、迁移输出）。由 /opt/jdy2/bin/31-log-service.sh 生成，别手改。
/opt/jdy2/logs/*.log {
    su root root
    daily
    rotate 30
    dateext
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
}
EOF
# 原文件没有周期（落到全局 weekly / rotate 4）也不压缩：补上；postrotate 让 php-fpm 重开日志（FD3：本机没有 /run/php/php8.3-fpm.pid，先用 systemctl 发 USR1）
put_logrotate /etc/logrotate.d/jdy2-php-fpm <<'EOF'
# jdy2 php-fpm 池日志（/var/log/php-fpm：各池 error / slow）。由 /opt/jdy2/bin/31-log-service.sh 生成，别手改。
/var/log/php-fpm/*log {
    daily
    rotate 14
    dateext
    compress
    delaycompress
    missingok
    notifempty
    sharedscripts
    postrotate
        systemctl kill -s USR1 --kill-who=main php-fpm 2>/dev/null || /bin/kill -SIGUSR1 `cat /run/php/php8.3-fpm.pid 2>/dev/null` 2>/dev/null || true
    endscript
}
EOF
if (( ! MKT_DRY )) && command -v logrotate >/dev/null; then
  logrotate -d /etc/logrotate.d/jdy2-logs >/dev/null 2>&1 || warn "logrotate -d /etc/logrotate.d/jdy2-logs 报错，看一下"
  logrotate -d /etc/logrotate.d/jdy2-php-fpm >/dev/null 2>&1 || warn "logrotate -d /etc/logrotate.d/jdy2-php-fpm 报错，看一下"
fi
log "logrotate：/etc/logrotate.d/jdy2-logs（30 天）、jdy2-php-fpm（14 天）"

# ---- 8. 收尾 ------------------------------------------------------------------------------------
if (( MKT_DRY )); then
  log "[dry-run] 会执行第 9 节自检；没有写任何东西。渲染结果在 $MKT_DRY_DIR"
  echo JDY2_31_DRYRUN_DONE
  exit 0
fi
if selftest; then
  # LG4 只读账号的逐列授权（34 装过才有；34 每小时也会对齐一次）
  if [[ -x /usr/bin/php && -f "$JDY2_BIN/log-digest.php" ]]; then
    php "$JDY2_BIN/log-digest.php" maint grants >> "$JDY2_LOG/log-digest.log" 2>&1 && log "汇聚器只读账号授权已对齐" || warn "log-digest maint grants 失败（看 $JDY2_LOG/log-digest.log）"
  else
    log "下一步：bash $JDY2_BIN/34-log-digest.sh（系统日志摘要 / 汇聚器授权 / 分区维护归档）"
  fi
  log "下一步：bash $JDY2_BIN/apply-overlay.sh backend（网关 Jdy2AuditTap / jdy2:log-flush），再重跑用 jdy-log-client 的服务脚本（32 custops）"
  echo JDY2_31_DONE
else
  die "装好了，但自检没过（见上）。看 $LG_ROOT/storage/logs、/var/log/nginx/jdy2-$LG_NAME.error.log；修好后 bash $0 selftest"
fi
