#!/usr/bin/env python3
"""比对.py <不带SDK的产物> <带SDK的产物>：把文件名里的编号抹平后逐个比内容。只许在线文档相关不同。"""
import os, re, sys, collections, difflib
H = re.compile(rb'-[\w-]{8}(?=\.(?:js|css|png|svg|jpe?g|webp|woff2?|gif|mjs|wasm)\b)')
N = re.compile(r'-[\w-]{8}(?=\.\w+$)')
def load(d):
    o = collections.defaultdict(list)
    for r, _, fs in os.walk(d):
        for f in fs: p = os.path.relpath(f'{r}/{f}', d); o[N.sub('-编号', p)].append((p, H.sub(b'-X', open(f'{r}/{f}', 'rb').read())))
    return o
A, B = load(sys.argv[1]), load(sys.argv[2]); bad = 0; same = 0
def hunks(a, b):
    t = lambda s: re.split(r'(?<=[;,{}\[\]()\n])', s.decode('utf8', 'replace'))
    return [l for l in difflib.unified_diff(t(a), t(b), lineterm='', n=0) if l[:1] in '+-' and l[:3] not in ('+++', '---')]
for k in sorted(set(A) | set(B)):
    ca = collections.Counter(c for _, c in A.get(k, [])); cb = collections.Counter(c for _, c in B.get(k, [])); same += sum((ca & cb).values())
    x = [(p, c) for p, c in A.get(k, []) if c not in cb]; y = [(p, c) for p, c in B.get(k, []) if c not in ca]
    if not x and not y: continue
    print(f'不同 {k}：旧 {[p for p, _ in x]} 新 {[p for p, _ in y]}')
    if len(x) == len(y):   # 按大小配对后逐段列出差别
        for (p, a), (q, b) in zip(sorted(x, key=lambda i: len(i[1])), sorted(y, key=lambda i: len(i[1]))):
            print(f'  {p} → {q}')
            for l in hunks(a, b)[:40]: print('   ', l[:300])
print(f'内容一样的文件 {same} 个；旧 {sum(map(len, A.values()))} 个，新 {sum(map(len, B.values()))} 个')
