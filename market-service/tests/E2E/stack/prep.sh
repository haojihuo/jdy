#!/usr/bin/env bash
# MD 端到端准备（服务器上，up.sh 之前跑一次）：$WORK/src 已经由本机 rsync 好（market / billing / partner / installer / packages / overlay / ai / docgen / server，不带 vendor 与 .env）。
#   本机：rsync -az --delete --exclude vendor --exclude node_modules --exclude '.env' --exclude 'storage/logs/*' \
#           market-service billing-service partner-service installer-service packages overlay ai-service docgen-service server root@<host>:$WORK/src/
#   服务器：bash $WORK/src/market-service/tests/E2E/stack/prep.sh $WORK
# vendor 从 /opt cp -a（不软链）再 composer install 补齐；installer 的 vendor/jdy2/tenant-kit 换成本地 kit 拷贝；
# 上游 = /opt/jdy2/newcube HEAD 的 git archive（只读）+ overlay rsync + patch-upstream.mjs。不改 /opt、/etc。
set -euo pipefail
WORK=${1:?work dir}; [[ "$WORK" =~ ^/tmp/jdy2-mkt-(MD|ME)/ ]] || exit 2
cd "$WORK"
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 HOME=/root
for s in billing partner installer ai docgen; do rm -rf src/$s-service/vendor; cp -a /opt/jdy2/$s-service/vendor src/$s-service/; done
rm -rf src/market-service/vendor; cp -a /opt/jdy2/billing-service/vendor src/market-service/
for s in market billing partner installer; do (cd src/$s-service && composer install --no-scripts -q > "$WORK/composer-$s.log" 2>&1); done
rm -rf src/installer-service/vendor/jdy2/tenant-kit && cp -a src/packages/jdy-tenant-kit src/installer-service/vendor/jdy2/tenant-kit && rm -rf src/installer-service/vendor/jdy2/tenant-kit/vendor
(cd src/installer-service && composer dump-autoload -q)
rm -rf src/packages/jdy-tenant-kit/vendor; cp -a src/installer-service/vendor src/packages/jdy-tenant-kit/vendor
(cd src/packages/jdy-tenant-kit && composer dump-autoload -q)
rm -rf newcube; mkdir -p newcube && git -C /opt/jdy2/newcube archive HEAD | tar -x -C newcube
rsync -a src/overlay/newcube/ newcube/
cp -a /opt/jdy2/newcube/backend/vendor newcube/backend/
for s in forms-service datafactory-service company-service print-service workflow-service; do cp -a /opt/jdy2/newcube/services/$s/vendor newcube/services/$s/ 2>/dev/null || true; done
cp -a /opt/jdy2/newcube/packages newcube/ 2>/dev/null || true
node src/overlay/patch-upstream.mjs --newcube "$WORK/newcube" > "$WORK/patch-upstream.log" 2>&1
echo PREP_OK
