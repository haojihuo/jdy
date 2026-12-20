#!/usr/bin/env python3
"""靶场总管：只在 jdy-safe-run 里跑。先过启动闸，再按顺序起 Mongo、替身、php-fpm、nginx、二维码、消息通道、帧印和后台小任务。
停：run/stop 出现就收工。负载超过 16：写 run/load-pause，后台任务和扫描都停下等。"""
import json, os, signal, subprocess, sys, time, socket, shutil
R = os.environ['R']; D = f'/srv/jdy-work/{R}'; A = f'{D}/app'; RUN = f'{D}/run'; L = f'{RUN}/logs'
import atexit; atexit.register(lambda: os.path.exists(f"{RUN}/up") and os.remove(f"{RUN}/up"))
for f in ('up', 'stop', 'load-pause'):
    try: os.remove(f'{RUN}/{f}')
    except FileNotFoundError: pass
C = json.load(open(f'{RUN}/range.json')); S = json.load(open(f'{RUN}/secrets.json')); EX = set((os.environ.get('RANGE_EXTRA') or 'none').split(','))
if subprocess.run(['php', f'{D}/range/srv/gate.php']).returncode: sys.exit(1)
procs = {}; note = []
NP = dict(os.environ, http_proxy=f"http://127.0.0.1:{C['stub']}", https_proxy=f"http://127.0.0.1:{C['stub']}", no_proxy='127.0.0.1,localhost', TMPDIR=f'{RUN}/tmp')
def up(name, cmd, env=None, cwd=None): procs[name] = [subprocess.Popen(cmd, env=env or NP, cwd=cwd or RUN, stdout=open(f'{L}/{name}.out', 'a'), stderr=subprocess.STDOUT, start_new_session=True), cmd, env, cwd]
def wait(port, sec=40):
    for _ in range(sec*4):
        try: socket.create_connection(('127.0.0.1', port), 1).close(); return True
        except OSError: time.sleep(.25)
    return False
def busy(port):
    try: socket.create_connection(('127.0.0.1', port), 1).close(); return True
    except OSError: return False
taken = [p for p in [C['stub'], C['stub']+1, C['front'], C['mongo'], C['qr'], *C['svc'].values()] if busy(p)]
if taken: print('端口被占用，不启动：', taken); sys.exit(1)
os.makedirs(f'{RUN}/mongo', exist_ok=True)
up('mongod', ['/usr/bin/mongod', '--dbpath', f'{RUN}/mongo', '--port', str(C['mongo']), '--bind_ip', '127.0.0.1', '--auth', '--wiredTigerCacheSizeGB', '0.4', '--nounixsocket', '--setParameter', 'diagnosticDataCollectionEnabled=false', '--logpath', f'{L}/mongod.log'])
if not wait(C['mongo'], 60) or subprocess.run(['php', f'{D}/range/srv/mongo.php']).returncode: print('Mongo 没起来或账号隔离没通过，停'); procs['mongod'][0].terminate(); sys.exit(1)
up('stub', ['node', '--max-old-space-size=128', f'{D}/range/srv/stub.mjs']); WX = C['stub']+1; up('wxfake', ['node', '--max-old-space-size=96', f'{D}/range/srv/fake-weixin.mjs', str(WX)]); up('fpm', ['/usr/sbin/php-fpm8.3', '-y', f'{RUN}/fpm.conf', '-F']); wait(C['stub']); time.sleep(1); up('nginx', ['nginx', '-c', f'{RUN}/nginx.conf'])
if 'qr' in EX:
    e = dict(NP, **json.load(open(f'{A}/qrstudio/conf/env.json'))); up('qr', ['java', '-Xms64m', '-Xmx512m', '-XX:+UseSerialGC', '-XX:ActiveProcessorCount=2', '-Duser.timezone=Asia/Shanghai', '-jar', f'{A}/qrstudio/current.jar'], e, f'{A}/qrstudio/conf')
if 'mqtt' in EX and shutil.which('mosquitto'):
    open(f'{RUN}/mosq.acl', 'w').write('user rangepub\ntopic write admin/push/#\n'); pw = f'{RUN}/mosq.pw'
    if os.path.exists(pw): os.remove(pw)
    open(pw, 'w').close(); os.chmod(pw, 0o600)
    if shutil.which('mosquitto_passwd'): subprocess.run(['mosquitto_passwd', '-b', pw, 'rangepub', S['mqtt']], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    open(f'{RUN}/mosq.conf', 'w').write(f"per_listener_settings false\nallow_anonymous false\npassword_file {pw}\nacl_file {RUN}/mosq.acl\npersistence false\nlistener {C['mqtt']} 127.0.0.1\nlistener {C['mqttws']} 127.0.0.1\nprotocol websockets\n"); up('mosquitto', ['mosquitto', '-c', f'{RUN}/mosq.conf'])
if 'zhenyin' in EX and os.path.exists(f'{D}/range/srv/zhenyin.sh'): up('zhenyin', ['bash', f'{D}/range/srv/zhenyin.sh'])
# DX：浏览器走 front+6 这个入口，由它用 127.0.0.2 连过去（网关对 127.0.0.1 来的请求有豁免，不这样测不出越权）
up('outside', ['node', '--max-old-space-size=64', f'{D}/range/srv/outside.mjs', str(C['front']+6), str(C['front'])])
# DX：ai-service 的后台处理进程（照 server/08-ai-service.sh：1 个只管聊天，其余先聊天后长任务）
AI = f"{A}/{C['dir']['ai']}"
for i in range(1, 5): up(f'aiw{i}', ['php', '-d', 'memory_limit=768M', 'artisan', 'queue:work', 'database', '--sleep=1', '--queue=' + ('ai-chat' if i == 1 else 'ai-chat,default'), '--tries=1', '--timeout=1800', '--max-jobs=200', '--max-time=3500'], NP, AI)
ok = wait(C['front']); open(f'{RUN}/up', 'w').write(f"已启动 {time.strftime('%F %T')}，入口 127.0.0.1:{C['front']}\n"); print('started', ok, flush=True)
jobs = json.load(open(f'{D}/range/srv/jobs.json')); last = {}; cur = None; smap = None; smt = 0
def stop():
    for n in ('aiw1', 'aiw2', 'aiw3', 'aiw4', 'outside', 'nginx', 'fpm', 'qr', 'stub', 'wxfake', 'mosquitto', 'zhenyin', 'mongod'):
        if n in procs and procs[n][0].poll() is None: procs[n][0].terminate()
    t = time.time()
    while time.time()-t < 25 and any(x[0].poll() is None for x in procs.values()): time.sleep(.3)
    for x in procs.values():
        if x[0].poll() is None: os.killpg(x[0].pid, signal.SIGKILL)
signal.signal(signal.SIGTERM, lambda *_: open(f'{RUN}/stop', 'w').close())
while not os.path.exists(f'{RUN}/stop'):
    hot = os.getloadavg()[0] > 16; lp = f'{RUN}/load-pause'
    if hot and not os.path.exists(lp): open(lp, 'w').write(str(os.getloadavg()[0]))
    if not hot and os.path.exists(lp): os.remove(lp)
    if os.path.exists(f'{RUN}/restart-stub'): os.remove(f'{RUN}/restart-stub'); procs['stub'][0].terminate()
    if os.path.exists(f'{RUN}/restart-aiw'): os.remove(f'{RUN}/restart-aiw'); [procs[f'aiw{i}'][0].terminate() for i in range(1, 5)]
    for n, x in list(procs.items()):
        if x[0].poll() is not None:
            print(time.strftime('%T'), n, '退出', x[0].returncode, '重启', flush=True); time.sleep(2); up(n, *x[1:])
    if cur and cur.poll() is not None: cur = None
    # 员工对照表：每分钟重写一次。超过 30 分钟没更新，R18 起所有双审都回 409，所以不受 pause-workers 和负载暂停影响
    if (smap is None or smap.poll() is not None) and time.time()-smt >= 60 and not os.path.exists(f'{RUN}/pause-staff-map') and os.path.exists(f'{RUN}/manifest.json'):
        smt = time.time(); smap = subprocess.Popen(['timeout', '50', 'php', '-d', 'memory_limit=256M', 'artisan', 'ops:write-staff-map'], cwd=f"{A}/{C['dir']['ops']}", env=NP, stdout=open(f'{L}/staff-map.out', 'a'), stderr=subprocess.STDOUT, start_new_session=True)
    if not cur and not hot and not os.path.exists(f'{RUN}/pause-workers') and os.path.exists(f'{RUN}/manifest.json'):      # 后台任务一次只跑一个
        for j in jobs:
            if time.time()-last.get(j['cmd'], 0) >= j['every']:
                last[j['cmd']] = time.time(); cur = subprocess.Popen(['timeout', '90', 'php', '-d', 'memory_limit=512M', 'artisan', *j['cmd'].split()], cwd=f"{A}/{C['dir'][j['svc']]}", env=NP, stdout=open(f'{L}/worker.out', 'a'), stderr=subprocess.STDOUT); break
    time.sleep(1)
for x in (cur, smap):
    if x and x.poll() is None: x.terminate()
stop(); os.remove(f'{RUN}/up'); print('stopped')
