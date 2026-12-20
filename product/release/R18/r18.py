#!/usr/bin/env python3
"""R18 发布清单和发布包。只读线上，只写工作目录（默认 ~/.jdy2-r18/<site>，权限 700）。
  python3 r18.py all  [--site prod|dev] [--no-rt]    拉线上 + 归类 + 组树 + 补丁试跑 + 打包（冻结后就跑这一条）
  python3 r18.py pull / plan / patch / pack          单步
任何一步有没归类的改动、剥离不干净、引用了不发的文件、三台线上代码不一致，都会列出来并以非 0 退出，不会出包。"""
import difflib, sys, os, re, hashlib, subprocess, shutil, fnmatch, collections, tarfile, json, time
sys.dont_write_bytecode = True
HERE = os.path.dirname(os.path.abspath(__file__)); R = os.path.expanduser('~/.jdy2-r18/ws')
ns = {'HERE': HERE}; exec(open(f'{HERE}/规则.py', encoding='utf8').read(), ns)
A = sys.argv[1:]; CMD = A[0] if A else ''
if CMD not in ('all', 'pull', 'plan', 'patch', 'pack'): sys.exit(__doc__)
SITE = A[A.index('--site') + 1] if '--site' in A else 'prod'; RT = '--no-rt' not in A
W = os.path.expanduser(os.environ.get('R18_WORK', '~/.jdy2-r18')) + '/' + SITE
X = os.path.expanduser(os.environ.get('R18_EXTRA', '~/.jdy2-r18/extra')); REPO = os.path.abspath(f'{HERE}/../../..')
EDGE = 'root@110.42.0.134'
SSH = ['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=20', '-o', 'ControlPath=none']
def host(h):
    if SITE == 'dev': return SSH + ['root@64.83.33.218']
    return SSH + ['-o', f'ProxyCommand=ssh -o BatchMode=yes -o ControlPath=none -W %h:%p {EDGE}', f'root@172.16.0.{h}']
BUILD = '9'; OTHERS = [] if SITE == 'dev' else ['6', '7']
TOPS = 'ai-service billing-service bridge-service custops-service docgen-service installer-service jianji log-service market-service mobile-h5 ops-service overlay packages page-service partner-service site-service survey-service weboffice-service server'.split()
EXC = "\\( -name vendor -not -path '*/src/vendor' -o -name node_modules -o -name storage -o -name dist -o -name 'dist.*' -o -path '*/bootstrap/cache' -o -name .git -o -name unpackage -o -name .npm -o -path jianji/film \\) -prune -o -type f -not -name '.env*' -not -name '*.pem' -not -name '*.key' -not -name '*.mp4'"
DIRS = 'ai-service billing-service bridge-service custops-service docgen-service installer-service jianji log-service market-service mobile-h5 ops-service overlay packages page-service partner-service site-service survey-service weboffice-service bin newcube vueweb'
bad = []
NODE = os.environ.get('R18_NODE') or shutil.which('node') or '/Users/apple/Desktop/claude-project/gzl/.local/venv/bin/node'
def md5(p):
    with open(p, 'rb') as f: return hashlib.md5(f.read()).hexdigest()
def run(h, script, out=None, t=600):
    for i in range(4):
        r = subprocess.run(host(h) + ['bash -s'], input=script.encode(), stdout=open(out, 'wb') if out else subprocess.PIPE, stderr=subprocess.PIPE, timeout=t)
        if r.returncode == 0: return r.stdout
        if r.returncode != 255: break
        time.sleep(5)
    sys.exit(f'连 {h} 失败（{r.returncode}）：{r.stderr.decode()[-300:]}')
def m(p, pats): return any(fnmatch.fnmatchcase(p, x) for x in pats)
def walk(base):
    o = {}
    for d, ds, fs in os.walk(base):
        for f in fs: o[os.path.relpath(f'{d}/{f}', base)] = f'{d}/{f}'
    return o

def pull():
    os.makedirs(W, mode=0o700, exist_ok=True); os.chmod(W, 0o700)
    ls = f'export LC_ALL=C; cd /opt/jdy2 || exit 1; l=; for d in {DIRS}; do [ -d $d ] && l="$l $d"; done; find $l {EXC} -print0'
    run(BUILD, f'{ls} | tar --null -T - -cf - 2>/dev/null | gzip -6', W + '/live.tgz')
    shutil.rmtree(W + '/live', ignore_errors=True); os.makedirs(W + '/live')
    subprocess.run(['tar', 'xzf', W + '/live.tgz', '-C', W + '/live'], check=True)
    n = len(walk(W + '/live')); print(f'线上任务机代码 {n} 个文件')
    if n < 5000: sys.exit('线上代码拉取不完整')
    for h in OTHERS:
        t = run(h, f'{ls} | xargs -0 md5sum').decode('utf8', 'surrogateescape')
        open(f'{W}/md5.{h}', 'w', errors='surrogateescape').write(t)
    fe = run(BUILD, "cd /opt/jdy2; grep -o 'index-[A-Za-z0-9_-]*\\.js' vueweb/dist/index.html | head -1; md5sum mobile-h5/dist/index.html | cut -d' ' -f1").decode().split()
    json.dump({'fe': fe, 'at': time.strftime('%F %T')}, open(W + '/base.json', 'w')); print('线上前端', fe)

def extra():   # 不在仓库里、构建必须有的文件：本机这份要齐；正式站有没有都行（热修发没发过），有就必须是同一份
    for l in open(f'{HERE}/必需文件.tsv', encoding='utf8'):
        if l[0] == '#': continue
        h, p, why = l.rstrip('\n').split('\t'); f = f'{X}/{p}'
        if not os.path.isfile(f) or md5(f) != h: bad.append(f'缺构建必需文件，不能出包：{f}（{why}；从开发服务器 /opt/jdy2/{p} 取）'); continue
        st = [q for q in (p, 'overlay/' + p) if os.path.isfile(f'{W}/live/{q}')]
        if any(md5(f'{W}/live/{q}') != h for q in st): bad.append(f'正式站上的 {p} 和要求的不是同一份')
        print(f'必需文件 {os.path.basename(p)}：本机齐，正式站源码里{"有 " + str(len(st)) + " 处" if st else "没有，这次带上"}')
        yield h, p, f
def media():   # 教程引用的图和视频：视频不进仓库也不进包，引用了却找不到的要报出来
    d = f'{W}/tree/ai-service/resources/guide/kb'; need = set()
    for f in os.listdir(d) if os.path.isdir(d) else []:
        if f.endswith('.json') and not f.startswith('._'): need |= set(re.findall(r'"name":\s*"([\w.-]+\.(?:mp4|png|jpe?g|webp|gif|svg))"', open(f'{d}/{f}', encoding='utf8').read()))
    g = 'ai-service/resources/guide/img'; miss = [n for n in sorted(need) if not os.path.isfile(f'{W}/tree/{g}/{n}') and not (n.endswith('.mp4') and os.path.isfile(f'{REPO}/{g}/{n}'))]
    print(f'教程引用的图和视频 {len(need)} 个，缺 {len(miss)} 个'); bad.extend(f'教程引用了不存在的文件：{n}' for n in miss)
    return sorted(need)
def qr():   # 二维码自愈：随包带的 4 个编译好的类，必须是从现在这份补丁源码编出来的
    for l in open(f'{HERE}/qrstudio/补丁源码.md5', encoding='utf8'):
        h, p = l.rstrip('\n').split('  ', 1)
        if md5(f'{R}/server/market-patches/qrstudio/{p}') != h: bad.append(f'二维码补丁源码改过，编译好的类要重做：{p}')
    for l in open(f'{HERE}/qrstudio/新类.md5', encoding='utf8'):
        h, p = l.rstrip('\n').split('  ', 1)
        if md5(f'{HERE}/qrstudio/{p}') != h: bad.append(f'二维码编译好的类不对：{p}')
def live_path(p): return p.replace('server/', 'bin/', 1) if p.startswith('server/') else p
def plan():
    L = W + '/live'; T = W + '/tree'; shutil.rmtree(T, ignore_errors=True)
    fd = {}
    for l in open(f'{HERE}/旧改动清单.tsv', encoding='utf8'):
        if l[0] != '#': c, h, p = l.rstrip('\n').split('\t'); fd[p] = (c, h)
    sk = {'vendor', 'node_modules', 'storage', 'dist', '.git', 'unpackage', '.npm', 'film'}
    W_ = {}
    for t in TOPS:
        for d, ds, fs in os.walk(f'{R}/{t}'):
            if '/vueweb/src' not in d: ds[:] = [x for x in ds if x not in sk and not x.startswith('dist.') and not (x == 'cache' and d.endswith('bootstrap'))]
            for f in fs:
                if not f.startswith('.env') and not f.endswith(('.pem', '.key', '.mp4')): W_[os.path.relpath(f'{d}/{f}', R)] = 1
    LV = {}
    for p in walk(L):
        if p.startswith(('newcube/', 'vueweb/')): continue
        LV['server/' + p[4:] if p.startswith('bin/') else p] = 1
    rows = []
    for p in sorted(set(W_) | set(LV)):
        a = md5(f'{R}/{p}') if p in W_ else None; b = md5(f'{L}/{live_path(p)}') if p in LV else None
        act, cls, src = '', '', 'live'
        if a == b and a and p in ns['SUB']: act, cls, src = 'M', '本批', 'work'   # 工作区没改，只由本规则替换
        elif a == b: pass
        elif a is None:
            if m(p, ns['DELETE_OK']): act, cls, src = 'D', '本批', None
            elif p.startswith('server/') or m(p, ns['IGNORE'] + ns['KEEP_OK']): pass
            else: bad.append(f'线上有、工作区没有，未说明要不要删：{p}')
        elif m(p, ns['CUBE_FILES']): cls = '未完成的组-不发'
        elif m(p, ns['CUBE_HOLD']): cls = '未完成的组-留线上版'
        elif m(p, ns['IGNORE']) and not m(p, ns['SHIP_ANYWAY']): cls = ''
        elif p.startswith('server/') and not m(p, ns['SERVER_SHIP']): cls = '部署脚本-不发'
        elif p in fd:
            c, h = fd[p]
            if c == 'fd8-drop' or (c == 'fd8-rt' and not RT):
                cls = '旧改动-不发'
                if a != h: bad.append(f'归为不发的旧改动，冻结后又被改过，要重新判断：{p}')
            else: act, cls, src = ('M' if b else 'A'), ('旧改动-员工读表单' if c == 'fd8-rt' else '旧改动-带上'), 'work'
        elif p.startswith('overlay/patches.d/') and b is None and p not in ns['PATCH_OK']: cls = '新补丁-等通知'; print('!! 新补丁，没有纳入，等通知：', p)
        else: act, cls, src = ('M' if b else 'A'), '本批', 'work'
        if cls == '未完成的组-不发' and b is not None: bad.append(f'线上居然有 AI 鼠标搭建的文件：{p}')
        data = None
        if src == 'work':
            data = open(f'{R}/{p}', 'rb').read()
            if p in ns['STRIP']:
                ls = data.decode().split('\n')
                for rx, n in ns['STRIP'][p]:
                    hit = [i for i, x in enumerate(ls) if re.search(rx, x)]
                    if len(hit) != 1: bad.append(f'剥离规则 {rx} 在 {p} 命中 {len(hit)} 处（应为 1）'); continue
                    del ls[hit[0]:hit[0] + n]
                data = '\n'.join(ls).encode(); cls += '（剥离）'
                if hashlib.md5(data).hexdigest() == b: act, cls = '', ''
            if p in ns['PICK']:
                o = open(f'{L}/{live_path(p)}', encoding='utf8').read().split('\n'); w = data.decode().split('\n'); res = []; hit = set(); left = 0
                for tag, i1, i2, j1, j2 in difflib.SequenceMatcher(None, o, w, autojunk=False).get_opcodes():
                    if tag == 'equal': res += o[i1:i2]; continue
                    t = '\n'.join(o[i1:i2] + w[j1:j2]); rx = [x for x in ns['PICK'][p] if re.search(x, t, re.M)]
                    hit.update(rx); res += w[j1:j2] if rx else o[i1:i2]; left += not rx
                if len(hit) != len(ns['PICK'][p]): bad.append(f'{p} 有挑选规则没命中：{set(ns["PICK"][p]) - hit}')
                print(f'{p}：带 {len(hit)} 处，留线上原样 {left} 处'); data = '\n'.join(res).encode(); cls += '（挑选）'
            for x, y in ns['SUB'].get(p, []):
                if data.count(x.encode()) != 1: bad.append(f'替换规则在 {p} 命中 {data.count(x.encode())} 处（应为 1）')
                data = data.replace(x.encode(), y.encode()); cls += '（替换）' if '（替换）' not in cls else ''
            if re.search(ns['CUBE_TOKENS'].encode(), data): bad.append(f'{p} 里还有 AI 鼠标搭建的内容')
            if re.search(ns['HOLD_TOKENS'].encode(), data): bad.append(f'{p} 里还有 XI / XH 的内容')
        elif src == 'live' and p in LV and (p.startswith('overlay/') or p in W_ ): data = open(f'{L}/{live_path(p)}', 'rb').read()
        if m(p, ns['FORBID']): bad.append(f'明确不上的文件还在，停下告诉总控：{p}')
        for pre, rx in ns['FORBID_TOKENS'].items():
            if src == 'work' and p.startswith(pre) and data and re.search(rx.encode(), data): bad.append(f'要发的 {p} 还引用了不上的内容（{rx}）')
        if data is not None:
            os.makedirs(os.path.dirname(f'{T}/{p}'), exist_ok=True); open(f'{T}/{p}', 'wb').write(data)
        if act or cls:
            new = hashlib.md5(data).hexdigest() if act in 'AM' and act else '-'
            rows.append((act or '-', p, b or '-', new, cls, next((k for k, rx in ns['PACKAGES'] if re.search(rx, p)), '其他')))
    mig = open(f'{HERE}/remote/migrate.sh', encoding='utf8').read()
    for a, p, *_ in rows:
        if a in 'AM' and '/migrations/' in p and os.path.basename(p)[:-4] not in mig: bad.append(f'有迁移没写进 remote/migrate.sh：{p}')
    # 不发的新文件，有没有被要发的文件引用
    drop = [p for a, p, b, *_ in rows if a == '-' and b == '-' and not m(p, ns['IGNORE']) and not p.startswith('server/')]
    ship = {p: open(f'{T}/{p}', encoding='utf8', errors='ignore').read() for a, p, *_ in rows if a in 'AM'}
    def svc(p): return p.split('/')[0] if not p.startswith('overlay/newcube') else '/'.join(p.split('/')[:4 if '/services/' in p else 3])
    D = set(drop)
    for d in drop:
        if d.endswith('.php') and '/config/' not in d and '/database/' not in d:
            rx = re.compile(r'\b' + re.escape(os.path.basename(d)[:-4]) + r'(::|\(|;|\b.*class)')
            for p, s in ship.items():
                if p.endswith('.php') and svc(p) == svc(d) and rx.search(s): bad.append(f'要发的 {p} 引用了不发的 {d}')
    for p, s in ship.items():
        if not p.startswith('overlay/vueweb/'): continue
        for q in re.findall(r"""(?:from|import)\s*\(?\s*['"]([^'"]+)['"]""", s):
            t = 'overlay/vueweb/src/' + q[2:] if q.startswith('@/') else os.path.normpath(os.path.dirname(p) + '/' + q) if q.startswith('.') else None
            if t and D & {t, t + '.ts', t + '.vue', t + '/index.ts', t + '/index.vue'}: bad.append(f'要发的 {p} 引用了不发的 {t}')
    # 另两台应用机的服务代码、网关要和任务机一致
    live = {p: md5(f) for p, f in walk(L).items()}
    for h in OTHERS:
        o = dict(reversed(l.rstrip('\n').split('  ', 1)) for l in open(f'{W}/md5.{h}', errors='surrogateescape') if '  ' in l)
        d = [p for p, x in o.items() if not p.startswith(('overlay/', 'vueweb/', 'bin/', 'mobile-h5/', 'jianji/', 'site-service/')) and not m(p, ns['DRIFT_OK']) and p in live and live[p] != x]
        miss = [p for p in live if p.startswith('newcube/') and p not in o]
        if d or miss: bad.append(f'{h} 号机和任务机代码不一致 {len(d) + len(miss)} 个：{(d + miss)[:5]}')
        print(f'{h} 号机：和任务机比对 {len(o)} 个文件，overlay 落后 {sum(1 for p, x in o.items() if p.startswith("overlay/") and live.get(p) != x)} 个（发布时整份换新）')
    with open(W + '/清单.tsv', 'w') as f:
        f.write('# 动作\t路径\t线上指纹\t新指纹\t归类\t所属\n'); [f.write('\t'.join(r) + '\n') for r in rows]
    c = collections.Counter(r[4] for r in rows); print('归类：', dict(c))
    s = collections.Counter((r[1].split('/')[0] if not r[1].startswith('overlay/newcube/') else '/'.join(r[1].split('/')[1:4 if 'services' in r[1] else 3]) if 1 else '', r[0]) for r in rows if r[0] != '-')
    for k in sorted({a for a, _ in s}): print(f'  {k}: 新增 {s[(k, "A")]} 修改 {s[(k, "M")]} 删除 {s[(k, "D")]}')
    shutil.copy(W + '/清单.tsv', f'{HERE}/清单-{SITE}.tsv')
    list(extra()); media(); qr()
    for why, ps, same in ns['SAME_BATCH']:   # 同批的几个文件，包里的必须就是工作区这份
        for p in ps:
            w, t = (md5(f'{d}/{p}') if os.path.isfile(f'{d}/{p}') else None for d in (R, T))
            if not w or (t or md5(f'{L}/{p}')) != w: bad.append(f'{why}要同批发，这个没带上或不是工作区的版本：{p}')
        if len({md5(f'{R}/{p}') for p in same if os.path.isfile(f'{R}/{p}')}) > 1: bad.append(f'{why}的几份服务端文件内容不一样')
        print(f'同批 {why}：{len(ps)} 个文件')

def patch():
    """在本机副本上把 overlay 叠到线上现状，得到发布后网关、上游服务、前端源码应有的样子。"""
    S = W + '/sim'; shutil.rmtree(S, ignore_errors=True); os.makedirs(S)
    if os.path.exists(f'{W}/live/overlay/patches.d/99z-xb-forms.mjs'): bad.append('线上已经打过第一轮 XB 补丁（R17 发过）：在上面再打不会更新成第二轮，要先换成干净上游做底')
    for d in ('newcube', 'vueweb'):
        subprocess.run(['cp', '-Rp', f'{W}/live/{d}', f'{S}/{d}'], check=True)
        subprocess.run(['rsync', '-rlc', f'{W}/tree/overlay/{d}/', f'{S}/{d}/'], check=True)
        r = subprocess.run([NODE, f'{W}/tree/overlay/patch-upstream.mjs', f'--{d}', f'{S}/{d}'], capture_output=True, text=True)
        open(f'{W}/patch-{d}.log', 'w').write(r.stdout + r.stderr)
        if r.returncode: bad.append(f'补丁叠 {d} 失败，见 {W}/patch-{d}.log：{(r.stdout + r.stderr)[-400:]}')
        r2 = subprocess.run([NODE, f'{W}/tree/overlay/patch-upstream.mjs', f'--{d}', f'{S}/{d}', '--check'], capture_output=True, text=True)
        if r2.returncode: bad.append(f'补丁 {d} 重复跑检查不过：{(r2.stdout + r2.stderr)[-300:]}')
        a, b = walk(f'{W}/live/{d}'), walk(f'{S}/{d}')
        ch = sorted(p for p in b if (p not in a or md5(a[p]) != md5(b[p])) and '/tests/' not in '/' + p and '.test.' not in p)
        open(f'{W}/{d}.after.md5', 'w').writelines(f'{md5(b[p])}  {d}/{p}\n' for p in ch)
        open(f'{W}/{d}.before.md5', 'w').writelines(f'{md5(a[p]) if p in a else "-"}  {d}/{p}\n' for p in ch)
        print(f'{d}：叠完后变化 {len(ch)} 个文件')
        for p in ch:
            s = open(b[p], encoding='utf8', errors='ignore').read()
            if re.search(ns['CUBE_TOKENS'] + '|' + ns['HOLD_TOKENS'], s): bad.append(f'叠完后 {d}/{p} 里有不发的内容（AI 鼠标搭建 / XI / XH）')
        if d == 'newcube':
            php = [b[p] for p in ch if p.endswith('.php')]
            if shutil.which('php'):
                for p in php:
                    if subprocess.run(['php', '-l', p], capture_output=True).returncode: bad.append(f'语法错误 {p}')

def pack():
    P = W + '/pk'; shutil.rmtree(P, ignore_errors=True); os.makedirs(P)
    rows = [l.rstrip('\n').split('\t') for l in open(W + '/清单.tsv') if l[0] != '#']
    for a, p, *_ in rows:
        if a in 'AM' and not p.startswith('overlay/'):
            os.makedirs(os.path.dirname(f'{P}/tree/{p}'), exist_ok=True); shutil.copyfile(f'{W}/tree/{p}', f'{P}/tree/{p}')
    for d in ('newcube', 'vueweb', 'patches.d'): shutil.copytree(f'{W}/tree/overlay/{d}', f'{P}/tree/overlay/{d}')
    shutil.copyfile(f'{W}/tree/overlay/patch-upstream.mjs', f'{P}/tree/overlay/patch-upstream.mjs')
    for d in ('newcube', 'vueweb'):
        for l in open(f'{W}/{d}.after.md5'):
            p = l.rstrip('\n').split('  ', 1)[1]; os.makedirs(os.path.dirname(f'{P}/tree/{p}'), exist_ok=True); shutil.copyfile(f'{W}/sim/{p}', f'{P}/tree/{p}')
    for f in ('清单.tsv', 'newcube.after.md5', 'vueweb.after.md5', 'newcube.before.md5', 'vueweb.before.md5', 'base.json'): shutil.copyfile(f'{W}/{f}', f'{P}/{"list.tsv" if f == "清单.tsv" else f}')
    ls = [l for l in open(f'{P}/list.tsv', encoding='utf8') if '未完成的组' not in l]; open(f'{P}/list.tsv', 'w', encoding='utf8').writelines(ls)   # 不发的组连文件名都不进包
    for h, p, f in extra(): os.makedirs(os.path.dirname(f'{P}/extra/{p}'), exist_ok=True); shutil.copyfile(f, f'{P}/extra/{p}'); open(f'{P}/extra.md5', 'a').write(f'{h}  {p}\n')
    open(f'{P}/media', 'w').write('\n'.join(media()) + '\n'); qr(); shutil.copytree(f'{HERE}/qrstudio', f'{P}/qrstudio')
    if bad: return
    for p in sorted(os.listdir(f'{HERE}/remote')): shutil.copyfile(f'{HERE}/remote/{p}', f'{P}/{p}')
    fs = walk(P); open(f'{P}/sums', 'w').writelines(f'{md5(f)}  {p}\n' for p, f in sorted(fs.items()))
    def flt(t): t.uid = t.gid = 0; t.uname = t.gname = 'root'; t.mode = 0o755 if t.isdir() else 0o644; t.pax_headers = {}; return t
    with tarfile.open(f'{W}/r18.tgz', 'w:gz', format=tarfile.GNU_FORMAT) as t: t.add(P, '.', filter=flt)
    h = md5(f'{W}/r18.tgz'); open(f'{W}/r18.tgz.md5', 'w').write(h); print(f'发布包 {W}/r18.tgz {os.path.getsize(W + "/r18.tgz") // 1024} KB，{len(fs)} 个文件，指纹 {h}')

for step in ([pull, plan, patch, pack] if CMD == 'all' else [dict(pull=pull, plan=plan, patch=patch, pack=pack)[CMD]]):
    if step is pack and os.path.exists(f'{W}/bad.txt') and CMD == 'pack': sys.exit(f'上次核对有问题没解决：{W}/bad.txt')
    print('==', step.__name__, time.strftime('%T')); step()
    if bad:
        open(f'{W}/bad.txt', 'a').write('\n'.join(bad) + '\n'); print(f'\n有 {len(bad)} 个问题，不出包：'); [print(' -', x) for x in bad[:60]]
        if step is not plan or CMD != 'all': sys.exit(1)
    elif step is plan and os.path.exists(f'{W}/bad.txt'): os.remove(f'{W}/bad.txt')
if bad: sys.exit(1)
