#!/usr/bin/env python3
# 组合测试用：在本机拼出两棵树 —— base = 正式站现版；new = 正式站现版 + 这次要发的文件（剥离后）。测试用例 new 取工作区最新、base 取线上自带的。
import os, shutil, subprocess, fnmatch
R = os.path.abspath(os.path.dirname(__file__) + '/../../../..'); W = os.path.expanduser('~/.jdy2-r16/prod'); O = os.path.expanduser('~/.jdy2-r16/ct')
SV = [s + '-service' for s in 'market billing installer partner ops ai'.split()]
def rs(a, b, *x): os.makedirs(b, exist_ok=True); subprocess.run(['rsync', '-a', *x, a + '/', b + '/'], check=True)
rows = [l.rstrip('\n').split('\t') for l in open(W + '/清单.tsv', encoding='utf8') if l[0] != '#']
for v in ('base', 'new'):
    t = f'{O}/{v}'; shutil.rmtree(t, ignore_errors=True)
    for d in SV + ['packages', 'overlay']: rs(f'{W}/live/{d}', f'{t}/{d}', '--exclude', 'vueweb/dist')
    rs(f'{W}/live/bin', f'{t}/server'); rs(f'{W}/{"live" if v == "base" else "sim"}/newcube', f'{t}/newcube')
t = O + '/new'; n = 0
for r in rows:
    a, p = r[0], r[1]
    if a == '-' or not (p.split('/')[0] in SV + ['packages', 'server', 'overlay']): continue
    n += 1
    if a == 'D': os.remove(f'{t}/{p}')
    else: os.makedirs(os.path.dirname(f'{t}/{p}'), exist_ok=True); shutil.copy(f'{W}/tree/{p}', f'{t}/{p}')
print('new 叠了', n, '个文件')
CUBE = ('*CubeBuild*', '*Cube[A-Z]*', '*Jdy2Cube*'); c = skip = 0
def test(p): return any(x in ('tests', 'Tests') for x in p.split('/')[:-1])
for s, dst in [(x, x) for x in SV] + [('packages', 'packages'), ('overlay/newcube', 'newcube')]:
    for d, ds, fs in os.walk(f'{R}/{s}'):
        ds[:] = [x for x in ds if x not in ('vendor', 'node_modules', 'storage')]
        for f in fs:
            p = os.path.relpath(f'{d}/{f}', f'{R}/{s}')
            if not test(p): continue
            if any(fnmatch.fnmatch(p, x) for x in CUBE): skip += 1; continue
            # ai-service 这次只发 AI 配置助手，别的 AI 功能留线上版：测试也只换教程问答和配置助手的
            if s == 'ai-service' and 'Guide' not in p: continue
            q = f'{t}/{dst}/{p}'; os.makedirs(os.path.dirname(q), exist_ok=True); shutil.copy(f'{d}/{f}', q); c += 1
print('new 放了', c, '个测试文件，AI 鼠标的', skip, '个没放')
for v in ('base', 'new'):
    for s in SV: 
        for f in ('phpunit.xml', '.env.example'):
            if os.path.exists(f'{R}/{s}/{f}') and (v, f) == ('new', 'phpunit.xml') or os.path.exists(f'{R}/{s}/{f}') and not os.path.exists(f'{O}/{v}/{s}/{f}'): shutil.copy(f'{R}/{s}/{f}', f'{O}/{v}/{s}/{f}')
    for s in ['backend'] + [f'services/{x}-service' for x in 'company forms users workflow print'.split()]:
        e = f'{R}/upstream/newcube/{s}/.env.example'
        if os.path.exists(e): shutil.copy(e, f'{O}/{v}/newcube/{s}/.env.example')
