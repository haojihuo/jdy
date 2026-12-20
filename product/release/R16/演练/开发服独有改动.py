#!/usr/bin/env python3
# 只读：这次会覆盖或删除的开发服务器文件，逐个判断「开发服务器上的版本」是从哪来的。来源不明 = 可能是别人直接在开发服务器上改的，覆盖会丢。
import os, hashlib, subprocess, sys
H = os.path.expanduser('~/.jdy2-r16/'); R = os.path.abspath(os.path.dirname(__file__) + '/../../../..'); L = H + 'dev/live/'
def rd(p): return open(p, 'rb').read() if os.path.isfile(p) else None
def blob(b): return hashlib.sha1(b'blob %d\0' % len(b) + b).hexdigest()
def w(b): return {os.path.relpath(f'{d}/{f}', b) for d, _, fs in os.walk(b) for f in fs}
hit = {}
for l in open(H + 'dev/清单.tsv', encoding='utf8'):
    if l[0] == '#': continue
    a, p = l.rstrip('\n').split('\t')[:2]
    if a in 'MD' and a != '-': hit[p] = a
lp = lambda p: p.replace('server/', 'bin/', 1) if p.startswith('server/') else p
for t in ('newcube', 'vueweb'):
    b = dict(x.rstrip('\n').split(None, 1)[::-1] for x in open(f'{H}dev/{t}.before.md5'))
    for p, m in b.items():
        if m != '-': hit.setdefault(p.strip(), 'M')
known = {}
ids = {p: blob(rd(L + lp(p))) for p in hit if rd(L + lp(p)) is not None}
out = subprocess.run(['git', '-C', R, 'cat-file', '--batch-check'], input='\n'.join(ids.values()), capture_output=True, text=True).stdout.split('\n')
git = {x.split()[0] for x in out if ' blob ' in x}
c = {}; bad = []
for p, i in sorted(ids.items()):
    b = rd(L + lp(p)); pr = rd(H + 'prod/live/' + lp(p)); ws = rd(f'{R}/{p}')
    up = rd(f'{R}/upstream/{p}')
    k = '和正式站现版相同' if b == pr else '和工作区相同' if b == ws else '仓库里某个旧提交' if i in git else '上游原样' if b == up else '来源不明'
    c[k] = c.get(k, 0) + 1
    if k == '来源不明': bad.append((hit[p], p, hashlib.md5(b).hexdigest()))
print(c); print('来源不明', len(bad)); [print(' ', *x) for x in bad]
new = w(L) - w(H + 'prod/live/')
