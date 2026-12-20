# run.sh <base|new>
export TREE=$1; cd /srv/jdy-work/CP; . ./db.env
rm -f e2e/inbox.jsonl; rm -rf e2e/inbox-rt; mkdir -p e2e/inbox-rt
export APP_ENV=local APP_DEBUG=false APP_KEY=base64:Qm9ndXNUZXN0S2V5Rm9yUGFydG5lclNlcnZpY2UxMjM= APP_TIMEZONE=Asia/Shanghai CACHE_STORE=file SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LOG_CHANNEL=single \
 DB_DATABASE=wrap_CP_e2e PARTNER_GATEWAY_TOKEN=test-gateway-token PARTNER_INTERNAL_TOKEN=test-internal-token INTERNAL_SERVICE_TOKEN=test-service-token PARTNER_PLATFORM_COMPANY_IDS=1 PARTNER_FILES_ADMIN_ANY=false \
 BILLING_URL=http://127.0.0.1:18950 BILLING_INTERNAL_TOKEN=x OSS_SERVICE_URL=http://127.0.0.1:18950 PARTNER_NOTIFY_INBOX_URL=http://127.0.0.1:18952/ PARTNER_NOTIFY_SMS_URL=http://127.0.0.1:18950/sms \
 PARTNER_TENANT_DB_PREFIX=wrap_CP_t_ PARTNER_RO_DB_USERNAME=wrap_CP PARTNER_RO_DB_PASSWORD=$DB_PASSWORD PARTNER_CENTRAL_DB=wrap_CP_e2e
cd $TREE/partner-service; php artisan cache:clear >/dev/null; php artisan migrate:fresh --seed --force > ../../log/e2e.mig.log 2>&1 || { tail -20 ../../log/e2e.mig.log; exit 1; }
for s in CoreSeeder FlowSeeder ScoreSeeder; do php artisan db:seed --class=$s --force >/dev/null 2>&1; done
for c in 1 100 200 210 300; do mysql -h127.0.0.1 -u$DB_USERNAME -p$DB_PASSWORD -e "DROP TABLE IF EXISTS wrap_CP_t_$c.iam_user" 2>/dev/null; done
php ../../e2e/seed.php > ../../e2e/seed.json; cat ../../e2e/seed.json; echo
export PHP_CLI_SERVER_WORKERS=4; (cd public; php -S 127.0.0.1:18951 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php > ../../../log/e2e.srv.log 2>&1 &) ; php -S 127.0.0.1:18952 ../../e2e/inbox.php > ../../log/e2e.inbox.log 2>&1 &
sleep 2; node ../../e2e/walk.mjs
