# 启动后自检：代码和版本目录一致、补丁都打上了、前端版本对、每个服务健康。任何一项不符就退出 1（range.sh 会停掉靶场）
import os, sys, re, json, hashlib, subprocess, urllib.request
R = os.environ['R']; D = f'/srv/jdy-work/{R}'; S = f'{D}/src_in'; A = f'{D}/app'; bad = []
ver = open(f'{S}/VERSION').read().strip(); name = open(f'{D}/src_in.ver').read().strip() if os.path.exists(f'{D}/src_in.ver') else ver.split()[0]   # 版本目录名（R18B 等）以 range.sh code 记下的为准
md5 = lambda b: hashlib.md5(b).hexdigest(); rd = lambda p: open(p, 'rb').read()
# 1) 版本目录和成品的指纹清单一致（newcube 打完补丁后的指纹 + 发布清单里每个服务的新指纹）
exp = {}; want = {}
for l in open(f'{S}/newcube.after.md5', encoding='utf8'): m, p = l.rstrip('\n').split('  ', 1); exp[p.lstrip('./')] = m
for l in open(f'{S}/清单.tsv', encoding='utf8'):
    f = l.rstrip('\n').split('\t')
    if len(f) > 4 and re.fullmatch('[0-9a-f]{32}', f[3]) and not f[1].startswith(('overlay/vueweb', 'mobile-h5', 'overlay/newcube')): want[f[1]] = f[3]
    if len(f) > 4 and re.fullmatch('[0-9a-f]{32}', f[3]) and f[1].startswith('overlay/newcube/'): exp.setdefault(f[1][8:], f[3])
n = 0; per = {}
for p, m in {**want, **exp}.items():
    if p.endswith(('package-lock.json',)): continue
    n += 1
    if not os.path.exists(f'{S}/{p}') or md5(rd(f'{S}/{p}')) != m: bad.append(f'版本目录里 {p} 和发布清单不一致')
# 1b) 发布负责人给的整棵目录指纹（R18 起有）：一个文件都不能差
tm = f'/srv/jdy-work/{name}/range-ready.md5'; tn = 0
if os.path.exists(tm):
    for l in open(tm, encoding='utf8'):
        m, p = l.rstrip('\n').split('  ', 1); p = p[2:] if p.startswith('./') else p
        if os.path.basename(p).startswith('.env') or '/vendor/' in p or '/node_modules/' in p: continue
        tn += 1
        if not os.path.exists(f'{S}/{p}') or md5(rd(f'{S}/{p}')) != m: bad.append(f'版本目录里 {p} 和整棵指纹不一致')
elif name not in ('R16', 'R17'): bad.append(f'没有整棵指纹 {tm}')
# 1c) 二维码程序、问卷页面、消息中心补丁是不是这一版的
try:
    qj, sh = open(f'{D}/run/parts.md5').read().split()
    if md5(rd(f'{A}/qrstudio/current.jar')) != qj or md5(rd(f'{A}/survey-service/h5/dist/index.html')) != sh: bad.append('二维码程序或问卷页面和构建时的不一样')
    if name not in ('R16', 'R17') and (qj != md5(rd(f'/srv/jdy-work/{name}/qrstudio-r{name[1:].lower()}.jar')) or sh != md5(rd(f'{S}/survey-service/h5/dist/index.html'))): bad.append('二维码程序或问卷页面不是本版本的')
except Exception as e: bad.append(f'查不到二维码程序和问卷页面的来源：{e}')
# 2) 正在跑的代码 = 版本目录的代码（只允许端口和路径的改写）
rules = [(re.compile(x[0]), re.sub(r'\\(\d)', r'\\g<\1>', x[1])) for x in (l.strip().split('#')[1:3] for l in open(f'{D}/run/ports.sed') if l.startswith('s#'))]
def same(a, b):
    if a == b: return True
    out = []
    for l in a.decode('utf8', 'surrogateescape').split('\n'):
        for r, t in rules: l = r.sub(t, l)
        out.append(l)
    return '\n'.join(out).encode('utf8', 'surrogateescape') == b
for base, _, fs in os.walk(S):
    rel = os.path.relpath(base, S)
    if re.search(r'(^|/)(tests|storage|docs|docker|scripts|cache|node_modules|_patch)(/|$)', rel) or rel.split('/')[0] in ('overlay', 'server', 'jianji', 'vueweb-dist', 'mobile-h5-dist'): continue
    for f in fs:
        if not f.endswith(('.php', '.blade.php')): continue
        p = f'{rel}/{f}'; svc = '/'.join(rel.split('/')[:3 if rel.startswith('newcube/services') else 2 if rel.startswith('newcube') else 1]); per[svc] = per.get(svc, 0) + 1
        if not os.path.exists(f'{A}/{p}') or not same(rd(f'{S}/{p}'), rd(f'{A}/{p}')): bad.append(f'正在跑的 {p} 和版本目录不一致')
# 3) 补丁标记：用仓库自己的补丁程序只检查不写，必须「新打 0 处」
r = subprocess.run(['node', f'{S}/overlay/patch-upstream.mjs', '--newcube', f'{S}/newcube', '--check'], capture_output=True, text=True); t = [l for l in (r.stdout + r.stderr).split('\n') if '新打' in l or '!' in l]
if r.returncode or not re.search('新打 0 处', r.stdout): bad.append('补丁没打全：' + ' '.join(t)[:600])
# 4) 前端版本
C = json.load(open(f'{D}/run/range.json')); op = urllib.request.build_opener(urllib.request.ProxyHandler({}))
def get(u):
    try:
        with op.open(u, timeout=30) as x: return x.status, x.read().decode('utf8', 'replace')
    except urllib.error.HTTPError as e: return e.code, ''
    except Exception as e: return 0, str(e)
js = lambda s: (re.findall(r'assets/index-[\w-]+\.js|index-[\w-]+\.js', s) or ['无'])[0]
fe = js(rd(f'{S}/vueweb-dist/index.html').decode()); c, h = get(f"http://127.0.0.1:{C['front']}/")
if js(h) != fe: bad.append(f'电脑端前端不对：页面给的是 {js(h)}，版本目录是 {fe}')
elif get(f"http://127.0.0.1:{C['front']}/{fe if fe.startswith('assets') else 'assets/' + fe}")[0] != 200: bad.append(f'前端文件 {fe} 打不开')
h5 = js(rd(f'{S}/mobile-h5-dist/index.html').decode()); ah5 = js(rd(f'{A}/mobile-h5/dist/index.html').decode())
if h5 != ah5: bad.append(f'手机端不对：{ah5} / {h5}')
# 4b) nginx 模板版本：该用哪个文件、内容有没有被改、正在跑的 nginx 是不是用它起的，再用请求实测
try: ng = json.load(open(f'{D}/run/ngx.json'))
except Exception: ng = dict(ver='无', files={})
if ng['ver'] != name: bad.append(f"nginx 配置是 {ng['ver']} 的，代码是 {name}")
for f, (src, m, out) in ng['files'].items():
    w = f'ngx-{name}/{f}' if os.path.isfile(f'{D}/range/ngx-{name}/{f}') else f'ngx/{f}'
    if src != w or md5(rd(f'{D}/range/{w}')) != m: bad.append(f'nginx {f} 应该用 {w}，配置是用 {src} 生成的（或模板后来又改过，要 restart）')
    if md5(rd(f'{D}/run/ngx/{f}')) != out: bad.append(f'nginx {f} 生成后被手工改过')
try:
    t0 = os.stat(f'/proc/{int(open(f"{D}/run/nginx.pid").read())}').st_mtime
    rl = f'{D}/run/ngx.reloaded'; t0 = max(t0, os.stat(rl).st_mtime if os.path.exists(rl) else 0)
    if os.stat(f'{D}/run/ngx.json').st_mtime > t0 + 2: bad.append('nginx 是在配置更新之前起的')
except Exception as e: bad.append(f'查不到 nginx 进程：{e}')
import http.client
def raw(path):
    c = http.client.HTTPConnection('127.0.0.1', C['front'], timeout=20); c.putrequest('GET', path, skip_accept_encoding=True); c.endheaders(); r = c.getresponse(); r.read(); return r.status
new = name != 'R16'; pr = {k: raw(k) for k in ('/api/v1/auth/me', '/api/v1/auth/me;x', '/api/v1/auth%5Cme', '/crontab/x/web/Api.x', '/_jdy2_files/local/x')}
deny = [pr['/api/v1/auth/me;x'], pr['/api/v1/auth%5Cme'], pr['/crontab/x/web/Api.x']]
if new and (pr['/api/v1/auth/me'] != 401 or any(x != 404 for x in deny)): bad.append(f'3 条新拒绝规则没生效：{pr}')
# 5) 每个服务健康
hp = {n: (p, '/healthz' if n == 'oss' else '/up', 200) for n, p in C['svc'].items()}; hp.update(消息中心=(C['crontab'], '/web/Api.x', 401), 二维码=(C['qr'], '/actuator/health', 200), 帧印=(C['zhenyin'], '/healthz', 200), 经入口到网关=(C['front'], '/up', 200))
import time; end = time.time() + 90
for k, (p, u, w) in hp.items():
    while True:
        c = get(f'http://127.0.0.1:{p}{u}')[0]
        if c == w or time.time() > end: break
        time.sleep(2)
    if c != w: bad.append(f'{k} 不健康：{u} 回 {c}')
# 5b) 内部口令检查的档位：看每个服务配置写的是哪一档，再不带口令、自称企业 11 实打一次（R18 起有这个检查）
GP = dict(oss=('newcube/services/oss-service', '/api/v1/oss/recycle-bin?enterprise_id=0'), datafactory=('newcube/services/datafactory-service', '/api/v1/connections'), ai=('ai-service', '/api/v1/ai/meta'), weboffice=('weboffice-service', '/api/v1/weboffice/config'),
  survey=('survey-service', '/api/v1/survey/me'), docgen=('docgen-service', '/api/v1/docgen/rules'), page=('page-service', '/api/v1/pages/catalog'), billing=('billing-service', '/api/v1/billing/overview'), market=('market-service', '/api/v1/market/home'), site=('site-service', '/api/v1/website/site'))
GP['print'] = ('newcube/services/print-service', '/api/v1/print-templates'); gm = {}
if os.path.isdir(f'{S}/packages/jdy-internal-guard'):
    for k, (d, u) in GP.items():
        m = (re.findall(r'(?m)^INTERNAL_GUARD_MODE="?(\w+)', open(f'{A}/{d}/.env').read()) or ['没配'])[-1]; gm[m] = gm.get(m, 0) + 1
        try:
            with op.open(urllib.request.Request(f"http://127.0.0.1:{C['svc'][k]}{u}", headers={'X-Company-Id': '11', 'X-User-Id': '101', 'Accept': 'application/json'}), timeout=30) as x: b = x.read().decode('utf8', 'replace')
        except urllib.error.HTTPError as e: b = e.read().decode('utf8', 'replace')
        except Exception as e: bad.append(f'{k} 口令检查打不通：{e}'); continue
        if ('INTERNAL_TOKEN_REQUIRED' in b) != (m == 'enforce') and not (m != 'enforce' and k in ('ai', 'billing', 'market', 'docgen', 'page', 'site', 'weboffice', 'survey')): bad.append(f'{k} 内部口令检查写的是 {m}，实测{"拦了" if "INTERNAL_TOKEN_REQUIRED" in b else "没拦"}')
# 6) 员工对照表：2 分钟内写过；该登记的都在，故意不登记的不在
import datetime; smp = f'{D}/app/run/ops/staff-map.json'; end = time.time() + 90; age = 1e9; sm = {}
while True:
    try: sm = json.load(open(smp)); age = time.time() - datetime.datetime.fromisoformat(sm['at']).timestamp()
    except Exception as e: sm = {}
    if age <= 120 or time.time() > end: break
    time.sleep(3)
us = sm.get('users') or {}; pb = []
if age > 120: pb.append(f'员工对照表不是 2 分钟内的（{int(age)} 秒前）：{smp}，看 run/logs/staff-map.out')
if [u for u in '1235' if u not in us]: pb.append(f"员工对照表少了参与审核的平台账号：{[u for u in '1235' if u not in us]}")
if name in ('R16', 'R17'): [print('提醒：' + x) for x in pb]        # 这两版不看对照表的时效，只提醒
else: bad += pb
if [u for u in '4678' if u in us]: print(f"提醒：故意不登记的平台账号 {[u for u in '4678' if u in us]} 已经成了员工（平台超管第一次访问任何平台页面就会自动登记），测「查不到就拒绝」前按 README 去掉")
print(f'自检 {ver}：发布清单指纹核对 {n} 个文件，整棵指纹核对 {tn} 个；正在跑的代码核对 {sum(per.values())} 个 php，分布在 {len(per)} 个目录；补丁 {t[0] if t else "没有输出"}；电脑端 {fe}；手机端 {h5}；nginx {ng['ver']}（{sum(v[0].startswith('ngx-') for v in ng['files'].values())} 个文件用本版本的），三条拒绝规则实测回 {deny}；服务 {len(hp)} 个；内部口令检查 {gm or '这一版没有'}')
if bad: print(f'不符 {len(bad)} 项：'); print('\n'.join('  ' + b for b in bad[:40])); sys.exit(1)
print('自检通过')
