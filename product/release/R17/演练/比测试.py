"""比较两棵树的 phpunit 结果（junit）。用法：比测试.py <log目录> [服务...]"""
import sys,glob,os,xml.etree.ElementTree as E
L=sys.argv[1]; names=sys.argv[2:] or sorted({os.path.basename(f)[4:-4] for f in glob.glob(L+'/new.*.xml')})
def rd(p):
    d={}
    try: r=E.parse(p).getroot()
    except Exception as e: return None
    for c in r.iter('testcase'):
        k=c.get('class','').split('\\')[-1]+'::'+c.get('name'); f=[x for x in c if x.tag in('failure','error')]
        d[k]=('F',(f[0].text or '').strip().replace('\n',' ')[:260]) if f else ('S' if c.find('skipped') is not None else 'P','')
    return d
for n in names:
    a,b=rd(f'{L}/new.{n}.xml'),rd(f'{L}/base.{n}.xml')
    if a is None or b is None: print(n,'缺结果',a is not None,b is not None); continue
    f=lambda d,s:[k for k in d if d[k][0]==s]
    print(f"{n}: 新 {len(a)} 条/{len(f(a,'F'))} 失败/{len(f(a,'S'))} 跳过；底 {len(b)}/{len(f(b,'F'))}/{len(f(b,'S'))}")
    for k in f(a,'F'):
        if b.get(k,('',))[0]!='F': print('   新增失败 ' if k in b else '   新用例失败 ',k,'|',a[k][1])
