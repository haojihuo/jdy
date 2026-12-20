# 【只读】在任务机上跑（python3 -I -，走标准输入，不落文件）。只算指纹。前面会接上 WANT：每行 类别<TAB>指纹<TAB>路径
import os, zipfile, hashlib
Q = os.environ.get('R18_J', '/opt/jdy2') + '/qrstudio'; D = 'BOOT-INF/classes/'
m = lambda b: hashlib.md5(b).hexdigest(); w = [l.split('\t') for l in WANT.strip().split('\n')]; bad = 0
z = zipfile.ZipFile(Q + '/current.jar'); names = set(z.namelist())
print('  程序包', os.path.basename(os.path.realpath(Q + '/current.jar')), '整包指纹', m(open(Q + '/current.jar', 'rb').read()))
def chk(kind, name, have, want):
    global bad
    if have != want: bad += 1; print(f'  不符 {kind} {name}：线上 {have[:12]}，核对过的 {want[:12]}')
for kind, h, p in w:
    if kind == '类': chk(kind, p, m(z.read(D + p)) if D + p in names else '没有', h)
    else: f = f'{Q}/backend/{p}'; chk(kind, p, m(open(f, 'rb').read()) if os.path.isfile(f) else '没有', h)
for n in NEW.split():
    if D + n in names: bad += 1; print(f'  程序包里已经有新加的类 {n}，和预期不同')
print(f'  查了 {len(w)} 项，不符 {bad} 项：' + ('是核对过的版本，可以换' if not bad else '不是核对过的版本，先不要发 qrstudio 这一步'))
