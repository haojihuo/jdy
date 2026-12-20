#!/usr/bin/env bash
# 06：无限套餐的测试账号（只在测试环境用）。幂等。
#   ① UNLIMITED 套餐（从现网 newcube_rules 只读复制 plan 100 三张表的行；新机器用 seed/）
#   ② 注册测试手机号 ③ 建企业并指定 plan_id=100 ④ 验证登录与配额
#   06-account.sh            建账号（已存在就跳过）
#   06-account.sh --rotate   给已有的测试账号换一个新的随机口令（库里的密码、jdy2.conf 一起换，并让它已有的登录全部失效）
#
# 2026-12 审计后的改动：
#   · 口令不再写在脚本里：取 jdy2.conf 的 JDY2_DEMO_PASS，没有就随机生成一次。老机器上这个值如果还是以前那个公开的弱口令，
#     跑一次 --rotate 换掉（那个账号在平台企业里是超管）。
#   · 不再用固定验证码：验证码从 users-service 的日志里取（测试环境短信驱动是 log，验证码本来就只写日志）。
#   · 不再经公网入口：注册、建企业直接调本机的 users-service（127.0.0.1），并带服务间口令。
#     公网入口（网关）已经不接受建企业时自带 plan_id（否则任何人都能给自己建无限套餐的企业），也可能关掉了公开注册。
#   · 口令、token 不出现在任何进程的命令行参数里（请求体走标准输入，请求头走进程替换）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_master   # jdy2-multihost: 建测试账号，全集群做一次（在任务机上）
load_conf
[[ "$(id -u)" == 0 ]] || die "要 root"
ROTATE=0; [[ "${1:-}" == "--rotate" ]] && ROTATE=1
# 建账号只在测试环境做；给已有账号换口令（--rotate）哪种环境都可以——正式环境里留着一个弱口令的旧测试账号时正需要它
if (( ! ROTATE )); then [[ "$JDY2_ENV" != production ]] || die "正式环境（JDY2_ENV=production）不建测试账号（给已有的账号换口令用 --rotate）"; fi

GW="http://127.0.0.1:$GW_PORT"
US="http://127.0.0.1:9206"                 # users-service，只监听本机
US_ROOT=$JDY2_BE/services/users-service
MOBILE="${JDY2_DEMO_MOBILE:-13900001111}"
[[ "$MOBILE" =~ ^1[0-9]{10}$ ]] || die "JDY2_DEMO_MOBILE 不是手机号：$MOBILE"
UNAME=demo
CNAME="无限测试企业"
CCODE="UNLIMITED-JDY2"
PLAN=100
RULES_DB=${DB_PREFIX}newcube_rules; guard_db "$RULES_DB"
COMP_DB=${DB_PREFIX}newcube_company; guard_db "$COMP_DB"
USERS_DB=${DB_PREFIX}newcube_users; guard_db "$USERS_DB"

ensure_conf_default JDY2_DEMO_MOBILE "$MOBILE"
if (( ! ROTATE )); then ensure_conf_secret JDY2_DEMO_PASS 8; fi      # 16 位十六进制；只存 jdy2.conf（600）
ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
(( ROTATE )) || (( ${#JDY2_DEMO_PASS} >= 12 )) || warn "jdy2.conf 里的 JDY2_DEMO_PASS 不到 12 位（多半是以前脚本写死的那个弱口令）：跑 06-account.sh --rotate 换掉"

J() { php -r '$j=json_decode(stream_get_contents(STDIN),true); $k=explode(".",$argv[1]); $v=$j; foreach($k as $p){ if(!is_array($v)||!array_key_exists($p,$v)){echo ""; exit;} $v=$v[$p]; } echo is_scalar($v)?$v:json_encode($v,JSON_UNESCAPED_UNICODE);' "$1"; }
# POST <基址> <路径> [token]：请求体从标准输入读；服务间口令和 Bearer 经 -H @<(printf …) 传（printf 是 bash 内建，不产生带口令的进程）
POST() {
  local base="$1" path="$2" tok="${3:-}"
  curl -s -m 120 -X POST "$base$path" -H 'Content-Type: application/json' -H 'Accept: application/json' \
    -H @<(printf 'X-Internal-Service-Token: %s\n' "$JDY2_INTERNAL_SERVICE_TOKEN"; [[ -z "$tok" ]] || printf 'Authorization: Bearer %s\n' "$tok") \
    --data-binary @-
}
GET_CODE() { curl -s -o /dev/null -w '%{http_code}' -m 30 "$1" -H 'Accept: application/json' -H @<(printf 'Authorization: Bearer %s\n' "$2"); }
# 口令是 jdy2.conf 里的十六进制串（或人填的值）：进 JSON 之前转义反斜杠和双引号
jq_esc() { local v="$1"; v=${v//\\/\\\\}; v=${v//\"/\\\"}; printf '%s' "$v"; }
PASS_JSON=$(jq_esc "${JDY2_DEMO_PASS:-}")

if (( ROTATE )); then
  log "换测试账号 $MOBILE 的口令"
  uid=$(mysql_root -N -e "SELECT id FROM \`$USERS_DB\`.users WHERE mobile='$MOBILE'")
  [[ -n "$uid" ]] || die "库里没有 $MOBILE 这个账号"
  # 先改库，成功了再写配置：反过来的话，库没改成而配置里的旧口令已经被盖掉，就两头都对不上了
  NEW_PASS=$(openssl rand -hex 8)
  # 密码哈希用 PHP 算（和 Laravel 的 bcrypt 兼容），明文经标准输入给它
  hash=$(printf '%s' "$NEW_PASS" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT, ["cost" => 12]);')
  [[ "$hash" =~ ^\$2y\$12\$[./A-Za-z0-9]{53}$ ]] || die "密码哈希生成失败"
  mysql_root -e "UPDATE \`$USERS_DB\`.users SET password='$hash' WHERE id=$uid; DELETE FROM \`$USERS_DB\`.personal_access_tokens WHERE tokenable_id=$uid;" \
    || die "更新库里的密码失败（jdy2.conf 没有动）"
  set_env "$JDY2_CONF" JDY2_DEMO_PASS "$NEW_PASS"; chmod 600 "$JDY2_CONF"
  JDY2_DEMO_PASS="$NEW_PASS"; NEW_PASS=""
  log "已换成新的随机口令（在 jdy2.conf 的 JDY2_DEMO_PASS），该账号已有的登录全部失效"
  PASS_JSON=$(jq_esc "$JDY2_DEMO_PASS")
  r=$(printf '{"username":"%s","password":"%s"}' "$MOBILE" "$PASS_JSON" | POST "$US" /api/v1/auth/prelogin-session)
  [[ -n "$(echo "$r" | J token)" ]] || die "用新口令登录失败：$(echo "$r" | head -c 300)"
  log "用新口令登录验证通过"
  exit 0
fi

log "1) UNLIMITED 套餐 → $RULES_DB（只读复制现网 plan $PLAN）"
if [[ "$(mysql_root -N -e "SELECT COUNT(*) FROM $RULES_DB.plans WHERE id=$PLAN")" == "0" ]]; then
  if [[ -n "$(mysql_root -N -e "SHOW DATABASES LIKE 'newcube_rules'")" ]]; then
    mysqldump_root --no-create-info --no-tablespaces --skip-triggers --skip-lock-tables --complete-insert \
      --where="id=$PLAN" newcube_rules plans 2>/dev/null | mysql_root "$RULES_DB"
    mysqldump_root --no-create-info --no-tablespaces --skip-triggers --skip-lock-tables --complete-insert \
      --where="plan_id=$PLAN" newcube_rules plan_quotas plan_features 2>/dev/null | mysql_root "$RULES_DB"
  else
    # 新机器没有现网库：用脚本旁边的种子（2026-11-18 从老机器 jdy2_newcube_rules 导出的 plan 100 三张表的行）
    SEED="$(dirname "${BASH_SOURCE[0]}")/seed/plan-unlimited.sql"
    [[ -s "$SEED" ]] || die "本机没有 newcube_rules 库，也没有种子文件 $SEED（把仓库的 server/seed 目录拷到 $JDY2_BIN/seed）"
    mysql_root "$RULES_DB" < "$SEED" || die "灌套餐种子失败（主键撞了上游新加的预置套餐？手工执行一遍看报错）"
  fi
fi
mysql_root -e "SELECT id,code,name,default_days,grace_days,status FROM $RULES_DB.plans WHERE id=$PLAN; SELECT quota_key,quota_value FROM $RULES_DB.plan_quotas WHERE plan_id=$PLAN ORDER BY quota_key"
(cd "$JDY2_BE/services/rules-service" && php artisan optimize:clear >/dev/null)

log "2) 注册 $MOBILE（验证码从 users-service 日志里取）"
if [[ "$(mysql_root -N -e "SELECT COUNT(*) FROM $USERS_DB.users WHERE mobile='$MOBILE'")" == "0" ]]; then
  grep -qE '^SMS_DRIVER=log$' "$US_ROOT/.env" || die "users-service 的短信驱动不是 log（接了真实短信通道），本脚本取不到验证码：请用真实手机号在页面上注册"
  r=$(printf '{"mobile":"%s","scene":"register"}' "$MOBILE" | POST "$US" /api/v1/auth/sms/send); echo "   sms/send → $(echo "$r" | head -c 200)"
  # 日志行形如：… SMS verification code sent {"mobile":"…","scene":"register","code":"6 位数字"}。只取这个手机号的最后一条。
  code=$(grep -h 'SMS verification code sent' "$US_ROOT"/storage/logs/*.log 2>/dev/null | grep -F "\"$MOBILE\"" | tail -1 | grep -oE '"code":"[0-9]{4,8}"' | grep -oE '[0-9]+' || true)
  [[ -n "$code" ]] || die "没在 $US_ROOT/storage/logs 里找到 $MOBILE 的验证码（LOG_LEVEL 高于 info？发送被 60 秒间隔拦了？）"
  r=$(printf '{"username":"%s","mobile":"%s","code":"%s","password":"%s"}' "$UNAME" "$MOBILE" "$code" "$PASS_JSON" | POST "$US" /api/v1/auth/register)
  echo "   register → $(echo "$r" | head -c 300)"
else
  echo "   用户已存在，跳过注册"
fi
UID_=$(mysql_root -N -e "SELECT id FROM $USERS_DB.users WHERE mobile='$MOBILE'"); [[ -n "$UID_" ]] || die "注册失败"
echo "   user_id=$UID_"

log "3) 建企前会话 → 创建企业（plan_id=$PLAN，直接调本机 users-service）"
CID=$(mysql_root -N -e "SELECT id FROM $COMP_DB.companies WHERE code='$CCODE' LIMIT 1")
if [[ -z "$CID" ]]; then
  r=$(printf '{"username":"%s","password":"%s"}' "$MOBILE" "$PASS_JSON" | POST "$US" /api/v1/auth/prelogin-session)
  T=$(echo "$r" | J token); [[ -n "$T" ]] || die "prelogin-session 没拿到 token（jdy2.conf 的 JDY2_DEMO_PASS 和库里的密码不一致？可以跑 --rotate）：$(echo "$r" | head -c 300)"
  r=$(printf '{"name":"%s","code":"%s","plan_id":%s}' "$CNAME" "$CCODE" "$PLAN" | POST "$US" /api/v1/auth/create-enterprise "$T")
  echo "   create-enterprise → $(echo "$r" | head -c 400)"
  CID=$(mysql_root -N -e "SELECT id FROM $COMP_DB.companies WHERE code='$CCODE' LIMIT 1")
fi
[[ -n "$CID" ]] || die "企业没建起来"
echo "   company_id=$CID"
set_env "$JDY2_CONF" JDY2_DEMO_COMPANY "$CID"     # update.sh 的登录探测用
mysql_root -e "SELECT id,name,code,plan_id,status,provision_status FROM $COMP_DB.companies WHERE id=$CID; SELECT plan_id,plan_code,status,expires_at,is_current FROM $COMP_DB.company_subscriptions WHERE company_id=$CID"
echo "   租户库: $(mysql_root -N -e "SHOW DATABASES LIKE '${TENANT_PREFIX}${CID}'") ($(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${TENANT_PREFIX}${CID}'") 张表)"

log "4) 正式登录（经网关）→ /auth/me → 系统列表"
r=$(printf '{"username":"%s","password":"%s","company_id":%s}' "$MOBILE" "$PASS_JSON" "$CID" | POST "$GW" /api/v1/auth/login)
T=$(echo "$r" | J token); [[ -n "$T" ]] || die "login 失败：$(echo "$r" | head -c 300)"
echo "   登录成功（token 不打印）"
echo "   /auth/me → HTTP $(GET_CODE "$GW/api/v1/auth/me" "$T")"
echo "   /system-apps/accessible → HTTP $(GET_CODE "$GW/api/v1/system-apps/accessible" "$T")"
echo "   /users/menu → HTTP $(GET_CODE "$GW/api/v1/users/menu" "$T")"
echo "   经 5174 同源反代登录 → HTTP $(printf '{"username":"%s","password":"%s","company_id":%s}' "$MOBILE" "$PASS_JSON" "$CID" | curl -s -o /dev/null -w '%{http_code}' -m 30 -X POST "http://127.0.0.1:$FRONT_PORT/api/v1/auth/login" -H 'Content-Type: application/json' -H 'Accept: application/json' --data-binary @-)"
chmod 600 "$JDY2_CONF"
log "完成：$MOBILE（口令在 jdy2.conf 的 JDY2_DEMO_PASS）→ 企业「$CNAME」(id=$CID, 套餐 UNLIMITED)"
