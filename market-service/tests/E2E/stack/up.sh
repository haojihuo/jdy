#!/usr/bin/env bash
# MD 端到端：在开发服务器 /tmp 下起一整套「真实服务 + 临时库」，供 tests/E2E 的用例经 HTTP 驱动。只在 /tmp 下跑，不碰 /opt、/etc、线上库。
#
#   bash up.sh <工作目录 /tmp/jdy2-mkt-MD/e2e>
#
# 前提（run.sh 负责）：<工作目录>/src/{market,billing,partner,installer}-service 是本地源码副本（vendor 从 /opt cp -a 后 composer install；
#   installer 的 vendor/jdy2/tenant-kit 已换成 <工作目录>/src/packages/jdy-tenant-kit 的拷贝）；
#   <工作目录>/newcube = /opt/jdy2/newcube 的 git archive HEAD + 全部 overlay + patch-upstream.mjs（vendor 从 /opt cp -a）。
#
# 真实进程（php -S，PHP_CLI_SERVER_WORKERS=4，互相回调不会卡死）：
#   market 19426、billing 19425、partner 19429、installer 19427（自研，各自临时库，口令按部署脚本 26/27 的配对写）
#   company 19407、forms 19402、workflow 19403、print 19412（上游 + overlay，中心库结构只读自线上，租户库结构只读自 jdy2_company_1）
# 替身（mock，见 stub.php 文件头）：users-service（只答成员状态）、datafactory / crontab / docgen / ai / qrstudio 市场口、网关 cache-bust、站内信。
# 临时库：MySQL / Mongo 名一律 jdy2_tmp_mkt_<md|me>_e2e*（按工作目录 /tmp/jdy2-mkt-MD|ME）；临时账号 <md|me>e2e@localhost/127.0.0.1（只对本前缀有权限）。down.sh 全部删掉。
# 口令：本次现生成的随机值，只写进 /tmp 下的 .env 和 <工作目录>/e2e.env（600），不打印。
set -euo pipefail
WORK=${1:?work dir}
[[ "$WORK" =~ ^/tmp/jdy2-mkt-(MD|ME)/ ]] || { echo "工作目录必须在 /tmp/jdy2-mkt-MD/ 或 /tmp/jdy2-mkt-ME/ 下" >&2; exit 2; }
TAG=$(tr 'A-Z' 'a-z' <<<"${BASH_REMATCH[1]}"); PFX=jdy2_tmp_mkt_${TAG}_e2e; DBU=${TAG}e2e   # 库前缀 / 临时账号按工作目录区分（ME 起自己的一套，互不干扰）
HERE=$(cd "$(dirname "$0")" && pwd)
SRC=$WORK/src; NC=$WORK/newcube; T=${PFX}_t_   # 以下划线结尾：company-service 销毁沙箱要求库名形如 <前缀>_<企业号>
SOCK=/var/run/mysqld/mysqld.sock
declare -A P=([market]=19426 [billing]=19425 [partner]=19429 [installer]=19427 [company]=19407 [forms]=19402 [workflow]=19403 [print]=19412 [users]=19406 [stub]=19499 [market_off]=19428)
rnd() { openssl rand -hex 24; }
umask 077
DBPASS=$(rnd)
GT=$(rnd); IT=$(rnd); CB=$(rnd); BMC=$(rnd); IMT=$(rnd); PIT=$(rnd); PGT=$(rnd); BGT=$(rnd); BIT=$(rnd); BPT=$(rnd); PCB=$(rnd)
ST=$(rnd); UNDO=$(rnd); IIT=$(rnd); DFT=$(rnd); FMT=$(rnd); CTT=$(rnd); DGT=$(rnd); AIT=$(rnd); QRT=$(rnd)
rm -rf "$WORK/keys" "$WORK/pkg" "$WORK/logs"; mkdir -p "$WORK/run" "$WORK/logs" "$WORK/keys" "$WORK/pkg"

# ---- 1. 库与账号 ----
bash "$HERE/down.sh" "$WORK" --db-only >/dev/null 2>&1 || true
PFXESC=${PFX//_/\\_}
mysql -e "CREATE USER IF NOT EXISTS '$DBU'@'localhost' IDENTIFIED BY '$DBPASS'; CREATE USER IF NOT EXISTS '$DBU'@'127.0.0.1' IDENTIFIED BY '$DBPASS';
  ALTER USER '$DBU'@'localhost' IDENTIFIED BY '$DBPASS'; ALTER USER '$DBU'@'127.0.0.1' IDENTIFIED BY '$DBPASS';
  GRANT ALL ON \`$PFXESC%\`.* TO '$DBU'@'localhost'; GRANT ALL ON \`$PFXESC%\`.* TO '$DBU'@'127.0.0.1'; FLUSH PRIVILEGES;"
for d in market billing partner installer; do mysql -e "CREATE DATABASE \`${PFX}_$d\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"; done
for s in company forms workflow print data_factory; do
  mysql -e "CREATE DATABASE \`${PFX}_c_$s\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  # 只读：线上中心库的表结构（不带数据）
  mysqldump --no-data --single-transaction --skip-triggers "jdy2_newcube_$s" 2>/dev/null | sed -E 's/ AUTO_INCREMENT=[0-9]+//' | mysql "${PFX}_c_$s"
done

# ---- 2. 自研服务 .env ----
envset() { # envset <file> KEY VALUE —— 有则替换，无则追加（值只进文件）
  local f=$1 k=$2 v=$3
  if grep -qE "^#?\s*$k=" "$f"; then
    awk -v k="$k" -v v="$v" 'BEGIN{FS=OFS="="} $0 ~ "^#?[[:space:]]*"k"=" {print k"="v; next} {print}' "$f" > "$f.tmp" && mv "$f.tmp" "$f"
  else printf '%s=%s\n' "$k" "$v" >> "$f"; fi
}
common_env() { # <dir> <db>
  local f=$1/.env
  cp "$1/.env.example" "$f"
  envset "$f" APP_ENV local; envset "$f" APP_DEBUG true; envset "$f" APP_KEY "base64:$(openssl rand -base64 32)"
  envset "$f" LOG_CHANNEL single; envset "$f" LOG_LEVEL debug
  envset "$f" DB_CONNECTION mysql; envset "$f" DB_HOST 127.0.0.1; envset "$f" DB_PORT 3306
  envset "$f" DB_DATABASE "$2"; envset "$f" DB_USERNAME "$DBU"; envset "$f" DB_PASSWORD "$DBPASS"
  envset "$f" CACHE_STORE file; envset "$f" QUEUE_CONNECTION sync
  rm -f "$1/bootstrap/cache/config.php"; mkdir -p "$1/storage/logs" "$1/storage/framework/"{cache/data,sessions,views} "$1/storage/app/private"; : > "$1/storage/logs/laravel.log"
}
U() { echo "http://127.0.0.1:${P[$1]}"; }

f=$SRC/market-service; common_env "$f" "${PFX}_market"; f=$f/.env
envset "$f" APP_URL "$(U market)"
envset "$f" MARKET_GATEWAY_TOKEN "$GT"; envset "$f" MARKET_INTERNAL_TOKEN "$IT"; envset "$f" MARKET_BILLING_CALLBACK_TOKEN "$CB"
envset "$f" BILLING_MARKET_CALLER_TOKEN "$BMC"; envset "$f" INSTALLER_MARKET_TOKEN "$IMT"; envset "$f" PARTNER_INTERNAL_TOKEN "$PIT"; envset "$f" INTERNAL_SERVICE_TOKEN "$ST"
envset "$f" PLATFORM_COMPANY_ID 1; envset "$f" MARKET_PLATFORM_COMPANY_IDS 1; envset "$f" MARKET_SYSTEM_OPERATOR_ID 1
envset "$f" BILLING_URL "$(U billing)"; envset "$f" PARTNER_URL "$(U partner)"; envset "$f" INSTALLER_URL "$(U installer)"
envset "$f" MARKET_GATEWAY_INTERNAL_URL "$(U stub)"; envset "$f" MARKET_NOTIFY_INBOX_URL "$(U stub)/inbox"
envset "$f" MARKET_RO_DB_HOST 127.0.0.1; envset "$f" MARKET_RO_DB_USERNAME "$DBU"; envset "$f" MARKET_RO_DB_PASSWORD "$DBPASS"; envset "$f" MARKET_CENTRAL_DB "${PFX}_c_company"
# 用例要走到的开关打开（契约 §0.2）；开关全关回归用第二个进程 market_off（同库、.env.off）
for k in MARKET_ENABLED MARKET_PARTNER_LISTING_ENABLED MARKET_SUBSCRIPTION_ENABLED MARKET_SERVICE_PRODUCTS_ENABLED MARKET_SOLUTION_BUNDLE_ENABLED MARKET_UPGRADE_MERGE_ENABLED MARKET_OBJECTS_BATCH2_ENABLED MARKET_PAID_PROMOTION_ENABLED; do envset "$f" $k true; done
cp "$f" "$SRC/market-service/.env.on"
sed -E 's/^(MARKET_[A-Z0-9_]*_ENABLED|MARKET_ENABLED|MARKET_REVIEW_ENTER_SANDBOX)=.*/\1=false/' "$f" > "$SRC/market-service/.env.off"

f=$SRC/billing-service; common_env "$f" "${PFX}_billing"; f=$f/.env
envset "$f" APP_URL "$(U billing)"
envset "$f" BILLING_GATEWAY_TOKEN "$BGT"; envset "$f" BILLING_INTERNAL_TOKEN "$BIT"; envset "$f" BILLING_PARTNER_CALLER_TOKEN "$BPT"; envset "$f" BILLING_MARKET_CALLER_TOKEN "$BMC"
envset "$f" BILLING_ENFORCE false; envset "$f" PLATFORM_COMPANY_ID 1; envset "$f" BILLING_PLATFORM_COMPANY_IDS 1; envset "$f" BILLING_UPSTREAM_SYNC false
envset "$f" COMPANY_SERVICE_URL "$(U stub)"; envset "$f" USERS_SERVICE_URL "$(U stub)"; envset "$f" RULES_SERVICE_URL "$(U stub)"; envset "$f" INTERNAL_SERVICE_TOKEN "$ST"
envset "$f" BILLING_PARTNER_CALLBACK_URL "$(U partner)/api/v1/internal/partner/billing-callback"; envset "$f" BILLING_PARTNER_INTERNAL_TOKEN "$PIT"; envset "$f" BILLING_PARTNER_CALLBACK_TOKEN "$PCB"; envset "$f" BILLING_PARTNER_SERVICE_URL "$(U partner)"
# 口令配对（26 / 27 的写法）：MARKET_BILLING_CALLBACK_TOKEN = BILLING_MARKET_CALLBACK_TOKEN；MARKET_INTERNAL_TOKEN = BILLING_MARKET_INTERNAL_TOKEN
envset "$f" BILLING_MARKET_CALLBACK_URL "$(U market)/api/v1/internal/market/billing-callback"; envset "$f" BILLING_MARKET_CALLBACK_TOKEN "$CB"
envset "$f" BILLING_MARKET_INTERNAL_TOKEN "$IT"; envset "$f" BILLING_MARKET_SERVICE_URL "$(U market)"; envset "$f" BILLING_MARKETPLACE_ENABLED false
envset "$f" BILLING_SETTLEMENT_CYCLE_MODE MONTHLY_ONLY

f=$SRC/partner-service; common_env "$f" "${PFX}_partner"; f=$f/.env
envset "$f" APP_URL "$(U partner)"
envset "$f" PARTNER_GATEWAY_TOKEN "$PGT"; envset "$f" PARTNER_INTERNAL_TOKEN "$PIT"; envset "$f" PARTNER_BILLING_CALLBACK_TOKEN "$PCB"; envset "$f" INTERNAL_SERVICE_TOKEN "$ST"
envset "$f" PARTNER_RO_DB_HOST 127.0.0.1; envset "$f" PARTNER_RO_DB_USERNAME "$DBU"; envset "$f" PARTNER_RO_DB_PASSWORD "$DBPASS"
envset "$f" PARTNER_CENTRAL_DB "${PFX}_c_company"; envset "$f" PARTNER_TENANT_DB_PREFIX "$T"; envset "$f" PARTNER_RO_USERS_DB ""
envset "$f" PLATFORM_COMPANY_ID 1; envset "$f" PARTNER_SYSTEM_OPERATOR_ID 1; envset "$f" PARTNER_FILES_ADMIN_ANY false
envset "$f" BILLING_URL "$(U billing)"; envset "$f" BILLING_INTERNAL_TOKEN "$BPT"
envset "$f" PARTNER_NOTIFY_INBOX_URL "$(U stub)/inbox"; envset "$f" PARTNER_NOTIFY_SMS_URL "$(U stub)/sms"; envset "$f" MAIL_MAILER log
envset "$f" JDY2_USERS_URL "$(U users)"; envset "$f" JDY2_COMPANY_URL "$(U company)"; envset "$f" JDY2_FORMS_URL "$(U forms)"
envset "$f" INSTALLER_URL "$(U installer)"; envset "$f" INSTALLER_INTERNAL_TOKEN "$IIT"; envset "$f" PARTNER_SIGNAL_SALT "$(rnd)"

f=$SRC/installer-service; common_env "$f" "${PFX}_installer"; f=$f/.env
envset "$f" APP_URL "$(U installer)"
envset "$f" DB_TENANT_HOST 127.0.0.1; envset "$f" DB_TENANT_PORT 3306; envset "$f" DB_TENANT_USERNAME "$DBU"; envset "$f" DB_TENANT_PASSWORD "$DBPASS"
envset "$f" TENANT_DB_PREFIX "$T"; envset "$f" CENTER_COMPANY_DB "${PFX}_c_company"; envset "$f" MONGODB_URI mongodb://127.0.0.1:27017
envset "$f" TENANT_FORMS_PER_APP false; envset "$f" TENANT_PRINT_PER_APP true
# 沙箱授权助手（25 的 sudo 脚本）在这里是替身：临时账号本来就对 jdy2_tmp_mkt_md_e2e% 有全部权限（mock，见 README 段）
printf '#!/bin/sh\necho OK\n' > "$WORK/run/grant-stub.sh"; chmod 755 "$WORK/run/grant-stub.sh"
envset "$f" SANDBOX_GRANT_COMMAND "$WORK/run/grant-stub.sh"
envset "$f" INSTALLER_INTERNAL_TOKEN "$IIT"; envset "$f" INTERNAL_SERVICE_TOKEN "$ST"; envset "$f" INSTALLER_UNDO_TOKEN "$UNDO"
envset "$f" PARTNER_URL "$(U partner)"; envset "$f" PARTNER_INTERNAL_TOKEN "$PIT"
envset "$f" COMPANY_SERVICE_URL "$(U company)"; envset "$f" FORMS_SERVICE_URL "$(U forms)"; envset "$f" WORKFLOW_SERVICE_URL "$(U workflow)"; envset "$f" PRINT_SERVICE_URL "$(U print)"
envset "$f" OSS_SERVICE_URL "$(U stub)"; envset "$f" DATAFACTORY_SERVICE_URL "$(U stub)"; envset "$f" BILLING_URL "$(U billing)"; envset "$f" BILLING_INTERNAL_TOKEN "$BIT"
envset "$f" INSTALLER_DISPATCH_ENABLED false
# 27 写的市场键
envset "$f" INSTALLER_MARKET_TOKEN "$IMT"; envset "$f" MARKET_INTERNAL_TOKEN "$IT"; envset "$f" MARKET_URL "$(U market)"; envset "$f" GATEWAY_INTERNAL_URL "$(U stub)"
(cd "$WORK/keys" && php -r 'require $argv[1]; Jdy2\TenantKit\Archive\Signer::generateKeyFiles("sign.key", "sign.pub");' "$SRC/installer-service/vendor/autoload.php")
openssl rand 32 > "$WORK/keys/pkg.key"; chmod 600 "$WORK/keys/"*
envset "$f" MARKET_SIGN_KEY_ID ke2e; envset "$f" MARKET_SIGN_KEY_PATH "$WORK/keys/sign.key"; envset "$f" MARKET_PKG_ENC_KEY_PATH "$WORK/keys/pkg.key"
envset "$f" MARKET_PACKAGE_DIR "$WORK/pkg/packages"; envset "$f" MARKET_EXPORT_DIR "$WORK/pkg/exports"; envset "$f" MARKET_SNAPSHOT_DIR "$WORK/pkg/snapshots"
envset "$f" MARKET_OBJECTS_BATCH2_ENABLED true; envset "$f" MARKET_REVIEW_ORIGIN_COMPANY_ID 1
envset "$f" AI_SERVICE_URL "$(U stub)"; envset "$f" AI_MARKET_TOKEN "$AIT"; envset "$f" DATAFACTORY_MARKET_TOKEN "$DFT"; envset "$f" FORMS_MARKET_TOKEN "$FMT"
envset "$f" DOCGEN_SERVICE_URL "$(U stub)"; envset "$f" DOCGEN_MARKET_TOKEN "$DGT"; envset "$f" CRONTAB_MARKET_URL "$(U stub)/crontab"; envset "$f" CRONTAB_MARKET_TOKEN "$CTT"
envset "$f" QRSTUDIO_MARKET_URL "$(U stub)/qr"; envset "$f" QRSTUDIO_MARKET_TOKEN "$QRT"

# ---- 3. 迁移与种子（自研 + forms / datafactory 两条 migrate --path，同 27）----
for s in market billing partner installer; do
  (cd "$SRC/$s-service" && php artisan migrate --force --no-interaction > "$WORK/logs/migrate-$s.log" 2>&1) || { tail -20 "$WORK/logs/migrate-$s.log"; exit 1; }
done
for s in market billing partner; do
  (cd "$SRC/$s-service" && php artisan db:seed --force --no-interaction > "$WORK/logs/seed-$s.log" 2>&1) || { tail -20 "$WORK/logs/seed-$s.log"; exit 1; }
done
(cd "$SRC/partner-service" && php artisan partner:market-score-event-types --no-interaction > "$WORK/logs/score-types.log" 2>&1) || { tail -5 "$WORK/logs/score-types.log"; exit 1; }
upenv() { # 上游服务的环境（照 installer tests/RealEnv/run.sh）：<服务> <中心库>
  echo APP_ENV=local APP_DEBUG=true APP_KEY=base64:$(openssl rand -base64 32) LOG_CHANNEL=single CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync \
    DB_CONNECTION=mysql DB_HOST=localhost DB_SOCKET=$SOCK DB_USERNAME=root DB_PASSWORD= DB_DATABASE=$2 TENANT_DB_PREFIX=$T TENANT_MYSQL_TEMPLATE_CONNECTION=mysql \
    TENANT_DB_ENABLED=true TENANT_APP_DB_ENABLED=$([[ $1 == print ]] && echo true || echo false) TENANT_APP_TABLE_PREFIX=system_ TENANT_MONGODB_ENABLED=$([[ $1 == company ]] && echo false || echo true) MONGODB_HOST=127.0.0.1 MONGODB_PORT=27017 \
    INTERNAL_SERVICE_TOKEN=$ST INSTALLER_UNDO_TOKEN=$UNDO INTERNAL_TOKEN_ENFORCE=false BILLING_ENABLED=true BILLING_URL=$(U billing) BILLING_INTERNAL_TOKEN=$BIT BILLING_SERVICE_NAME=$1-service \
    USERS_SERVICE_URL=$(U users) RULES_SERVICE_URL=$(U stub) PARTNER_SERVICE_URL=$(U stub) CRONTAB_API_BASE_URL=$(U stub) BACKEND_URL=$(U stub) PLATFORM_BACKEND_URL=$(U stub) GOTENBERG_URL=$(U stub) \
    WORKFLOW_SERVICE_URL=$(U workflow) ATOMIC_WORKFLOW_URL=$(U workflow) COMPANY_SERVICE_URL=$(U company) ATOMIC_COMPANY_URL=$(U company) ATOMIC_FORMS_URL=$(U forms) \
    FORMS_MARKET_TOKEN=$FMT DATAFACTORY_MARKET_TOKEN=$DFT PHP_CLI_SERVER_WORKERS=4
}
for s in forms:forms data_factory:datafactory; do
  db=${s%%:*}; svc=${s##*:}
  mig=$(ls "$NC/services/$svc-service/database/migrations/"2026_12_11_000001_*market* | head -1)
  (cd "$NC/services/$svc-service" && rm -f bootstrap/cache/config.php && env $(upenv $svc "${PFX}_c_$db") php artisan migrate --force --no-interaction --path="database/migrations/$(basename "$mig")" > "$WORK/logs/migrate-$svc-market.log" 2>&1) \
    || { tail -10 "$WORK/logs/migrate-$svc-market.log"; exit 1; }
done

# ---- 4. 租户库 + 企业登记 + 平台源系统 / 伙伴源系统（seed_tenants.php，线上只读 jdy2_company_1 的表结构）----
php "$HERE/seed_tenants.php" "$SRC/installer-service" "$SRC/packages/jdy-tenant-kit" "$T" "${PFX}_c_company" > "$WORK/logs/seed-tenants.log" 2>&1 || { cat "$WORK/logs/seed-tenants.log"; exit 1; }

# 上游 forms / workflow / print 仓库里提交了过期的 nacos 包实体拷贝（lib.sh fix_vendor_links 同一问题）：换成指向本副本 packages/ 的软链
for s in company forms workflow print datafactory; do
  pkg=$NC/services/$s-service/vendor/newcube/nacos-laravel-support
  if [[ -d "$pkg" && ! -L "$pkg" ]]; then rm -rf "$pkg"; ln -s "$NC/packages/nacos-laravel-support" "$pkg"; fi
done

# ---- 5. 起进程 ----
: > "$WORK/run/pids"
start() { # start <名字> <目录（public 的上级）> [环境…]
  local name=$1 dir=$2; shift 2
  ( cd "$dir/public" && exec env PHP_CLI_SERVER_WORKERS=4 "$@" php -S 127.0.0.1:${P[$name]} -t "$dir/public" "$dir/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php" > "$WORK/logs/php-s-$name.log" 2>&1 ) &
  echo $! >> "$WORK/run/pids"
  # 故障注入用（伙伴链「试装失败 → 修复 → 重提」：停掉 workflow 再拉起）：同一条命令落成脚本（600，含口令，只在 /tmp 工作目录）
  { echo '#!/usr/bin/env bash'; printf 'cd %q && exec env PHP_CLI_SERVER_WORKERS=4 ' "$dir/public"; printf '%q ' "$@"; printf 'php -S 127.0.0.1:%s -t %q %q >> %q 2>&1\n' "${P[$name]}" "$dir/public" "$dir/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php" "$WORK/logs/php-s-$name.log"; } > "$WORK/run/restart-$name.sh"
  chmod 600 "$WORK/run/restart-$name.sh"
}
( exec env E2E_STUB_LOG="$WORK/logs/stub-calls.jsonl" PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:${P[stub]} "$HERE/stub.php" > "$WORK/logs/php-s-stub.log" 2>&1 ) & echo $! >> "$WORK/run/pids"
( exec env PHP_CLI_SERVER_WORKERS=2 php -S 127.0.0.1:${P[users]} "$SRC/installer-service/tests/RealEnv/users_stub.php" > "$WORK/logs/php-s-users.log" 2>&1 ) & echo $! >> "$WORK/run/pids"
for s in market billing partner installer; do start $s "$SRC/$s-service"; done
# 开关全关的 market：同库同代码，.env 换成全关（Laravel 先认进程环境变量，这里逐个覆盖开关）
offenv=(); while IFS='=' read -r k v; do [[ "$k" =~ ^MARKET_.*ENABLED$|^MARKET_ENABLED$ ]] && offenv+=("$k=false"); done < "$SRC/market-service/.env.on"
start market_off "$SRC/market-service" "${offenv[@]}"
for s in company forms workflow print; do
  d=$NC/services/$s-service; rm -f "$d/bootstrap/cache/"{config,packages,services}.php; mkdir -p "$d/storage/logs" "$d/storage/framework/"{cache/data,sessions,views}; : > "$d/storage/logs/laravel.log"
  start $s "$d" $(upenv $s "${PFX}_c_$s")
done
for i in $(seq 1 40); do
  ok=1; for s in market billing partner installer company forms; do [[ "$(curl -s -o /dev/null -w '%{http_code}' "$(U $s)/up" || true)" =~ ^(200|404)$ ]] || ok=0; done
  (( ok )) && break; sleep 0.5
done

# ---- 6. 给用例的环境（600）----
cat > "$WORK/e2e.env" <<EOF
E2E_WORK=$WORK
E2E_MARKET_URL=$(U market)
E2E_MARKET_OFF_URL=$(U market_off)
E2E_BILLING_URL=$(U billing)
E2E_PARTNER_URL=$(U partner)
E2E_INSTALLER_URL=$(U installer)
E2E_STUB_URL=$(U stub)
E2E_MARKET_DIR=$SRC/market-service
E2E_BILLING_DIR=$SRC/billing-service
E2E_PARTNER_DIR=$SRC/partner-service
E2E_INSTALLER_DIR=$SRC/installer-service
E2E_KIT_DIR=$SRC/packages/jdy-tenant-kit
E2E_NEWCUBE_DIR=$NC
E2E_DB_PREFIX=$PFX
E2E_TENANT_PREFIX=$T
E2E_DB_USER=$DBU
E2E_DB_PASS=$DBPASS
E2E_MARKET_GATEWAY_TOKEN=$GT
E2E_MARKET_INTERNAL_TOKEN=$IT
E2E_MARKET_BILLING_CALLBACK_TOKEN=$CB
E2E_BILLING_GATEWAY_TOKEN=$BGT
E2E_BILLING_MARKET_CALLER_TOKEN=$BMC
E2E_INSTALLER_MARKET_TOKEN=$IMT
E2E_PARTNER_INTERNAL_TOKEN=$PIT
E2E_STUB_LOG=$WORK/logs/stub-calls.jsonl
EOF
chmod 600 "$WORK/e2e.env"
echo "E2E_STACK_UP"
