# 演练用：把发布脚本和发布包复制到 ~/.jdy2-r18-fake，地址换成 fake-*，固定目录换成 /tmp/h/…，重算指纹。不动正式的包。
import os, re, shutil, hashlib, tarfile
H = os.path.expanduser; D = os.path.dirname(os.path.dirname(os.path.abspath(__file__))); F = H('~/.jdy2-r18-fake'); S = H('~/.jdy2-r18/prod'); W = F + '/prod'
def fix(b):
    for a, c in ((b'/opt/jdy2', b'/tmp/h/opt/jdy2'), (b'export HOME=/root ', b'export HOME=/tmp/h/root '), (b'/root/r18', b'/tmp/h/root/r18'), (b'/etc/cron.d', b'/tmp/h/etc/cron.d'), (b'/etc/nginx/conf.d', b'/tmp/h/etc/nginx/conf.d')): b = b.replace(a, c)
    return b
md5 = lambda b: hashlib.md5(b).hexdigest()
rd = lambda p: open(p, 'rb').read()
for p in (F + '/R18', W): shutil.rmtree(p, ignore_errors=True)
shutil.copytree(D, F + '/R18', ignore=shutil.ignore_patterns('演练', '*.tsv', '核查', '靶场nginx')); os.makedirs(W)
open(F + '/inject', 'w').close()
t = open(F + '/R18/r18.sh').read().replace('110.42.0.134', 'fake-edge').replace('172.16.0.$h', 'fake-$h').replace('-o "ProxyCommand=ssh -o BatchMode=yes -o ControlPath=none -W %h:%p $E0" ', '')
# 假主机的执行器会等后台进程结束，fe-build 实际是同步跑完的：放宽到 30 分钟（只改假包）
a0 = 'try 9 60 "cd $B; setsid nohup bash x/frontend.sh'; assert t.count(a0) == 1; t = t.replace(a0, 'try 9 1800 "cd $B; setsid nohup bash x/frontend.sh')
assert 'root@fake-$h' in t and '172.16.0.$h' not in t; open(F + '/R18/r18.sh', 'w').write(t)
P = W + '/pk'; shutil.copytree(S + '/pk', P)
for f in os.listdir(D + '/remote'): shutil.copyfile(f'{D}/remote/{f}', f'{P}/{f}')
for f in os.listdir(P):
    if f.endswith(('.sh', '.php')): b = fix(rd(f'{P}/{f}')); open(f'{P}/{f}', 'wb').write(b)
rows = []
for l in open(P + '/list.tsv'):
    r = l.rstrip('\n').split('\t')
    if r[0] in ('A', 'M') and r[1].startswith('server/'):
        b = fix(rd(f'{P}/tree/{r[1]}')); open(f'{P}/tree/{r[1]}', 'wb').write(b); r[3] = md5(b)
        if r[2] != '-': r[2] = md5(fix(rd(f'{S}/live/bin/{r[1][7:]}')))
    rows.append('\t'.join(r) + '\n')
open(P + '/list.tsv', 'w').writelines(rows)
fs = sorted(os.path.relpath(os.path.join(a, f), P) for a, _, c in os.walk(P) for f in c if f != 'sums')
open(P + '/sums', 'w').writelines(f'{md5(rd(P + "/" + f))}  {f}\n' for f in fs)
def flt(t): t.uid = t.gid = 0; t.uname = t.gname = 'root'; t.mode = 0o755 if t.isdir() else 0o644; t.pax_headers = {}; return t
with tarfile.open(W + '/r18.tgz', 'w:gz', format=tarfile.GNU_FORMAT) as t: t.add(P, '.', filter=flt)
open(W + '/r18.tgz.md5', 'w').write(md5(rd(W + '/r18.tgz'))); print('演练包', len(fs))
