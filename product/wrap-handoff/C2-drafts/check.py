"""蓝图静态检查：类型表直接从 ai-service 源码读，不另写一份。用法 check.py <systems 目录>"""
import json,re,sys,glob,os
R='/Users/apple/Desktop/claude-project/low-code/'
src=open(R+'ai-service/app/Domain/Generation/Contract/FieldTypeVocabulary.php').read()
TYPES=set(re.findall(r"'(\w+)' => \['label'",src.split('CATALOG = [')[1].split('];')[0]))
fsrc=open(R+'ai-service/app/Domain/Generation/Contract/FormulaNormalizer.php').read()
FUN=set(re.findall(r"'([A-Z_]+)'",fsrc.split('ALLOWED_FUNCTIONS = [')[1].split('];')[0]))
KINDS={'metric','bar','line','pie','table','text'}; AGG={'sum','count','avg','max','min'}
CAP={'input_text','textarea','number','radio','checkbox','select','multi_select','date_time'}
def check(b):
    e=[]; cols={c['key']:c for c in b['columns']}; roles={r['key'] for r in b['roles']}; used=set()
    top=lambda k:{f['code']:f for f in cols[k].get('fields',[])}
    for c in b['columns']:
        n=c['name']
        if c.get('parent') and cols.get(c['parent'],{}).get('type')!='group': e.append(f'{n}: 父级不是分组')
        fs=c.get('fields',[])
        if c['type'] in('form','flow_form'):
            if not any(f.get('required') for f in fs): e.append(f'{n}: 没有任何必填字段')
            flat=[(f,None) for f in fs]+[(k,f) for f in fs for k in f.get('children',[])]
            codes=[x['code'] for x,_ in flat]
            if len(set(codes))!=len(codes): e.append(f'{n}: 字段编码重复')
            RES='id _id code type status created_at updated_at deleted_at created_by updated_by company_id system_id column_id definition_id form_key root_values subform_values parent_id'.split()
            for x in codes:
                if x in RES: e.append(f'{n}: 字段编码 {x} 是平台保留词，会被改名')
            labs=[x['label'] for x,p in flat if p is None]
            if len(set(labs))!=len(labs): e.append(f'{n}: 字段标题重复')
            for f,p in flat:
                w=f"{n}.{f['label']}"
                if f['type'] not in TYPES: e.append(f"{w}: 类型 {f['type']} 平台不认")
                if f['type'] in('select','radio','checkbox','multi_select') and len(f.get('options',[]))<2: e.append(f'{w}: 选项不足')
                if 'default' in f and 'options' in f and f['default'] not in f['options']: e.append(f'{w}: 默认值不在选项里')
                if f['type']=='subform' and not f.get('children'): e.append(f'{w}: 子表没有列')
                if f['type']=='select_data':
                    s=f.get('source')
                    if s not in cols: e.append(f'{w}: 来源不存在'); continue
                    st=top(s)
                    sr=set(cols[s].get('roles') or []); cr=set(c.get('roles') or [])
                    if sr and not (cr and cr<=sr): e.append(f"{w}: 来源「{cols[s]['name']}」只给部分角色看，能填这张表的人会选不到数据")
                    if not f.get('display'): e.append(f'{w}: 没写显示哪些列')
                    for d in f.get('display',[]):
                        if d not in st: e.append(f'{w}: 显示列 {d} 不存在')
                    sib={x['code']:x for x,q in flat if q is p}
                    for a,t in (f.get('map') or {}).items():
                        if a not in st or t not in sib: e.append(f'{w}: 带出 {a}->{t} 不存在')
                        elif st[a]['type']!=sib[t]['type'] : e.append(f"{w}: 带出类型不一致 {a}:{st[a]['type']} -> {t}:{sib[t]['type']}")
                        elif 'options' in st[a] and not set(st[a]['options'])<=set(sib[t].get('options',[])): e.append(f'{w}: 带出选项不一致 {a}')
                if 'formula' in f:
                    g=f['formula']
                    if f['type'] not in CAP: e.append(f'{w}: 这种类型不能挂公式')
                    refs=re.findall(r'\[([^\]]+)\]',g)
                    old=re.findall(r'\{([^}]+)\}',g)   # 旧写法 {标题}，formula-evaluator.ts 认
                    if old:
                        for r in old:
                            if r not in labs: e.append(f'{w}: 公式引用 {r} 不存在')
                        continue
                    if not refs: e.append(f'{w}: 公式没有引用字段')
                    for r in refs:
                        if r not in codes: e.append(f'{w}: 公式引用 {r} 不存在')
                        else:
                            q=[y for x,y in flat if x['code']==r][0]
                            if q is not None and p is None and not re.search(r'(SUM|COUNT|MAX|MIN|AVERAGE)\(\['+r+r'\]\)',g): e.append(f'{w}: 主表引用子表列没聚合')
                            if q is not None and p is not None and q is not p: e.append(f'{w}: 跨子表引用')
                    for fn in re.findall(r'([A-Z_]+)\s*\(',re.sub(r'\[[^\]]*\]','',g)):
                        if fn not in FUN: e.append(f'{w}: 函数 {fn} 不支持')
        for a in c.get('approval',[]):
            if a['mode']=='role':
                used.add(a['role'])
                if a['role'] not in roles: e.append(f"{n}: 审批角色 {a['role']} 没声明")
            if a['mode']=='memberField' and top(c['key']).get(a.get('field'),{}).get('type')!='member_picker': e.append(f"{n}: 审批人字段不对")
        if c['type']=='flow_form' and not c.get('approval'): e.append(f'{n}: 流程表单没有审批')
        for r in c.get('roles',[]):
            used.add(r)
            if r not in roles: e.append(f'{n}: 发布角色没声明')
        if c.get('print'):
            t=top(c['key'])
            for k in c['print']['fields']:
                if k not in t: e.append(f"{n}: 打印字段 {k} 不存在")
            for f in fs:
                if f['type']=='subform' and c['print'].get('subform')!=f['code']: e.append(f"{n}: 打印漏了明细表")
        if c['type']=='dashboard':
            if len(c['widgets'])<4: e.append(f"{n}: 看板只有 {len(c['widgets'])} 个组件")
            for w in c['widgets']:
                W=f"{n}.{w.get('title','?')}"
                if w['type'] not in KINDS: e.append(f"{W}: 组件类型 {w['type']} 平台不认")
                t=top(w['source']) if w['source'] in cols else {}
                if w['type']=='table':
                    for k in w['fields']:
                        if k not in t: e.append(f'{W}: 列 {k} 不存在')
                    continue
                f=t.get(w.get('field'))
                if not f: e.append(f"{W}: 指标字段不存在"); continue
                agg=w.get('agg','sum')
                if agg not in AGG: e.append(f'{W}: 聚合 {agg}')
                if agg!='count' and f['type']!='number': e.append(f"{W}: 对 {f['type']} 字段求和")
                if agg=='count' and not(f.get('required') or f['type']=='serial_number' or 'default' in f): e.append(f'{W}: 计数字段可能为空')
                if w['type'] in('bar','line','pie') and w.get('by') not in t: e.append(f'{W}: 缺少分组字段')
    for r in roles-used: e.append(f'角色 {r} 没有用到')
    return e
if __name__=='__main__':
    tot=0
    for p in sorted(glob.glob(sys.argv[1]+'/*.json')):
        b=json.load(open(p)); e=check(b); tot+=len(e)
        n=lambda t:sum(c['type']==t for c in b['columns'])
        print(f"{os.path.basename(p):26} 普通表单{n('form')} 流程表单{n('flow_form')} 看板{n('dashboard')} 打印{sum('print' in c for c in b['columns'])} 问题{len(e)}")
        if '-v' in sys.argv: [print('    -',x) for x in e]
    print('合计问题',tot)
