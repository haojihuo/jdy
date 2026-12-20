#!/usr/bin/env python3
"""在本机拼三棵树（~/.jdy2-r17/ct）：
  base        正式站现版（含线上自带的测试），给「和 R16 对比」用
  range-ready 候选包的完整代码：正式站现版 + R17 要发的文件（剥离后、补丁已打）。给靶场和复测起服务用，不含测试改动
  new         range-ready + 工作区最新的测试。没做完的组（AI 鼠标搭建、XI、XH）的测试不放，线上有旧版的用旧版"""
import os, shutil, subprocess, fnmatch, re, glob
HERE = os.path.dirname(os.path.abspath(__file__)); ns = {}; exec(open(f'{HERE}/../规则.py', encoding='utf8').read(), ns)
R = os.path.expanduser('~/.jdy2-r17/ws'); W = os.path.expanduser('~/.jdy2-r17/prod'); O = os.path.expanduser('~/.jdy2-r17/ct')
SV = sorted(d for d in os.listdir(W + '/live') if d.endswith('-service')); EX = ('jianji', 'packages', 'overlay')
def rs(a, b, *x): os.makedirs(b, exist_ok=True); subprocess.run(['rsync', '-a', *x, a + '/', b + '/'], check=True)
rows = [l.rstrip('\n').split('\t') for l in open(W + '/清单.tsv', encoding='utf8') if l[0] != '#']
def ver(v, live):
    t = f'{O}/{v}'; shutil.rmtree(t, ignore_errors=True)
    for d in SV + list(EX): rs(f'{W}/live/{d}', f'{t}/{d}')
    rs(f'{W}/live/bin', f'{t}/server'); rs(f'{W}/{live}/newcube', f'{t}/newcube'); return t
ver('base', 'live'); t = ver('range-ready', 'sim'); n = 0
for r in rows:
    a, p = r[0], r[1]
    if a == '-' or p.split('/')[0] not in SV + list(EX) + ['server']: continue
    n += 1
    if a == 'D': os.remove(f'{t}/{p}')
    else: os.makedirs(os.path.dirname(f'{t}/{p}'), exist_ok=True); shutil.copyfile(f'{W}/tree/{p}', f'{t}/{p}')
print('候选代码叠了', n, '个文件')
for f in ('清单.tsv', 'newcube.after.md5'): shutil.copyfile(f'{W}/{f}', f'{t}/{f}')
open(t + '/VERSION', 'w').write('R17 ' + open(W + '/r17.tgz.md5').read().strip() + '\n')
shutil.rmtree(O + '/new', ignore_errors=True); subprocess.run(['cp', '-Rp', t, O + '/new'], check=True); t = O + '/new'
bad = re.compile((ns['HOLD_TOKENS'] + '|' + ns['CUBE_TOKENS'] + '|INTERNAL_GUARD').encode()); c = 0; skip = []
for s, dst in [(x, x) for x in SV] + [('packages', 'packages'), ('overlay/newcube', 'newcube')]:
    for d, ds, fs in os.walk(f'{R}/{s}'):
        ds[:] = [x for x in ds if x not in ('vendor', 'node_modules', 'storage')]
        for f in fs:
            p = os.path.relpath(f'{d}/{f}', f'{R}/{s}')
            if not any(x in ('tests', 'Tests') for x in p.split('/')[:-1]): continue
            b = open(f'{d}/{f}', 'rb').read()
            if bad.search(b) or 'Cube' in f or 'internal-guard' in p: skip.append(f'{s}/{p}'); continue
            q = f'{t}/{dst}/{p}'; os.makedirs(os.path.dirname(q), exist_ok=True); open(q, 'wb').write(b); c += 1
print('放了', c, '个测试文件；没做完的组的测试没放', len(skip), '个'); print('\n'.join('  ' + x for x in skip))
for v in ('base', 'new'):
    for s in SV:
        for f in ('phpunit.xml', '.env.example'):
            src = f'{os.path.abspath(HERE + "/../../../..")}/{s}/{f}'
            if os.path.exists(src) and not os.path.exists(f'{O}/{v}/{s}/{f}'): shutil.copyfile(src, f'{O}/{v}/{s}/{f}')
