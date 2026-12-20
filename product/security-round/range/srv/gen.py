#!/usr/bin/env python3
"""在 jdy-safe-run 里跑：生成靶场的全部配置（.env、nginx、php-fpm、消息中心、二维码、Mongo 口令）。
口令第一次生成后存 run/secrets.json（600），以后一直用同一套；改配置只要重跑。不打印任何口令。"""
import hashlib, json, os, re, secrets, base64, subprocess, sys
R = os.environ['R']; D = f'/srv/jdy-work/{R}'; A = f'{D}/app'; RUN = f'{D}/run'; DBP = f'wrap_{R}_'
BASE = 26000 if R == 'RG' else 26000 + 1000 * int(R[2:])
def P(p): return {8081: BASE+81, 8082: BASE+82, 5174: BASE+174, 27017: BASE+17, 5432: BASE+32}.get(p, BASE + p - 9000)
STUB = BASE + 400; FRONT = f'http://127.0.0.1:{P(5174)}'; N = f'http://127.0.0.1:{STUB}'; MG = P(27017)
os.umask(0o077)
NC = 'newcube/services'
SVCS = [l.split() for l in subprocess.run(['bash', '-c', f'R={R}; . {D}/range/srv/lib.sh; printf "%s\\n" "${{SVCS[@]}}"'], capture_output=True, text=True, check=True).stdout.splitlines()]
port = {s[0]: P(int(s[1])) for s in SVCS}; U = {k: f'http://127.0.0.1:{v}' for k, v in port.items()}
U.update(crontab=f'http://127.0.0.1:{P(9217)}', qr=f'http://127.0.0.1:{P(9218)}', zhenyin=f'http://127.0.0.1:{P(9240)}')
S = {}; sp = f'{RUN}/secrets.json'
if os.path.exists(sp): S = json.load(open(sp))
def T(k, n=24):
    if k not in S: S[k] = secrets.token_hex(n)
    return S[k]
db = dict(l.strip().split('=', 1) for l in open(f'{RUN}/db.env') if '=' in l)
enforce = os.path.exists(f'{RUN}/enforce') and open(f'{RUN}/enforce').read().strip() == 'on'
ov = []
if os.path.exists(f'{RUN}/override.env'):
    for l in open(f'{RUN}/override.env'):
        m = re.match(r'^(?:([a-z]+):)?([A-Z0-9_]+)=(.*)$', l.strip())
        if m: ov.append(m.groups())
ENF = 'true' if enforce else 'false'
mongo = f"mongodb://wrap_{R}:{T('mongo')}@127.0.0.1:{MG}/?authSource=admin"
for d in ('keys', 'pkg/packages', 'pkg/exports', 'pkg/snapshots', 'spool', 'logs', 'fpm', 'ngx', 'tmp', 'pay', 'deleg', 'cron'): os.makedirs(f'{RUN}/{d}', exist_ok=True)
G = dict(APP_ENV='production', APP_DEBUG='false', APP_LOCALE='zh_CN', APP_FALLBACK_LOCALE='en', LOG_CHANNEL='single', LOG_LEVEL='info', DB_CONNECTION='mysql', DB_HOST='127.0.0.1', DB_PORT='3306',
  DB_USERNAME=db['DB_USERNAME'], DB_PASSWORD=db['DB_PASSWORD'], CACHE_STORE='file', SESSION_DRIVER='array', QUEUE_CONNECTION='sync', AI_QUEUE_CONNECTION='sync', FILESYSTEM_DISK='local', BROADCAST_CONNECTION='log',
  NACOS_REGISTER_ENABLED='false', NACOS_SERVER_ADDR='', MICROSERVICES_MODE='microservices', ATOMIC_MODE='remote', MOCK_DESIGNER_USER_ENABLED='false', PLATFORM_COMPANY_ID='1',
  TENANT_DB_PREFIX=f'{DBP}company_', TENANT_MYSQL_TEMPLATE_CONNECTION='mysql', TENANT_APP_TABLE_PREFIX='system_', TENANT_FORMS_PER_APP='false', TENANT_PRINT_PER_APP='true',
  MONGODB_HOST='127.0.0.1', MONGODB_PORT=str(MG), MONGODB_USERNAME=f'wrap_{R}', MONGODB_PASSWORD=T('mongo'), MONGODB_AUTHENTICATION_DATABASE='admin', MONGODB_DSN=mongo, MONGODB_URI=mongo, MONGODB_DATABASE=f'{DBP}newcube', MONGODB_DF_DATABASE=f'{DBP}dfm',
  DB_TENANT_HOST='127.0.0.1', DB_TENANT_PORT='3306', DB_TENANT_USERNAME=db['DB_USERNAME'], DB_TENANT_PASSWORD=db['DB_PASSWORD'], CENTER_COMPANY_DB=f'{DBP}newcube_company',
  BACKEND_URL=U['gateway'], PLATFORM_BACKEND_URL=U['gateway'], GATEWAY_INTERNAL_URL=U['gateway'], GATEWAY_URL=U['gateway'], JDY2_GATEWAY_URL=U['gateway'], MARKET_GATEWAY_INTERNAL_URL=U['gateway'], AI_GUIDE_GATEWAY_URL=U['gateway'], MICROSERVICES_INTERNAL_BASE=U['gateway'],
  AI_SELF_URL=U['ai'], BILLING_URL=U['billing'], MARKET_URL=U['market'], PARTNER_URL=U['partner'], INSTALLER_URL=U['installer'], DATA_FACTORY_SERVICE_URL=U['datafactory'], LOG_SERVICE_URL=U['log'], SITE_INTERNAL_URL=U['site'], SITE_OPS_URL=U['ops'], SITE_CUSTOPS_URL=U['custops'],
  JDY2_USERS_URL=U['users'], JDY2_COMPANY_URL=U['company'], JDY2_FORMS_URL=U['forms'], ATOMIC_CRONTAB_URL=U['crontab'], CRONTAB_API_BASE_URL=U['crontab'], CRON_SERVER_BASE_URL=U['crontab'], CRON_CALLBACK_BASE_URL=U['gateway'],
  ATOMIC_HARDSYS_URL=N, ATOMIC_ORDERS_URL=N, ATOMIC_EDITION_URL=N, GOTENBERG_URL=N,
  SMS_DRIVER='smsbao', SMS_BAO_ENDPOINT=f'{N}/sms', SMS_BAO_USER='range', SMS_BAO_PASSWORD='range', MAIL_MAILER='log', MAIL_FROM_ADDRESS='range@example.invalid',
  WEIXIN_API_BASE_URL=f'{N}/weixin', WEIXIN_CALLBACK_BASE_URL=FRONT, WEIXIN_DOMAIN_VERIFY_BASE_URL=FRONT, WECHAT_OPEN_APP_ID='wxopenrange', WECHAT_OPEN_APP_SECRET=T('wxopen'), MP_APPID='wxmprange', MP_APPSECRET=T('mp'),
  DEEPSEEK_BASE_URL=f'{N}/llm', ZHIPU_BASE_URL=f'{N}/llm', KIMI_BASE_URL=f'{N}/llm', MOONSHOT_BASE_URL=f'{N}/llm', DASHSCOPE_BASE_URL=f'{N}/llm', DEEPSEEK_API_KEY='sk-range', ZHIPU_API_KEY='range.range', KIMI_API_KEY='sk-range', MOONSHOT_API_KEY='sk-range', DASHSCOPE_API_KEY='sk-range',
  HAZARD_API_URL=f'{N}/hazard', HAZARD_API_KEY='range', TENCENT_OCR_SECRET_ID='range', TENCENT_OCR_SECRET_KEY='range', TENCENT_ASR_SECRET_ID='range', TENCENT_ASR_SECRET_KEY='range',
  WPS_ENDPOINT=f'{N}/wps-cloud', WPS_APP_ID='AKRANGE', WPS_APP_SECRET=T('wps'), WEBOFFICE_PUBLIC_BASE=f'{FRONT}/wps', WEBOFFICE_FETCH_ALLOW_HOSTS='127.0.0.1',
  MQTT_HOST='127.0.0.1', MQTT_PORT=str(P(9219)), JDY2_LOG_SPOOL_DIR=f'{RUN}/spool', OSS_PUBLIC_URL=FRONT, JDY2_PUBLIC_BASE=FRONT, PUBLIC_BASE_URL=FRONT, OSS_DEFAULT_DRIVER='local', OSS_LOCAL_DISK='public', OSS_RAW_TOKEN=T('ossraw'),
  CRON_CALLBACK_SECRET=T('croncb'), CRON_SYNC_ENABLED='true', DF_REQUIRE_COMPANY_HEADER='true', INTERNAL_SERVICE_TOKEN=T('internal'), INTERNAL_TOKEN_ENFORCE=ENF, GATEWAY_TOKEN_ENFORCE=ENF, DOCGEN_GATEWAY_TOKEN_STRICT=ENF, INTERNAL_GUARD_MODE='enforce' if enforce else 'log', DEFAULT_PROVISION_PASSWORD='123456', LOG_SHARED_TOKEN_MODE='off' if enforce else 'compat',
  INSTALLER_UNDO_TOKEN=T('undo'), INSTALLER_INTERNAL_TOKEN=T('installer'), INSTALLER_MARKET_TOKEN=T('installer_market'), INSTALLER_DISPATCH_ENABLED='true', INSTALLER_LANE_MARKET_WORKERS='1', SANDBOX_GRANT_COMMAND=f'{RUN}/grant-stub.sh',
  AI_INTERNAL_TOKEN=T('ai'), GATEWAY_INTERNAL_TOKEN=T('ai'), DOCGEN_INTERNAL_TOKEN=T('docgen'), DOCGEN_GATEWAY_TOKEN=T('docgen_gw'), FORMS_MARKET_TOKEN=T('fmt'), DATAFACTORY_MARKET_TOKEN=T('dfmt'), AI_MARKET_TOKEN=T('aimt'), DOCGEN_MARKET_TOKEN=T('dgmt'),
  CRONTAB_MARKET_URL=U['crontab']+'/web/jdy2_market.php', CRONTAB_MARKET_TOKEN=T('ctmt'), QRSTUDIO_MARKET_URL=U['qr']+'/internal/market', QRSTUDIO_MARKET_TOKEN=T('qrmt'),
  PARTNER_GATEWAY_TOKEN=T('pgw'), PARTNER_INTERNAL_TOKEN=T('pint'), PARTNER_BILLING_CALLBACK_TOKEN=T('pcb'), PARTNER_NOTIFY_TOKEN=T('pnotify'), PARTNER_NOTIFY_INBOX_URL=U['crontab']+'/web/jdy2_partner_notify.php', PARTNER_NOTIFY_SMS_URL=U['users']+'/api/v1/internal/jdy2/notify-sms',
  PARTNER_SIGNAL_SALT=T('psalt'), PARTNER_CENTRAL_DB=f'{DBP}newcube_company', PARTNER_TENANT_DB_PREFIX=f'{DBP}company_', PARTNER_RO_USERS_DB=f'{DBP}newcube_users', REFERRAL_USERS_DB=f'{DBP}newcube_users', PARTNER_RO_DB_HOST='127.0.0.1', PARTNER_RO_DB_PORT='3306', PARTNER_RO_DB_USERNAME=db['DB_USERNAME'], PARTNER_RO_DB_PASSWORD=db['DB_PASSWORD'],
  PARTNER_SYSTEM_OPERATOR_ID='1', PARTNER_PLATFORM_COMPANY_IDS='1', PARTNER_DELEGATION_ENABLED='true', PARTNER_SANDBOX_ENABLED='true', PARTNER_REFERRAL_ENABLED='true', PARTNER_PROMO_VIDEO_ENABLED='true', REFERRAL_REGISTER_MODE='open', REFERRAL_PUBLIC_BASE=FRONT,
  PROMO_ZHENYIN_BASE_URL=U['zhenyin'], PROMO_ZHENYIN_API_KEY=T('zykey'), PROMO_ZHENYIN_WEBHOOK_SECRET=T('zyhook'), PROMO_CALLBACK_BASE=U['partner'], PROMO_STORAGE='local',
  BILLING_ENABLED='true', BILLING_ENFORCE='false', BILLING_UPSTREAM_SYNC='true', BILLING_PLATFORM_COMPANY_IDS='1', BILLING_GATEWAY_TOKEN=T('bgw'), BILLING_PARTNER_CALLER_TOKEN=T('bpc'), BILLING_MARKET_CALLER_TOKEN=T('bmc'), BILLING_PUBLIC_BASE_URL=FRONT,
  BILLING_PARTNER_CALLBACK_URL=U['partner']+'/api/v1/internal/partner/billing-callback', BILLING_PARTNER_INTERNAL_TOKEN=T('pint'), BILLING_PARTNER_CALLBACK_TOKEN=T('pcb'), BILLING_PARTNER_SERVICE_URL=U['partner'],
  BILLING_MARKET_CALLBACK_URL=U['market']+'/api/v1/internal/market/billing-callback', BILLING_MARKET_CALLBACK_TOKEN=T('mcb'), BILLING_MARKET_INTERNAL_TOKEN=T('mint'), BILLING_MARKET_SERVICE_URL=U['market'], BILLING_MARKETPLACE_ENABLED='true', BILLING_SETTLEMENT_CYCLE_MODE='MONTHLY_ONLY',
  BILLING_BANK_ACCOUNT_NAME='靶场测试户名', BILLING_BANK_ACCOUNT_NO='0000000000000000', BILLING_BANK_NAME='靶场测试银行',
  WECHAT_PAY_BASE_URL=f'{N}/wx', WECHAT_PAY_APP_ID='wxrange', WECHAT_PAY_MCH_ID='1900000001', WECHAT_PAY_SERIAL_NO='RANGE01', WECHAT_PAY_API_V3_KEY=T('wxv3', 16), WECHAT_PAY_PRIVATE_KEY_PATH=f'{RUN}/pay/merchant.key', WECHAT_PAY_PUBLIC_KEY_ID='PUB_KEY_ID_0119000001092024', WECHAT_PAY_PUBLIC_KEY_PATH=f'{RUN}/pay/platform.pub', WECHAT_PAY_NOTIFY_URL=f'{FRONT}/api/v1/billing/notify/wechat',
  ALIPAY_BASE_URL=f'{N}/alipay', ALIPAY_APP_ID='2021000000000000', ALIPAY_PRIVATE_KEY_PATH=f'{RUN}/pay/merchant.key', ALIPAY_PUBLIC_KEY_PATH=f'{RUN}/pay/platform.pub', ALIPAY_NOTIFY_URL=f'{FRONT}/api/v1/billing/notify/alipay',
  MARKET_GATEWAY_TOKEN=T('mgw'), MARKET_INTERNAL_TOKEN=T('mint'), MARKET_BILLING_CALLBACK_TOKEN=T('mcb'), MARKET_PLATFORM_COMPANY_IDS='1', MARKET_SYSTEM_OPERATOR_ID='1', MARKET_RO_DB_HOST='127.0.0.1', MARKET_RO_DB_PORT='3306', MARKET_RO_DB_USERNAME=db['DB_USERNAME'], MARKET_RO_DB_PASSWORD=db['DB_PASSWORD'],
  MARKET_CENTRAL_DB=f'{DBP}newcube_company', MARKET_NOTIFY_INBOX_URL=U['crontab']+'/web/jdy2_partner_notify.php', MARKET_LICENSE_ENFORCE='off', MARKET_BUNDLE_DISCOUNT_MAX_PCT='40', MARKET_REVIEW_ORIGIN_COMPANY_ID='1', MARKET_SIGN_KEY_ID='range', MARKET_SIGN_KEY_PATH=f'{RUN}/keys/sign.key', MARKET_PKG_ENC_KEY_PATH=f'{RUN}/keys/pkg.key',
  MARKET_PACKAGE_DIR=f'{RUN}/pkg/packages', MARKET_EXPORT_DIR=f'{RUN}/pkg/exports', MARKET_SNAPSHOT_DIR=f'{RUN}/pkg/snapshots', MARKET_DISTRIBUTION_SIGN_KEY=T('mdist'), MARKET_DISTRIBUTION_LINK_BASE=FRONT, SITE_KIT_INTERNAL_TOKEN=T('site_kit'),
  JDY2_REGISTER_MODE='open', AUTH_PUBLIC_SMS_FLOWS='on', OSS_UPLOAD_ALLOWLIST_ENFORCE='true',
  JDY2_CUSTOMER_STATS_TOKEN=T('stats'), CS_CUSTOMER_STATS_TOKEN=T('stats'), CUSTOPS_GATEWAY_TOKEN=T('csgw'), SITE_CUSTOPS_GATEWAY_TOKEN=T('csgw'), CUSTOMER_CENTER_ENABLED='true', CUSTOMER_SUPPORT_VIEW_ENABLED='true', LOG_CENTER_ENABLED='true',
  LOG_GATEWAY_TOKEN=T('log_gw'), LOG_HASH_KEY=T('log_hash'), LOG_READER_DB_USERNAME=db['DB_USERNAME'], LOG_READER_DB_PASSWORD=db['DB_PASSWORD'], LOG_SYNC_ENABLED='true', LOG_SYNC_DB_PREFIX=DBP, LOG_PARTITIONS_IN_APP='true', LOG_TAIL_DIR=f'{A}/run/logtail',
  OPS_GATEWAY_TOKEN=T('ops_gw'), OPS_INTERNAL_TOKEN=T('ops_int'), OPS_VERIFY_SECRET=T('ops_verify'), SITE_OPS_INTERNAL_TOKEN=T('ops_int'), OPS_PLATFORM_COMPANY_IDS='1', OPS_AUTO_ENROLL_SUPER='false', OPS_STAFF_MAP_PATH=f'{A}/run/ops/staff-map.json', JDY2_OPS_STAFF_MAP=f'{A}/run/ops/staff-map.json', JDY2_OPS_RBAC_ENFORCE='shadow', JDY2_OPS_STEPUP_ENFORCE='shadow', OPS_STEPUP_ENFORCE='on',
  OPS_CONFIG_REGISTRY_FILE=f'{A}/bin/config-registry.json', OPS_CONFIG_STATUS_FILE=f'{A}/run/config-status.json', OPS_CONFIG_PROBE_DIR=f'{A}/run/config-probe',
  PAGE_INTERNAL_TOKEN=T('page'), PAGE_INTERNAL_AI_TOKEN=T('page_ai'), PAGE_BUILD_DRIVER='process', PAGE_SHOT_DRIVER='off', PAGE_PLATFORM_COMPANY_IDS='1', SITE_GATEWAY_TOKEN=T('site_gw'), SITE_ENABLED='true', SITE_AI_ENABLED='true', SITE_DELEGATE_ENABLED='true', SITE_PARTNER_KIT_ENABLED='true', SITE_PUBLIC_FORM_ENABLED='true', SITE_PUBLIC_BASE=FRONT, SITE_BASE_DOMAIN='', SITE_PUBLISH_ROOT=f'{A}/site-publish', SITE_PLATFORM_COMPANY_IDS='1',
  SURVEY_PUBLIC_BASE=f'{FRONT}/s', SURVEY_PLATFORM_COMPANY_IDS='1', SURVEY_MENU_INJECT='true', MARKET_MENU_INJECT='true', HS_MENU_INJECT='false', HS_BRIDGE_TOKEN=T('hs'),
  BRIDGE_INTERNAL_TOKEN=T('bridge'), BRIDGE_INBOUND_SECRET=T('br_in'), BRIDGE_OUTBOUND_SECRET=T('br_out'), BRIDGE_PUBLIC_BASE=FRONT, BRIDGE_PUBLIC_PREFIX='/bridge-api', BRIDGE_PEER_BASE=f'{N}/peer', BRIDGE_PEER_LANDING=f'{N}/peer/landing', BRIDGE_PLATFORM_COMPANY_IDS='1', BRIDGE_FRAME_ANCESTORS='https://peer.invalid', BRIDGE_AUTO_LINK_TENANT='true', BRIDGE_ALLOW_SUPER_ADMIN='false',
  CS_PLATFORM_COMPANY_IDS='1', CS_OPS_TOKEN=T('csops'), JDY2_CUSTOPS_OPS_TOKEN=T('csops'), CS_OPS_SERVICE_TOKEN=T('ops_int'), CS_OPS_SERVICE_URL=U['ops'], CS_OPS_BILLING_URL=U['billing'], CS_OPS_COMPANY_URL=U['company'], CS_OPS_PARTNER_URL=U['partner'], CS_NOTIFY_INBOX_URL=U['crontab']+'/web/jdy2_partner_notify.php', CS_NOTIFY_TOKEN=T('internal'), TENANT_MONGODB_ENABLED='true')
for k in 'users company forms workflow print rules oss datafactory ai docgen billing partner market page survey weboffice bridge ops log custops site metadata orchestration'.split():
    G[f'ATOMIC_{k.upper()}_URL'] = U[k]; G.setdefault(f'{k.upper()}_SERVICE_URL', U[k])
for f in 'ENABLED PARTNER_LISTING_ENABLED SUBSCRIPTION_ENABLED UPGRADE_MERGE_ENABLED AUTO_RENEW_ENABLED SERVICE_PRODUCTS_ENABLED SERVICE_STANDALONE_ENABLED SOLUTION_BUNDLE_ENABLED JOINT_BUNDLE_ENABLED ADDON_BUNDLE_ENABLED CURATED_SUBSIDY_ENABLED CART_ENABLED FLASH_SALE_ENABLED PAID_PROMOTION_ENABLED SELF_APPLY_ENABLED QA_ENABLED OBJECTS_BATCH2_ENABLED COUPON_ENABLED QUOTE_ENABLED REGIONAL_PRICING_ENABLED MARKETPLACE_ENABLED EDITION_GIFT_PARTNER_ENABLED DEMO_TRIAL_ENABLED DISTRIBUTION_ENABLED SITE_ITEMS_ENABLED'.split(): G['MARKET_'+f] = 'true'
src_int = 'COMPANY USERS FORMS WORKFLOW PRINT DATAFACTORY OSS'.split()
for k in src_int + 'PAGE SURVEY BILLING PARTNER MARKET INSTALLER AI DOCGEN WEBOFFICE'.split():
    G[f'CS_SRC_{k}_URL'] = U[k.lower()]; G[f'CS_SRC_{k}_TOKEN'] = T('internal') if k in src_int else (T('ai') if k == 'AI' else '')
LOGSRC = ['gateway', 'ai', 'survey', 'page', 'custops', 'ops', 'site']
G['JDY2_OPS_IDENTITY_KEY'] = G['OPS_IDENTITY_KEY'] = T('ops_identity')   # XF 证件摘要密钥：所有服务同一把（ops 读 OPS_IDENTITY_KEY，正式站由 36 脚本从 jdy2.conf 的 JDY2_ 名字转过去）
G['LOG_SOURCE_TOKENS'] = ','.join(f"{s}:{hashlib.sha256(T('log_'+s).encode()).hexdigest()}" for s in LOGSRC)
def q(v): v = str(v); return '"' + v.replace('\\', '\\\\').replace('"', '\\"').replace('$', '\\$') + '"' if re.search(r'[\s#"$]', v) else v
TZ8 = 'market billing partner installer docgen site custops log ops survey page weboffice bridge'.split()
with open(f'{RUN}/services', 'w') as sf:
    for name, p0, dr, suf in SVCS:
        e = dict(G); e.update(APP_NAME=f'range-{name}', APP_URL=FRONT if name in ('gateway', 'oss') else U[name], DB_DATABASE=DBP+suf, APP_TIMEZONE='Asia/Shanghai' if name in TZ8 else 'UTC', SERVICE_HOST='127.0.0.1', SERVICE_PORT=port[name],
            BILLING_SERVICE_NAME=name+'-service', BILLING_INTERNAL_TOKEN=T('bpc') if name == 'partner' else T('bmc') if name == 'market' else T('bint'), LOG_SERVICE_NAME=name, LOG_INTERNAL_TOKEN=T('log_'+name) if name in LOGSRC else T('log_int'),
            TENANT_DB_ENABLED='false' if name == 'gateway' else 'true', TENANT_APP_DB_ENABLED='true' if name == 'print' else 'false')
        if name == 'billing': e['BILLING_INTERNAL_TOKEN'] = T('bint')
        if name == 'log': e.pop('LOG_CENTER_ENABLED')
        S.setdefault('key_'+name, 'base64:'+base64.b64encode(secrets.token_bytes(32)).decode()); e['APP_KEY'] = S['key_'+name]
        for sv, k, v in ov:
            if sv in (None, name): e[k] = v
        open(f'{A}/{dr}/.env', 'w').write('# 靶场生成，别手改（改用 range.sh set）\n' + ''.join(f'{k}={q(v)}\n' for k, v in e.items())); sf.write(f'{name} {port[name]} {dr}\n')
# 支付商户 / 平台密钥对、替身配置
for k in ('merchant', 'platform'):
    if not os.path.exists(f'{RUN}/pay/{k}.key'):
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:2048', '-out', f'{RUN}/pay/{k}.key'], check=True, stderr=subprocess.DEVNULL); subprocess.run(['openssl', 'pkey', '-in', f'{RUN}/pay/{k}.key', '-pubout', '-out', f'{RUN}/pay/{k}.pub'], check=True)
if not os.path.exists(f'{RUN}/keys/pkg.key'): open(f'{RUN}/keys/pkg.key', 'wb').write(secrets.token_bytes(32))
if not os.path.exists(f'{RUN}/keys/sign.key'): subprocess.run(['php', '-r', 'require $argv[1]; Jdy2\\TenantKit\\Archive\\Signer::generateKeyFiles("sign.key","sign.pub");', f'{A}/installer-service/vendor/autoload.php'], cwd=f'{RUN}/keys', check=True)
open(f'{RUN}/grant-stub.sh', 'w').write('#!/bin/sh\necho OK\n'); os.chmod(f'{RUN}/grant-stub.sh', 0o700)
# 消息中心
C = f'{A}/crontab'
def php(v): return 'array(' + ','.join(f'{json.dumps(k)}=>{php(x)}' for k, x in v.items()) + ')' if isinstance(v, dict) else 'array(' + ','.join(php(x) for x in v) + ')' if isinstance(v, list) else str(v) if isinstance(v, int) else "'" + str(v).replace('\\', '\\\\').replace("'", "\\'") + "'"
def cfg(f, v, mode=None):
    p = f'{C}/{f}'
    if mode: open(p, 'a').close(); os.chmod(p, mode)   # 有口令的先收权限再写（同 14-crontab.sh）
    open(p, 'w').write('<?php\nreturn ' + php(v) + ';\n')
    if mode: os.chmod(p, mode)
dbc = dict(host='127.0.0.1', username=db['DB_USERNAME'], password=db['DB_PASSWORD'], port=3306)
cfg('configs/db.php', dict(db=dict(dbc, dbname=DBP+'crontab'), company=dbc)); cfg('configs/jdy2_guard_config.php', dict(mode='enforce', platform_company_id=1, factory_url_prefixes=[U['gateway']+'/api/v1/data-factory/'], runtime_dir=f'{C}/runtime', gateway_url=U['gateway'], internal_token=T('internal')), 0o640)   # gateway_url、internal_token 同正式站 14-crontab.sh（网关内网地址 + INTERNAL_SERVICE_TOKEN），少了企业任务全 502 scope_unavailable
cfg('configs/jdy2_billing_config.php', dict(url=U['billing'], token=T('bint'), runtime_dir=f'{C}/runtime/jdy2-billing')); cfg('configs/jdy2_market_config.php', dict(token=T('ctmt'), runtime_dir=f'{C}/runtime/jdy2-market')); cfg('configs/jdy2_partner_notify_config.php', dict(token=T('pnotify'), internal_token=T('internal'), runtime_dir=f'{C}/runtime/jdy2-partner-notify'))
ex = open(f'{C}/mqtt/config.php.example').read(); tail = ex.split('\n);\n', 1)[1] if '\n);\n' in ex else ''
open(f'{C}/mqtt/config.php', 'w').write("<?php\nrequire('phpMQTT.php');\n$mqttConfig = " + php(dict(server='127.0.0.1', port=P(9219), username='rangepub', password=T('mqtt'), topic_prefix='admin/push')) + ";\n" + tail)
for root, _, fs in os.walk(C):
    if any(x in root for x in ('/vendor', '/runtime', '/upload', '/static')): continue
    for f in fs:
        if not f.endswith('.php'): continue
        t = open(f'{root}/{f}', errors='surrogateescape').read(); t2 = t.replace('jdy2_company_', f'{DBP}company_').replace('https://cloud.jdyclouds.com/', FRONT+'/')
        t2 = re.sub(r"('URL_(?:API|CLOUD|CUBE)' => ')https?://[^'/]+/", lambda m: m.group(1)+FRONT+'/', t2); t2 = re.sub(r"'https?://[0-9a-z.:-]+/crontab/'", f"'{FRONT}/crontab/'", t2)
        if t2 != t: open(f'{root}/{f}', 'w', errors='surrogateescape').write(t2)
# 二维码
jq = 'useUnicode=true&characterEncoding=utf8&serverTimezone=Asia/Shanghai&allowPublicKeyRetrieval=true&useSSL=false'
QC = f'{A}/qrstudio/conf'
json.dump(dict(QR_DB_URL=f'jdbc:mysql://127.0.0.1:3306/{DBP}qrstudio?{jq}', QR_DB_USERNAME=db['DB_USERNAME'], QR_DB_PASSWORD=db['DB_PASSWORD'], QR_TENANT_DB_URL_TEMPLATE=f'jdbc:mysql://127.0.0.1:3306/{DBP}%s?{jq}', QR_TENANT_DB_USERNAME=db['DB_USERNAME'], QR_TENANT_DB_PASSWORD=db['DB_PASSWORD'], QR_PUBLIC_BASE_URL=f'{FRONT}/qr', QR_CUBE_BASE_URL=U['gateway'], QR_CUBE_BEARER_TOKEN='', QR_MOBILE_H5_ORIGIN=FRONT, QR_MOBILE_H5_DEPLOY_PATH='/m', QRSTUDIO_MARKET_TOKEN=T('qrmt')), open(f'{QC}/env.json', 'w'))
open(f'{QC}/application-local.yml', 'w').write(f'''server:
  port: {P(9218)}
  address: 127.0.0.1
spring:
  datasource:
    hikari:
      maximum-pool-size: 3
      minimum-idle: 1
qrstudio:
  cors:
    allowed-origins:
      - {FRONT}
  cube:
    enabled: true
  auth:
    enabled: true
    app-code: qrstudio
    required-permission: qrCodeSettings
    required-menu-route-key: basic-settings_qr-code
logging:
  file:
    name: {RUN}/logs/qrstudio.log
''')
open(f'{A}/qrstudio/frontend/js/config.local.js', 'w').write(f'export const config = {{ apiBaseUrl: "{FRONT}/qr/api/v1", hostAllowedOrigins: ["{FRONT}"], allowDevHostOrigins: false, useMock: false, treatAsLocal: false, hostAuthWaitMs: 8000, timeout: 15000 }};\n')
# nginx：照正式站同一份模板渲染出来的站点配置改端口、路径
nx = f'{RUN}/ngx'; lim = any(k == 'NGX_LIMIT' and v == 'on' for _, k, v in ov); [os.remove(f'{nx}/{f}') for f in os.listdir(nx)]
# 按被测版本选模板：ngx/ 是 R16（正式站现版）的一整套；ngx-<版本>/ 里有的同名文件优先（R17 换了 3 个）
VER = open(f'{D}/src_in.ver').read().strip() if os.path.exists(f'{D}/src_in.ver') else open(f'{D}/src_in/VERSION').read().split()[0]; base = f'{D}/range/ngx'; over = f'{D}/range/ngx-{VER}'; import hashlib; used = {}
if VER != 'R16' and not os.path.isdir(over): sys.exit(f'没有 {VER} 的 nginx 模板（range/ngx-{VER}），不猜，停下')
for f in sorted(set(os.listdir(base)) | set(os.listdir(over) if os.path.isdir(over) else [])):
    sf = f'{over}/{f}' if os.path.isfile(f'{over}/{f}') else f'{base}/{f}'; t = open(sf).read(); used[f] = [os.path.relpath(sf, f'{D}/range'), hashlib.md5(t.encode()).hexdigest()]
    t = t.replace('/etc/nginx/conf.d/', nx+'/').replace('/run/php-fpm/', f'{RUN}/fpm/').replace('/var/log/nginx/', f'{RUN}/logs/ngx-').replace('/opt/jdy2', A)
    t = re.sub(r'(127\.0\.0\.1:)(\d{4})\b', lambda m: m.group(1)+str(P(int(m.group(2)))), t); t = re.sub(r'https://snap1?\.[a-z.]+', 'https://peer.invalid', t)
    t = '\n'.join(l for l in t.split('\n') if 'jdy2-hs-front.inc' not in l and not l.lstrip().startswith('#')); t = re.sub(r'\binclude (fastcgi_params|mime\.types)', r'include /etc/nginx/\1', t)
    if not lim: t = re.sub(r'rate=\d+r/[sm]', 'rate=100000r/s', t)
    open(f'{nx}/{f}', 'w').write(t); used[f].append(hashlib.md5(t.encode()).hexdigest())
json.dump(dict(ver=VER, files=used), open(f'{RUN}/ngx.json', 'w'))
if 'jdy2-metadata.conf' not in os.listdir(nx):
    u = open(f'{nx}/jdy2-users.conf').read()
    for s in ('metadata', 'orchestration'): open(f'{nx}/jdy2-{s}.conf', 'w').write(u.replace('users-service', s+'-service').replace('jdy2-users', 'jdy2-'+s).replace('jdy2_users', 'jdy2_'+s).replace(f":{P(9206)}", f":{port[s]}"))
open(f'{RUN}/nginx.conf', 'w').write(f'''worker_processes 2; daemon off; pid {RUN}/nginx.pid; error_log {RUN}/logs/nginx.log warn;
events {{ worker_connections 512; }}
http {{ include /etc/nginx/mime.types; default_type application/octet-stream; sendfile on; keepalive_timeout 30; server_names_hash_bucket_size 128; log_format main '$remote_addr "$request" $status $body_bytes_sent';
client_body_temp_path {RUN}/tmp/b; proxy_temp_path {RUN}/tmp/p; fastcgi_temp_path {RUN}/tmp/f; uwsgi_temp_path {RUN}/tmp/u; scgi_temp_path {RUN}/tmp/s; include {nx}/*.conf; }}
''')
# php-fpm：一个主进程、每个服务一个按需起的池
pools = {n: A+'/'+d for n, _, d, _ in SVCS}; pools['gateway-long'] = pools['gateway']; pools['crontab'] = C
env = ''.join(f'env[{k}] = {v}\n' for k, v in dict(PATH='/usr/local/bin:/usr/bin:/bin', HOME=f'{D}/.home', TMPDIR=f'{RUN}/tmp', http_proxy=N, https_proxy=N, HTTPS_PROXY=N, no_proxy='127.0.0.1,localhost', NO_PROXY='127.0.0.1,localhost').items())
fp = f'[global]\npid = {RUN}/fpm.pid\nerror_log = {RUN}/logs/fpm.log\ndaemonize = no\nprocess.max = 48\n'
for n, d in pools.items():
    mx = 10 if n == 'gateway' else 3 if n in ('gateway-long', 'metadata', 'orchestration') else 5
    fp += f'''[jdy2-{n}]
listen = {RUN}/fpm/jdy2-{n}.sock
listen.mode = 0600
pm = ondemand
pm.max_children = {mx}
pm.process_idle_timeout = 20s
pm.max_requests = 300
pm.status_path = /fpm-status
ping.path = /fpm-ping
request_terminate_timeout = {'1800' if n in ('gateway-long','ai') else '300'}
clear_env = yes
catch_workers_output = yes
php_admin_value[error_log] = {RUN}/logs/php-{n}.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 512M
php_admin_value[upload_max_filesize] = 50M
php_admin_value[post_max_size] = 52M
php_admin_value[opcache.memory_consumption] = 384
php_admin_value[opcache.max_accelerated_files] = 60000
php_admin_value[sys_temp_dir] = {RUN}/tmp
php_admin_value[upload_tmp_dir] = {RUN}/tmp
{env}'''
open(f'{RUN}/fpm.conf', 'w').write(fp)
json.dump(S, open(sp, 'w')); json.dump(dict(R=R, base=BASE, stub=STUB, front=P(5174), mongo=MG, qr=P(9218), mqtt=P(9219), mqttws=P(9220), zhenyin=P(9240), pg=P(5432), crontab=P(9217), enforce=enforce, svc=port, dir={s[0]: s[2] for s in SVCS}, db={s[0]: DBP+s[3] for s in SVCS}), open(f'{RUN}/range.json', 'w'))
print(f'配置已生成：{len(SVCS)} 个 Laravel 服务 + 消息中心 + 二维码；内部口令开关 {"开" if enforce else "关"}')
