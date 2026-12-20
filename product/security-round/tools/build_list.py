#!/usr/bin/env python3
"""由各服务 route:list / 中间件导出（routes/*.json、*.mw.json）和手工核对的非 Laravel 接口，生成 接口清单.tsv。
用法：build_list.py <routes 目录> <输出 tsv>"""
import json, sys, re, glob, os
SRC, OUT = sys.argv[1], sys.argv[2]
W = {'POST', 'PUT', 'PATCH', 'DELETE'}
short = lambda x: x.split('\\')[-1] if '\\' in x else x
# Laravel 自带、与登录权限无关的中间件不写进清单
NOISE = re.compile(r'^(SubstituteBindings|ValidateCsrf.*|PreventRequestForgery|EncryptCookies|AddQueued.*|StartSession|ShareErrors.*|NoStoreHeaders|Inject\w+|\w*Menu\w*|Jdy2AuditTap|Jdy2ReferralCapture|Jdy2ActivityPing|Jdy2DistCookieRelay|SetLocale.*|ApplyAiPlatformSettings|MarketSystemAppsDecorator|HideAi.*|Jdy2GatewayResponseFilter)$')

def pkg(svc, u, act):
    p = re.sub(r'^api/v1/?', '', u).strip('/')
    g = svc == 'backend'
    if svc in ('metadata', 'orchestration', 'edition', 'orders'): return 'S19'
    if g and re.match(r'(metadata|orchestrate|orders|demo)\b', p): return 'S19'
    if p in ('', 'up', 'health', 'healthz', 'ping', 'sanctum/csrf-cookie', 'platform/health', 'tenant/self-crud-probe', 'companies/tenant-crud-probe-fixed', 'test/default-user') or p.startswith('ready/'): return 'S19'
    if p.startswith('storage'): return 'S07'
    if svc == 'bridge' or p.startswith('external-auth'): return 'S19'
    if re.search(r'(^|/)internal(/|$)', p) or p.startswith('page-internal'):
        # 服务间接口统一归 19；AI 生成流程里只有内部令牌的也归 19
        return 'S19'
    if re.match(r'(auth/wechat|weixin|mp)(/|$)', p): return 'S18'
    if re.match(r'auth/delegate', p): return 'S16'
    if re.match(r'auth/', p): return 'S02'
    if re.match(r'(org|role|users|user|user-companies|admin-perm|member-menu-grants|company-cert|industries)(/|$)', p): return 'S03'
    if svc in ('backend', 'company') and re.match(r'companies(/|$)', p): return 'S03'
    if re.search(r'/(dashboard|aggregate)(/|$)', p) and p.startswith('system-apps'): return 'S08'
    if re.match(r'(system-apps|columns|form-designer|forms/designer|forms/schemas)(/|$)', p): return 'S04'
    if re.match(r'forms(/|$)', p): return 'S05'
    if re.match(r'(approval-flows|approval-runtime|flows/definitions|flows/instances)(/|$)', p) and svc != 'datafactory': return 'S06'
    if svc == 'datafactory' or p.startswith('data-factory'): return 'S08'
    if re.match(r'(print-template|oss)', p): return 'S07'
    if svc == 'weboffice' or p.startswith('weboffice') or svc == 'docgen' or p.startswith('docgen'): return 'S07'
    if svc in ('page', 'survey') or re.match(r'(pages|survey)', p): return 'S09'
    if svc == 'site' or re.match(r'(website|site-)', p): return 'S09'
    if svc == 'ai' or p.startswith('ai-generator'):
        return 'S12' if 'platform-content/guide' in p else 'S10'
    if re.match(r'(plans|plan-center|rules/evaluate)(/|$)', p) or svc == 'rules': return 'S13'
    if svc in ('billing',) or re.match(r'(billing|pay|launch)(/|$)', p) and svc != 'partner': return 'S13' if 'launch' not in p else 'S17'
    if svc == 'market' or re.match(r'market', p) or svc == 'installer': return 'S14'
    if svc == 'partner' or re.match(r'partner', p):
        if p.startswith('launch'): return 'S17'
        if re.search(r'(delegation|sandbox|promo|referral)', p): return 'S16'
        return 'S15'
    if re.match(r'(platform|tenant|ops|support-view|log)(/|$)', p) or svc in ('ops', 'custops', 'log'): return 'S17'
    if p.startswith('hardsys'): return 'S19'
    raise SystemExit(f'没归类：{svc} {u}')

OWN = {'Jdy2AuthenticateWithUsersServiceToken', 'EnsureCompanyActive', 'EnsureTenantDatabaseReady', 'EnforceCompanySubscriptionWriteGuard', 'Jdy2FormsInstanceScope',
       'Jdy2DesignScopeGuard', 'Jdy2ApprovalFlowGuard', 'Jdy2FormsDesignerSourceGuard', 'Jdy2ApprovalStartGuard', 'Jdy2ApprovalKindCount', 'Jdy2RuntimeDefinitionRead'}
AUTHLIKE = {
 'backend': lambda m: any('Jdy2AuthenticateWithUsersServiceToken' in x for x in m),
}
PORT = dict(backend='8081', users='9206', company='9207', forms='9202', workflow='9203', rules='9204', oss='9209', datafactory='9210', print='9212', ai='9213', weboffice='9214', survey='9215', bridge='9216', ops='9222', docgen='9223', page='9224', billing='9225', market='9226', installer='9227', partner='9229', log='9231', custops='9232', site='9233', metadata='未部署', orchestration='未部署')

def public(svc, u, mws):
    """公开 = 不带登录也能从公网走到控制器"""
    if svc == 'backend': return '否' if AUTHLIKE['backend'](mws) else '是'
    p = '/' + u.strip('/')
    if svc == 'site': return '是' if re.match(r'/(site-api|site-preview)', p) else '否'
    if svc == 'partner': return '是' if p.startswith('/api/v1/partner-public') else '否'
    if svc == 'bridge': return '否' if re.match(r'/(admin|internal)', p) else '是'
    if svc == 'weboffice': return '是' if re.match(r'/(v3/3rd|files|health$)', p) else '否'
    if svc == 'survey': return '是' if 'survey-public' in p else '否'
    if svc == 'oss' and p.startswith('/storage'): return '是'
    return '否'

def entry(svc, u, pub):
    if svc == 'backend':
        p = '/' + u.strip('/')
        return 'nginx /api/ 直达' if re.match(r'/(api|storage|up|health|sanctum)(/|$)', p) else '仅本机 8081'
    if svc in ('metadata', 'orchestration'): return '服务未部署（没有端口）'
    if pub == '是':
        return {'survey': '网关 survey-public 透传', 'bridge': 'nginx /bridge-api/ 直达', 'weboffice': 'nginx /wps/ 直达', 'site': 'nginx 直达', 'partner': 'nginx 直达'}.get(svc, 'nginx 直达')
    return f'经网关转发或仅本机 {PORT[svc]}'

rows = []
for f in sorted(glob.glob(SRC + '/*.json')):
    if f.endswith('.mw.json'): continue
    n = os.path.basename(f)[:-5]; svc = n.replace('-service', '')
    R = json.load(open(f)); M = json.load(open(SRC + f'/{n}.mw.json'))
    mw = {(x['m'], x['u']): x['mw'] for x in M['routes']}
    glob_ = [short(x) for x in M['global'] if re.search(r'Jdy2|Docgen', x)]
    for r in R:
        full = mw.get((r['method'], r['uri']))
        if full is None: raise SystemExit(f'中间件缺失 {svc} {r}')
        s = []
        for x in full + ['全局:' + g for g in glob_]:
            b, _, a = x.partition(':')
            lab = short(b) + (':' + a if a and 'throttle' not in b.lower() else '')
            if x.startswith('全局:'): lab = x
            if NOISE.match(short(b)) and not x.startswith('全局:'): continue
            if b.endswith('ThrottleRequests') or b == 'throttle': lab = '限流:' + a
            if lab not in s: s.append(lab)
        if svc == 'backend':
            # 网关 api 组的公共守卫每条都有，合并成一项；登录和逐条挂的守卫单独列出
            own = [x for x in s if x.split(':')[0] in OWN or x.startswith('限流')]
            s = own + (['网关公共守卫'] if 'Jdy2RequestHygiene' in s else [])
        ms = [m for m in r['method'].split('|') if m not in ('HEAD', 'OPTIONS')] or ['OPTIONS']
        meth = 'ANY' if len(ms) >= 5 else '|'.join(ms)
        pub = public(svc, r['uri'], full)
        path = '/' + r['uri'].strip('/')
        rows.append([n if n != 'backend' else 'gateway', meth, path, short(r['action']), '、'.join(s) or '无', pub,
                     '是' if set(ms) & W else '否', pkg(svc, r['uri'], r['action']), entry(svc, r['uri'], pub)])

def add(svc, meth, path, ctl, mw, pub, write, pk, ent): rows.append([svc, meth, path, ctl, mw, pub, write, pk, ent])
# ---- 消息中心 crontab（H2O 框架，/web/Api.<动作>，方法不限）----
PLAT = set('addmessage delmessage updatestatus rebuildpackageexpiry addmessagechangerecord messagesendrecordlist messagesendrecorddetail messagedeliverybatches messagechangerecordlist getcrontablist'.split())
CW = set('pushmessage uploadfile addmessage delmessage addmessagechangerecord updatemessagesendstatus rebuildpackageexpiry updatestatus addcompanymessage addfactorymessage delcompanymessage addcompanymessagechangerecord updatecompanymessagesendstatus updatecompanystatus acceptfieldeditor mymessagemarkread mymessagemarkconfirm'.split())
for a in 'pushmessage uploadfile crontaboperaterecordlist getcrontablist messagelist messagedetail addmessage delmessage messagesendrecordlist messagesendrecorddetail messagedeliverybatches messagechangerecordlist addmessagechangerecord updatemessagesendstatus rebuildpackageexpiry updatestatus companymessagelist companymessagedetail addcompanymessage addfactorymessage delcompanymessage companymessagesendrecordlist companymessagesendrecorddetail companymessagechangerecordlist addcompanymessagechangerecord updatecompanymessagesendstatus updatecompanystatus acceptfieldeditor mymessagelist mymessagebadge mymessagemarkread mymessagemarkconfirm recipientpreview'.split():
    add('crontab', 'ANY', f'/crontab/web/Api.{a}', f'Api@act{a.capitalize()}', 'jdy2_guard_check（登录 + 企业一致' + ('，仅平台企业' if a in PLAT else '') + '）' + ('；nginx 404' if a == 'getcrontablist' else ''), '否', '是' if a in CW else '否', 'S19', 'nginx /crontab/ 直达，不经网关')
for c, acts in (('Protocolapi', 'schemas invoke ping'), ('Protocolstorage', 'protocolcfglist protocolcfgget protocolcfgsave protocolcfgdelete protocoltypes')):
    for a in acts.split():
        add('crontab', 'ANY', f'/crontab/web/{c}.{a}', f'{c}@act{a.capitalize()}', 'jdy2_protocol_gate 总闸（默认 404）；nginx 404', '否', '是' if a in ('invoke', 'protocolcfgsave', 'protocolcfgdelete') else '否', 'S19', 'nginx 已挡')
add('crontab', 'POST', '/crontab/web/jdy2_partner_notify.php', 'jdy2_partner_notify_handle', '内部口令 + 拒绝带反代头', '否', '是', 'S19', 'nginx /crontab/ 可到达，靠脚本自己拒绝')
add('crontab', 'POST', '/crontab/web/jdy2_market.php', 'jdy2_market_handle', '内部口令 + 拒绝带反代头；nginx 404', '否', '是', 'S19', 'nginx 已挡')
for p, c in (('/crontab/', 'index.php 服务说明'), ('/crontab/static/{file}', '静态文件'), ('/crontab/upload/{file}', '上传图片直出')):
    add('crontab', 'GET', p, c, '无', '是', '否', 'S07' if 'upload' in p else 'S19', 'nginx /crontab/ 直达')
add('crontab', 'GET', '/crontab/{addcrontabrecord|runfactory|sendcompanymessage|sendmessage}.php', '命令行脚本', '待确认是否只许命令行', '否', '是', 'S19', 'nginx /crontab/ 可能到达')
add('mqtt', 'WS', '/mqtt', 'mosquitto 站内信', 'MQTT 账号口令 + ACL', '否', '是', 'S19', 'nginx 直达 9220')
add('mqtt', 'WS', '/crontab-mqtt', 'mosquitto 站内信', 'MQTT 账号口令 + ACL', '否', '是', 'S19', 'nginx 直达 9220')
# ---- 二维码 qrstudio（Spring Boot）----
A = 'AuthTokenFilter（津点云 Bearer）+ TenantContextFilter'
Q = '''POST /api/v1/auth/bootstrap AuthController 1 w
GET /api/v1/auth/me AuthController 1 r
POST /api/v1/auth/logout AuthController 1 w
GET /api/v1/context HostContextController 0 r
GET /api/v1/me/permissions HostContextController 0 r
GET /api/v1/cube/systems CubeController 0 r
GET /api/v1/cube/systems/{systemId}/forms CubeController 0 r
GET /api/v1/cube/forms/{formId}/fields CubeController 0 r
POST /api/v1/cube/forms/{formId}/records/query CubeController 0 r
GET /scan-preview/{scene} ScanController 1 r
GET /q/{shortCode} ScanController 1 r
GET /q/{shortCode}/image ScanController 1 r
GET /api/v1/scan/field-codes/{shortCode} FieldCodeScanController 1 r
GET /api/v1/qr-configs QrConfigController 0 r
GET /api/v1/qr-configs/options/systems QrConfigController 0 r
GET /api/v1/qr-configs/options/systems/{systemId}/forms QrConfigController 0 r
GET /api/v1/qr-configs/stats QrConfigController 0 r
POST /api/v1/qr-configs/validate QrConfigController 0 r
POST /api/v1/qr-configs/revalidate QrConfigController 0 w
GET /api/v1/qr-configs/{id} QrConfigController 0 r
POST /api/v1/qr-configs/{id}/preview QrConfigController 0 r
POST /api/v1/qr-configs/{id}/field-codes/issue QrConfigController 0 w
POST /api/v1/qr-configs/{id}/field-codes/issue-batch QrConfigController 0 w
POST /api/v1/qr-configs/{id}/print-payloads QrConfigController 0 w
POST /api/v1/qr-configs/{id}/preview-batch QrConfigController 0 r
GET /api/v1/qr-configs/{id}/scan-logs QrConfigController 0 r
GET /api/v1/qr-configs/{id}/qr-codes QrConfigController 0 r
GET /api/v1/qr-configs/{id}/config-logs QrConfigController 0 r
POST /api/v1/qr-configs QrConfigController 0 w
PUT /api/v1/qr-configs/{id} QrConfigController 0 w
POST /api/v1/qr-configs/{id}/enable QrConfigController 0 w
POST /api/v1/qr-configs/{id}/disable QrConfigController 0 w
DELETE /api/v1/qr-configs/{id} QrConfigController 0 w'''
for l in Q.split('\n'):
    m, p, c, pu, w = l.split()
    add('qrstudio', m, '/qr' + p, c, 'TenantContextFilter（企业取请求头）' if pu == '1' else A, '是' if pu == '1' else '否', '是' if w == 'w' else '否', 'S09', 'nginx /qr/ 直达 9218，不经网关')
add('qrstudio', 'GET', '/qr/actuator/{health|info}', 'Spring actuator', 'nginx 404', '否', '否', 'S19', 'nginx 已挡')
for m, p in (('GET', 'ping'), ('GET', 'qr-configs/export'), ('POST', 'qr-configs/raw-create'), ('POST', 'qr-configs/disable'), ('POST', 'qr-configs/import'), ('POST', 'qr-configs/suspend'), ('POST', 'qr-configs/resume'), ('POST', 'qr-configs/enable'), ('POST', 'qr-configs/delete')):
    add('qrstudio', m, '/qr/internal/market/' + p, 'MarketQrController', 'MarketInternalTokenFilter（口令 + 拒绝带反代头）；nginx 404', '否', '是' if m == 'POST' else '否', 'S19', 'nginx 已挡')
add('qrstudio', 'GET', '/qrstudio/{file}', '静态页面', '无', '是', '否', 'S09', 'nginx 静态')
# ---- 帧印 zhenyin（Node，短视频）----
Z = '''POST /v1/templates K w
GET /v1/templates K r
GET /v1/templates/:id K r
GET /v1/templates/:id/versions K r
GET /v1/templates/:id/versions/:version K r
POST /v1/templates/:id/editor-sessions K w
POST /v1/templates/:id/duplicate K w
DELETE /v1/templates/:id K w
POST /v1/assets K w
GET /v1/assets K r
GET /v1/assets/:id K r
POST /v1/renders K w
POST /v1/renders/batch K w
GET /v1/renders K r
GET /v1/renders/:id K r
POST /v1/renders/:id/cancel K w
GET /e/:token T r
GET /api/editor/:tpl C r
PUT /api/editor/:tpl/draft C w
POST /api/editor/:tpl/publish C w
GET /api/editor/:tpl/versions C r
GET /api/editor/:tpl/assets C r
POST /api/editor/:tpl/assets C w
POST /api/editor/:tpl/preview C w
GET /api/editor/:tpl/renders/:id C r
GET /healthz P r
GET /health P r
GET /lib/:file P r
GET /files/* S r
GET /{静态页面} P r'''
D = dict(K='API Key', T='一次性编辑链接', C='编辑会话 Cookie', P='无', S='签名下载')
for l in Z.split('\n'):
    m, p, k, w = l.split()
    add('zhenyin', m, '/zhenyin' + p, '帧印 apps/server', D[k], '是' if k in 'PST' else '否', '是' if w == 'w' else '否', 'S19' if 'health' in p else 'S16', 'nginx /zhenyin/ 直达 9240，不经网关')
# ---- nginx 直出 / 改写 ----
for p, c, mw, pk, ent in (
 ('/storage/{key}', 'oss-service 静态文件，404 回落网关', 'nginx：脚本禁止、合同目录 403，其余无登录校验', 'S07', 'nginx → 9209'),
 ('/MP_verify_{x}.txt', '转网关 weixin/domain-verify/file', '无', 'S18', 'nginx → 8081'),
 ('/r/{code}', '转 partner-public/referral/r', '限流', 'S16', 'nginx → 9229'),
 ('/s/{code}', '问卷 H5 静态页', '无', 'S09', 'nginx 静态'),
 ('/pg/rt/{ver}/{shell.html|frame.html|runtime.js|runtime.css|shell.js}', '自定义页面运行壳', '无', 'S09', 'nginx 静态'),
 ('/pg/b/{hash}/{page.js|page.css}', '自定义页面产物', '无（文件名为哈希）', 'S09', 'nginx 静态'),
 ('/site/{slug}/{path}', '企业官网发布页', '无', 'S09', 'nginx 静态，404 回落 9233'),
 ('/site-media/{companyId}/media/{hash}', '官网素材', '无（文件名为哈希）', 'S09', 'nginx 静态'),
 ('/m/{path}', '手机端 H5 静态页', '无', 'S18', 'nginx 静态'),
 ('/{path}', '电脑端前端静态页', '无', 'S19', 'nginx 静态'),
 ('/.well-known/acme-challenge/{file}', '证书校验', '无', 'S19', 'nginx 静态'),
): add('nginx', 'GET', p, c, mw, '是', '否', pk, ent)
add('nginx', 'GET', '/hs/{slug}/{path}', '写死系统沙箱', 'auth_request /_hs/auth', '否', '是', 'S19', 'nginx → 沙箱；本轮按要求不碰 hardsys')
add('nginx', 'GET', '/hs/{slug}/_hs/{enter|logout}', '写死系统进入 / 退出', '票据', '是', '是', 'S19', 'nginx → 9301；本轮按要求不碰 hardsys')
add('nginx', 'GET', '/{fpm-status|fpm-ping}', '各服务端口的 php-fpm 状态页', 'allow 127.0.0.1', '否', '否', 'S19', '仅本机端口')

seen = {}
for r in rows:
    k = tuple(r[:3])
    if k in seen: raise SystemExit(f'重复 {k}')
    seen[k] = 1
rows.sort(key=lambda r: (r[7], r[0], r[2], r[1]))
with open(OUT, 'w') as f:
    f.write('\t'.join('服务 方法 路径 控制器 登录和权限中间件 是否公开 是否写操作 安全包 外部入口'.split()) + '\n')
    for r in rows: f.write('\t'.join(str(x).replace('\t', ' ').replace('\n', ' ') for x in r) + '\n')
import collections
print(len(rows), '条'); print('按包', dict(sorted(collections.Counter(r[7] for r in rows).items()))); print('按服务', dict(collections.Counter(r[0] for r in rows)))
print('公开', sum(r[5] == '是' for r in rows), '写', sum(r[6] == '是' for r in rows), '公开且写', sum(r[5] == '是' and r[6] == '是' for r in rows))
