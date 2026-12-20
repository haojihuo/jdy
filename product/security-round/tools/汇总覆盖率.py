#!/usr/bin/env python3
"""合并各安全包的 <包号>-接口.tsv，算覆盖率，列出还没结论的接口。
用法：python3 tools/汇总覆盖率.py [security-round 目录]。按（服务,方法,路径）三列与 接口清单.tsv 对。"""
import sys, os, csv, glob, collections, re
D = sys.argv[1] if len(sys.argv) > 1 else os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
def rows(p):
    with open(p, encoding='utf-8') as f:
        r = csv.reader(f, delimiter='\t'); next(r, None)
        for x in r:
            if x and x[0].strip() and not x[0].startswith('#'): yield x
MASTER = os.path.join(D, '接口清单.tsv')
master = {(r[0].strip(), r[1].strip(), r[2].strip()): r for r in rows(MASTER)}
VALID = {'安全', '有问题', '不适用'}
concl = {}; dup = []; orphan = []
for f in sorted(glob.glob(os.path.join(D, '*-接口.tsv'))):
    pkg = os.path.basename(f).split('-')[0]
    for r in rows(f):
        if len(r) < 4: continue
        k = (r[0].strip(), r[1].strip(), r[2].strip()); c = r[3].strip()
        c0 = c.split('（')[0].split('(')[0].strip()[:3] if c else ''
        c0 = next((v for v in VALID if c.startswith(v)), c)
        if k not in master: orphan.append((pkg, k)); continue
        if k in concl: dup.append((pkg, k))
        concl[k] = (pkg, c0, c)
total = len(master)
done = {k: v for k, v in concl.items() if v[1] in VALID}
by_pkg_total = collections.Counter(r[7] for r in master.values())
by_pkg_done = collections.Counter(v[0] for v in done.values())
print(f'接口总数 {total}；有结论 {len(done)}（{100*len(done)//total}%）；未结论 {total-len(done)}')
print('\n各包进度（有结论/总数，按 接口清单.tsv 的归包）：')
for pk in sorted(by_pkg_total):
    # 该包提交的结论数（按提交文件的包号统计）
    sub = sum(1 for v in done.values() if v[0] == pk)
    print(f'  {pk}: 清单 {by_pkg_total[pk]} 条，收到结论 {sub} 条')
by_result = collections.Counter(v[1] for v in done.values())
print('\n结论分布：', dict(by_result))
miss = [k for k in master if k not in done]
print(f'\n未结论 {len(miss)} 条（前 40）：')
for k in miss[:40]: print('  ', master[k][7], *k)
if dup: print(f'\n⚠ 重复提交 {len(dup)} 条（同一接口多个包都报）：', dup[:20])
if orphan: print(f'\n⚠ 对不上清单 {len(orphan)} 条（服务/方法/路径写错或清单该补）：', orphan[:20])
