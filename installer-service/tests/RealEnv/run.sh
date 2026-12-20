#!/usr/bin/env bash
# W1（G §5 ④）：HttpProductionWriter 对「真实上游服务代码 + 临时库」跑一次发布与回滚。只在开发服务器 /tmp 下跑，不碰 /opt、线上库。
#
#   bash run.sh <工作目录，如 /tmp/jdy2-b2-W1> <installer-service 副本目录> <jdy-tenant-kit 副本目录>
#
# 前提：<工作目录>/svc/{company,forms,workflow,print}-service 是 /opt/jdy2/newcube/services 下同名目录的 cp -a 副本
#       （含 vendor；删掉 bootstrap/cache/config.php），并已放入 overlay 新文件、打上补丁 57。
# 临时库：MySQL / Mongo 名一律以 jdy2_tmp_b2_W1 开头（中心库 *_c_<服务>，租户库前缀 jdy2_tmp_b2_W1_t），结束时全部 DROP。
# 线上库只做两件只读的事：mysqldump --no-data --single-transaction 取 4 个中心库的表结构；SHOW CREATE TABLE 取 jdy2_company_1 的表结构。
# 服务间口令是本次现生成的随机测试值，只在这几个进程的环境变量里。
set -uo pipefail
WORK=${1:?work dir}; INSTALLER=${2:?installer dir}; KIT=${3:?kit dir}
SVC=$WORK/svc; PFX=jdy2_tmp_b2_W1
TOKEN=$(openssl rand -hex 24)
UNDO_TOKEN=$(openssl rand -hex 24)   # XB2：撤销口专用口令，和服务间口令分开
declare -A PORT=([company]=19207 [forms]=19202 [workflow]=19203 [print]=19212)
DEAD=http://127.0.0.1:9   # 不该被调用的外部依赖（users / rules / billing / partner / crontab …）指向一个没人监听的端口

drop_all() {
  for s in company forms workflow print; do mysql -e "DROP DATABASE IF EXISTS \`${PFX}_c_$s\`"; done
}
drop_all
for s in company forms workflow print; do
  mysql -e "CREATE DATABASE \`${PFX}_c_$s\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  mysqldump --no-data --single-transaction --skip-triggers "jdy2_newcube_$s" | sed -E 's/ AUTO_INCREMENT=[0-9]+//' | mysql "${PFX}_c_$s"
done

PIDS=()
# users-service 替身：company-service 写发布范围前要查成员是否冻结（只读接口），这里统一答「在职」
php -S 127.0.0.1:19206 "$(dirname "$0")/users_stub.php" > "$WORK/php-s-users-stub.log" 2>&1 &
PIDS+=($!)
for s in company forms workflow print; do
  d=$SVC/$s-service; rm -f "$d/bootstrap/cache/config.php"; : > "$d/storage/logs/laravel.log"
  ( cd "$d/public" && exec env APP_ENV=local APP_DEBUG=true LOG_CHANNEL=single CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync \
    DB_CONNECTION=mysql DB_HOST=localhost DB_SOCKET=/var/run/mysqld/mysqld.sock DB_USERNAME=root DB_PASSWORD= \
    DB_DATABASE="${PFX}_c_$s" TENANT_DB_PREFIX="${PFX}_t" TENANT_MYSQL_TEMPLATE_CONNECTION=mysql \
    INTERNAL_SERVICE_TOKEN="$TOKEN" INSTALLER_UNDO_TOKEN="$UNDO_TOKEN" INTERNAL_TOKEN_ENFORCE=true BILLING_ENABLED=false BILLING_URL=$DEAD \
    USERS_SERVICE_URL=http://127.0.0.1:19206 RULES_SERVICE_URL=$DEAD PARTNER_SERVICE_URL=$DEAD CRONTAB_API_BASE_URL=$DEAD BACKEND_URL=$DEAD PLATFORM_BACKEND_URL=$DEAD GOTENBERG_URL=$DEAD \
    WORKFLOW_SERVICE_URL=http://127.0.0.1:${PORT[workflow]} ATOMIC_WORKFLOW_URL=http://127.0.0.1:${PORT[workflow]} \
    COMPANY_SERVICE_URL=http://127.0.0.1:${PORT[company]} ATOMIC_COMPANY_URL=http://127.0.0.1:${PORT[company]} ATOMIC_FORMS_URL=http://127.0.0.1:${PORT[forms]} \
    PHP_CLI_SERVER_WORKERS=4 \
    php -S 127.0.0.1:${PORT[$s]} -t "$d/public" "$d/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php" > "$WORK/php-s-$s.log" 2>&1 ) &
  PIDS+=($!)
done
sleep 2

DB_CONNECTION=sqlite DB_DATABASE=:memory: APP_ENV=testing W1_CENTRAL_COMPANY_DB="${PFX}_c_company" INSTALLER_SERVICES_TOKEN="$TOKEN" INSTALLER_UNDO_TOKEN="$UNDO_TOKEN" W1_PORTS="company=${PORT[company]},forms=${PORT[forms]},workflow=${PORT[workflow]},print=${PORT[print]}" \
  php "$INSTALLER/tests/RealEnv/real_publish_rollback.php" "$INSTALLER" "$KIT" "${PFX}_t"
RC=$?

kill "${PIDS[@]}" 2>/dev/null; sleep 1; pkill -f "php -S 127.0.0.1:192(07|02|03|12|06)" 2>/dev/null
for s in company forms workflow print; do
  if grep -qiE "ERROR|exception" "$SVC/$s-service/storage/logs/laravel.log" 2>/dev/null; then echo "--- $s-service 日志里的错误（前 5 条）"; grep -iE "ERROR|exception" "$SVC/$s-service/storage/logs/laravel.log" | head -5 | cut -c1-400; fi
done
drop_all
echo "== 中心临时库已删除；剩余 jdy2_tmp_b2_W1% 库：$(mysql -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE '${PFX}%'")"
exit $RC
