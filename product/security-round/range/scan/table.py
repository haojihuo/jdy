#!/usr/bin/env python3
"""把几轮扫描结果合成接口表。用法：table.py <扫描结果目录> <关的那轮> <开的那轮> [人工结论.tsv] > RG-接口.tsv
人工结论.tsv 每行：服务\t方法\t路径\t结论（盖过自动结论）"""
import sys, json, os
root, off, on = sys.argv[1:4]; here = os.path.dirname(os.path.abspath(__file__))
man = {}
if len(sys.argv) > 4:
    for l in open(sys.argv[4], encoding='utf-8'):
        f = l.rstrip('\n').split('\t')
        if len(f) >= 4: man[tuple(f[:3])] = f[3]
def load(n):
    d = {}; p = os.path.join(root, n, '结果.jsonl')
    if os.path.exists(p):
        for l in open(p, encoding='utf-8'):
            j = json.loads(l); o = d.get(j['key'])
            if o and o.get('reach') and not j.get('reach'): continue
            d[j['key']] = j
    return d
A, B = load(off), load(on); tot = hit = 0
print('服务\t方法\t路径\t结论\t实测还是读代码\t备注')
for l in open(os.path.join(here, '..', '..', '接口清单.tsv'), encoding='utf-8').read().split('\n')[1:]:
    f = l.split('\t')
    if len(f) < 3: continue
    k = '\t'.join(f[:3]); j = A.get(k) or B.get(k); tot += 1
    if not j: print(f'{k}\t没扫到\t没跑\t'); continue
    if j.get('skip'): print(f'{k}\t没测\t没跑\t{j["skip"]}'); continue
    r = j['r']; hit += 1
    if j.get('int'):
        c = f"外部：未登录 {r.get('外部:未登录',{}).get('c')}、普通登录 {r.get('外部:a_super',{}).get('c')}；直打不带口令：开关关 {r.get('直打:不带口令',{}).get('c')}、开 {((B.get(k) or {}).get('r',{}).get('直打:不带口令') or {}).get('c')}；带口令 {r.get('直打:带口令',{}).get('c')}"
    else:
        g = j.get('gold') or '正常'; c = f"{g} {r.get(g,{}).get('c')}；" + '、'.join(f'{n} {r[w]["c"]}' for w, n in (('未登录','未登录'),('b_super','外企业'),('a_emp','普通员工'),('a_admin_a','只管A的管理员'),('a_revoked','被收回的'),('a_disabled','已停用'),('未登录+伪造头','伪造头')) if w in r and w != g) if len(r) > 2 and 'b_super' in r or 'a_emp' in r else '、'.join(f'{w} {x["c"]}' for w, x in r.items())
    ok = j.get('reach') or (B.get(k) or {}).get('reach')
    head = man.get(tuple(f[:3])) or ('安全（自动扫描没发现越权；没人工深挖）' if ok else '没打到位（参数或数据不合格，不能当成安全）')
    print(f'{k}\t{head}\t真发过请求\t{c}{"；" + j["via"] if j.get("via") else ""}')
print(f'合计 {tot}，发过 {hit}', file=sys.stderr)
