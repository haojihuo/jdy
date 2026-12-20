#!/usr/bin/env python3
"""两遍都没打到位的接口，逐条写原因。用法：missed.py <结果目录> <关> <开> > 没覆盖.tsv"""
import sys, json, os, collections
root, *runs = sys.argv[1:]
best = {}; allr = collections.defaultdict(list)
for n in runs:
    for l in open(os.path.join(root, n, '结果.jsonl'), encoding='utf-8'):
        j = json.loads(l); allr[j['key']].append(j)
        if j.get('reach') or j['key'] not in best: best[j['key']] = j
def text(x):
    b = x.get('b')
    try:
        d = json.loads(b) if isinstance(b, str) else b
        if isinstance(d, dict):
            e = d.get('errors') or d.get('fieldErrors'); m = str(d.get('message') or d.get('msg') or d.get('code') or '')
            return (m + ('；' + json.dumps(e, ensure_ascii=False) if e else ''))[:160]
    except Exception: pass
    return str(b or '')[:100]
print('服务\t方法\t路径\t状态码\t原因\t返回的话'); cnt = collections.Counter(); svc = collections.Counter()
for k, j in sorted(best.items()):
    if j.get('reach'): continue
    r = j['r'] if isinstance(j['r'], dict) else {}
    x = r.get(j.get('gold') or '') or next((r[w] for w in ('a_super', 'plat_super', 'p_super', '直打:带口令') if isinstance(r.get(w), dict)), {})
    c = x.get('c'); t = text(x).replace('\t', ' ').replace('\n', ' '); p = k.split('\t')[2]
    if j.get('skip'): w = '故意不打：' + str(j['skip'])
    elif any(s in p for s in ('{act}', '{action}', '{op}', '{decision}')): w = '动作名没填对'
    elif c == 404: w = '编号对应的数据没有，或当前状态查不到'
    elif c == 422: w = '内容不合格'
    elif c == 403: w = '该管的人也被拒（开关、套餐或角色没配）'
    elif c in (400, 409, 410): w = '数据状态不对'
    elif c == 401: w = '要签名或专门的凭证'
    else: w = f'其他（{c}）'
    cnt[w.split('：')[0]] += 1; svc[k.split('\t')[0]] += 1
    print(f'{k}\t{c}\t{w}\t{t}')
n = len(best); m = sum(cnt.values())
print(f'共 {n}，打到位 {n-m}（{(n-m)*100/n:.1f}%），没到位 {m}：{dict(cnt)}；按服务 {dict(svc.most_common())}', file=sys.stderr)
