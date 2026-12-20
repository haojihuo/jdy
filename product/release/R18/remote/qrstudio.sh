# 二维码服务：qrstudio.sh check | go | after | back。只在任务机（二维码服务只有一份）。
# 只把补丁改到的类（建表自愈、按系统核对 XL、扫码页提示 OB，清单见 新类.md5）换进现在的程序包，别的内容一个字节不动；
# 线上这些类和核对过的旧版（旧类.md5）不一样就停。换的时候二维码服务会断十几到几十秒。按系统核对要问网关，所以要在网关换完以后
source "$(dirname "$0")/common.sh"; Q=$J/qrstudio; W=$B/qr; N=$X/qrstudio; U=jdy2-qrstudio
[[ -L $Q/current.jar && -f $Q/current.jar ]] || { echo "$ME 没有二维码服务，跳过"; exit 1; }
mkdir -p -m 700 "$W"; P=${R18_QR_PORT:-$(bash -c 'source '"$J"'/bin/lib.sh; load_conf; echo ${JDY2_QRSTUDIO_PORT:-9218}' r18)}
jar() { python3 -I - "$@" <<'PY'
import sys, zipfile, hashlib, os
cmd, src, new = sys.argv[1:4]; D = 'BOOT-INF/classes/'
rd = lambda n: dict(reversed(l.rstrip('\n').split('  ', 1)) for l in open(f'{new}/{n}', encoding='utf8'))
old, want = rd('旧类.md5'), rd('新类.md5'); z = zipfile.ZipFile(src); m = lambda b: hashlib.md5(b).hexdigest()
have = {k: (m(z.read(D + k)) if D + k in z.NameToInfo else '-') for k in want}
if have == want: print('new'); sys.exit()
if any(have[k] != old.get(k, '-') for k in want): print('unknown ' + ' '.join(k for k in want if have[k] != old.get(k, '-'))); sys.exit()
if cmd == 'state': print('old'); sys.exit()
dst = sys.argv[4]; o = zipfile.ZipFile(dst, 'w', allowZip64=True); add_after = {}
for k in want:   # 新类放在同一个目录最后一个文件后面；目录本身没有就放在同包上一级的最后
    if k not in old:
        d = D + os.path.dirname(k) + '/'; c = [i for i, e in enumerate(z.infolist()) if e.filename.startswith(d)] or [max(i for i, e in enumerate(z.infolist()) if e.filename.startswith(D + 'com/qrstudio/'))]
        add_after.setdefault(max(c), []).append(k)
tpl = z.getinfo(D + next(iter(old)))
def add(e, b):
    i = zipfile.ZipInfo(e.filename, e.date_time); i.compress_type = e.compress_type; i.external_attr = e.external_attr; i.create_system = e.create_system; o.writestr(i, b)
dirs = {e.filename for e in z.infolist()}
for k, e in enumerate(z.infolist()):
    n = e.filename[len(D):] if e.filename.startswith(D) else ''
    add(e, open(f'{new}/{n}', 'rb').read() if n in want else z.read(e))
    for n in add_after.get(k, []):
        d = D + os.path.dirname(n) + '/'
        if d not in dirs: i = zipfile.ZipInfo(d, tpl.date_time); i.external_attr = 0o40755 << 16 | 0x10; i.create_system = tpl.create_system; o.writestr(i, b''); dirs.add(d)
        i = zipfile.ZipInfo(D + n, tpl.date_time); i.compress_type = tpl.compress_type; i.external_attr = tpl.external_attr; i.create_system = tpl.create_system; o.writestr(i, open(f'{new}/{n}', 'rb').read())
o.close(); a, b = z, zipfile.ZipFile(dst); A = {e.filename: (e.CRC, e.compress_type) for e in a.infolist()}; Z = {e.filename: (e.CRC, e.compress_type) for e in b.infolist()}
diff = {f for f in set(A) | set(Z) if A.get(f) != Z.get(f) and not f.endswith('/')}; assert diff == {D + k for k in want}, diff; assert b.testzip() is None; print('made')
PY
}
up() { local i; for ((i=0; i<90; i++)); do [[ "$(curl -s -o /dev/null -m 3 -w '%{http_code}' "http://127.0.0.1:$P/actuator/health")" == 200 ]] && break; sleep 2; done
  [[ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$P/actuator/health")" == 200 && "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$P/api/v1/context")" == 401 ]]; }
link() { ln -sfn "$1" "$Q/current.jar.r18tmp"; mv -Tf "$Q/current.jar.r18tmp" "$Q/current.jar"; }
src() {   # 源码一起打上，以后重新构建不会丢。会动到别的文件就不打
  local o; o=$(bash "$X/tree/server/market-patches/qrstudio/apply.sh" "$Q" --dry-run 2>&1) || { echo "$ME 源码形状对不上：$(tail -3 <<< "$o")"; return 1; }
  o=$(grep -E '~|\+' <<< "$o" | grep -vE 'TenantFirstInitRecovery(Test)?\.java|TenantDatabase(Migration|Provision)Service\.java|managescope/|QrConfigService\.java|ScanMobilePage(PlatformConfigTest)?\.java|已是最新|已打过' || true); [[ -z $o ]] || { echo "$ME 源码补丁会动到别的文件：$o"; return 1; }; }
back() { [[ -s $W/old ]] || { echo "$ME 二维码服务没换过"; return 0; }
  if [[ -f $W/src.tgz ]]; then mv "$Q/backend/src" "$W/src.bad.$(date +%s)"; tar xzf "$W/src.tgz" -C "$Q/backend"; fi   # 源码整份回到换之前
  link "$(cat "$W/old")"; systemctl restart $U; up || { echo "$ME 换回旧版后还是不正常，马上看 $J/logs/qrstudio.log"; return 1; }; rm -f "$W/old"; echo "$ME 二维码服务已换回旧版"; }
s=$(jar state "$Q/current.jar" "$N")
case "${1:?}" in
  check) case $s in new) echo "$ME 二维码服务已经是新版";; old) src && echo "$ME 二维码服务是核对过的旧版，可以换";; *) echo "$ME 线上二维码程序和核对过的旧版不同：${s#unknown }。不能换，告诉总控"; exit 1;; esac;;
  go) [[ $s != new ]] || { up && echo "$ME 二维码服务已经是新版" && exit 0; exit 1; }; [[ $s == old ]] || { echo "$ME 线上二维码程序和核对过的旧版不同，停"; exit 1; }
    up || { echo "$ME 换之前就不正常，停"; exit 1; }; src || exit 1
    n=$Q/releases/qrstudio-r18-$(date +%Y%m%d%H%M%S).jar; [[ $(jar make "$Q/current.jar" "$N" "$n.tmp") == made ]] || { echo "$ME 新程序包没做成，线上没动"; exit 1; }; chmod 644 "$n.tmp"; mv "$n.tmp" "$n"
    readlink -f "$Q/current.jar" > "$W/old"; [[ -f $W/src.tgz ]] || tar czf "$W/src.tgz" -C "$Q/backend" src
    bash "$X/tree/server/market-patches/qrstudio/apply.sh" "$Q" > "$W/apply.log" 2>&1 || { tail -3 "$W/apply.log"; back; exit 1; }
    link "$n"; systemctl restart $U; if ! up; then echo "$ME 新版起不来，换回旧版"; back || true; exit 1; fi; echo "$ME 二维码服务已换新：$(basename "$n")";;
  after) [[ $s == new ]] && up && bash "$X/tree/server/market-patches/qrstudio/apply.sh" "$Q" --check >/dev/null 2>&1 && echo "$ME 二维码服务是新版，健康检查和登录检查都对" || { echo "$ME 二维码服务不对（$s）"; exit 1; };;
  back) back;;
  *) exit 2;; esac
