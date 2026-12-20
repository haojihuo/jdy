#!/usr/bin/env bash
# 33：功能配置总览的状态快照（平台后台第一波 W4；方案 product/admin-plan/A4 §2.3 C1，契约 product/22 W4）。幂等，可反复跑。
#
#   用法：bash 33-config-status.sh                 安装 / 更新：/opt/jdy2/bin/config-status.sh、/opt/jdy2/bin/config-registry.json、
#                                                  触发目录 /opt/jdy2/run/config-probe/、/etc/cron.d/jdy2-config-status，然后跑一次
#         bash 33-config-status.sh --dry-run       什么都不写，只列出会做什么（生成的文件渲染到 /tmp/jdy2-mkt-dry-33.* 比差异）
#         bash 33-config-status.sh selftest [--out=/tmp/jdy2-<x>/config-status.json]
#                                                  不安装：把运行脚本渲染到临时目录，按仓库里的登记表跑一次，产物写到 --out（缺省临时目录），
#                                                  打印每个模块的红黄绿（只打印模块名和状态，不打印任何值）。只读 jdy2.conf / 各 .env。
#
#   产物 /opt/jdy2/run/config-status.json（640 root:nginx，网关 GET /api/v1/ops/config/status 只读它）：
#     · 每个登记的键只输出 SET / EMPTY / MISSING；登记了 type 的非密钥键才输出值，且值必须符合 type 的格式（mask4 只给前 4 位 + ***）；
#     · 键名含 PASS / SECRET / TOKEN / KEY / SALT / PRIVATE / CREDENTIAL 的一律按密钥处理，登记表写错了也不会输出值；
#     · 生成后用 jdy2.conf 里所有 PASS / SECRET / TOKEN / KEY 的值（以及各 .env 里同类键的值）回扫产物，命中任何一个：
#       不写正常产物，改写一份只有 error=secret_scan_failed 的产物（页面显示「自检未通过」），日志和 syslog 记命中的键名（不记值），退出 4。
#   触发：网关 POST /api/v1/ops/config/probe 在 /opt/jdy2/run/config-probe/ 下建空文件 request（目录 2770 root:nginx）；
#         cron 每分钟 `config-status.sh --if-triggered` 看到就删掉并重跑。文件内容一概不读。
#   cron：每 5 分钟全量一次 + 每分钟看触发文件；flock 单实例；日志 /opt/jdy2/logs/config-status.log（每次一行，只有计数和键名）。
#
#   登记表条件写法（config-registry.json 的 rules[].when / enabled / deployed）：
#     {"all":[…]} {"any":[…]} {"not":{…}}
#     {"k":"<源>:<键>","state":"SET|EMPTY|MISSING|UNSET"}                     UNSET = EMPTY 或 MISSING
#     {"k":…,"eq":"v"} / "ne" / "in":[…] / "nin":[…] / "same":"<源>:<键>"     只能用在非密钥键上（取值缺失时用 default，再没有按空串）；bool 值先归一成 true / false
#     {"p":"<探针 id>","ok":true|false} / "lt":n / "gt":n                      探针没跑（地址没配）时 ok 既不是 true 也不是 false
#     {"src":"<源>","exists":true|false}                                       该 .env 文件在不在（服务部署了没有）
#   探针：http（url 或 url_from + suffix / suffix_from，只认 http(s)，不跟跳转，5 秒）、tcp、systemd（只认 jdy2-*）、
#         file（只认 /etc/cron.d/jdy2-* 与 /opt/jdy2/**）、age / newest（文件 / 目录最新修改距今）、disk（剩余百分比）、cert（证书剩余天数）。
#
#   只写：/opt/jdy2/bin/config-status.sh、/opt/jdy2/bin/config-registry.json、/opt/jdy2/run/config-probe/、/opt/jdy2/run/config-status.{json,lock}、
#         /opt/jdy2/logs/config-status.log、/etc/cron.d/jdy2-config-status。不碰库、不碰 hardsys / jdy2-hs、不改任何 .env。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码
[[ "$(id -u)" == 0 ]] || die "要 root（要读 600 的 jdy2.conf 和 640 的各 .env）"

MODE=install
SELF_OUT=""
for a in "$@"; do
  case "$a" in
    --dry-run) MKT_DRY=1 ;;
    selftest) MODE=selftest ;;
    --out=*) SELF_OUT="${a#--out=}" ;;
    *) die "用法：$0 [--dry-run] | selftest [--out=/tmp/jdy2-<x>/config-status.json]" ;;
  esac
done

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REG_SRC=""
for f in "$HERE/config-registry.json" "$JDY2_ROOT/src/server/config-registry.json"; do
  [[ -f "$f" ]] && { REG_SRC="$f"; break; }
done
[[ -n "$REG_SRC" ]] || die "找不到 config-registry.json（应和本脚本放在一起；sync-src.sh bin 只同步 *.sh，所以从 /opt/jdy2/src/server 跑本脚本，或手工放到 $HERE）"

RUNTIME="$JDY2_BIN/config-status.sh"
REGISTRY="$JDY2_BIN/config-registry.json"
CRON_FILE=/etc/cron.d/jdy2-config-status
TRIG_DIR="$JDY2_ROOT/run/config-probe"
STATUS_OUT="$JDY2_ROOT/run/config-status.json"

# ---------------------------------------------------------------- 运行脚本（/opt/jdy2/bin/config-status.sh）
render_runtime() {
cat <<'RUNTIME_EOF'
#!/usr/bin/env bash
# 功能配置总览的状态快照（由 /opt/jdy2/bin/33-config-status.sh 生成，别手改；说明见 33 的头部注释）。
#   config-status.sh                   全量生成 /opt/jdy2/run/config-status.json
#   config-status.sh --if-triggered    只有触发文件 /opt/jdy2/run/config-probe/request 在时才跑（cron 每分钟）
#   config-status.sh --out=/tmp/jdy2-<x>/f.json [--registry=<文件>]   自检用：产物写到临时目录（600 root）
set -euo pipefail
umask 077
REG=/opt/jdy2/bin/config-registry.json
OUT=/opt/jdy2/run/config-status.json
TRIG=/opt/jdy2/run/config-probe/request
LOCK=/opt/jdy2/run/config-status.lock
MODE=run
for a in "$@"; do
  case "$a" in
    --if-triggered) MODE=trig ;;
    --out=*) OUT="${a#--out=}" ;;
    --registry=*) REG="${a#--registry=}" ;;
    *) echo "用法：$0 [--if-triggered] [--out=/tmp/jdy2-<x>/f.json] [--registry=<文件>]" >&2; exit 2 ;;
  esac
done
[[ "$(id -u)" == 0 ]] || { echo "要 root" >&2; exit 1; }
case "$OUT" in
  /opt/jdy2/run/config-status.json) ;;
  /tmp/jdy2-*/*) [[ "$OUT" != *..* ]] || { echo "--out 不能含 .." >&2; exit 2; }; LOCK="$(dirname "$OUT")/config-status.lock"; TRIG="" ;;
  *) echo "--out 只能是默认路径或 /tmp/jdy2-*/ 下的文件" >&2; exit 2 ;;
esac
case "$REG" in /opt/jdy2/*|/tmp/jdy2-*) ;; *) echo "--registry 只能在 /opt/jdy2 或 /tmp/jdy2-* 下" >&2; exit 2 ;; esac
if [[ "$MODE" == trig ]]; then
  [[ -n "$TRIG" ]] && { [[ -e "$TRIG" || -L "$TRIG" ]] || exit 0; }
fi
exec 9>>"$LOCK"
flock -n 9 || exit 0
# 触发文件只看在不在：删掉（软链也只删链本身），内容一概不读
[[ -z "$TRIG" ]] || rm -f -- "$TRIG" 2>/dev/null || true
python3 -I - "$REG" "$OUT" <<'PY'
import datetime, grp, json, os, re, socket, subprocess, sys, time

REG_PATH, OUT_PATH = sys.argv[1], sys.argv[2]
DEFAULT_OUT = '/opt/jdy2/run/config-status.json'
T0 = time.time()
# 键名像密钥的，不管登记表怎么写都只输出状态
SECRET_NAME = re.compile(r'(PASS|SECRET|TOKEN|KEY|SALT|PRIVATE|CREDENTIAL)', re.I)
# 回扫用：jdy2.conf 里这些键的值（契约口径），外加各 .env 里同类键和登记为密钥的键
SCAN_NAME = re.compile(r'(PASS|SECRET|TOKEN|KEY|SALT|PRIVATE|CREDENTIAL)', re.I)
SCAN_MIN_LEN = 6
TYPES = {
    'int': re.compile(r'^-?\d{1,9}$'),
    'num': re.compile(r'^-?\d{1,9}(\.\d{1,4})?$'),
    'csv_int': re.compile(r'^\d{1,9}(,\d{1,9}){0,50}$'),
    'csv_word': re.compile(r'^[A-Za-z0-9_.-]{1,40}(,[A-Za-z0-9_.-]{1,40}){0,60}$'),
    'name': re.compile(r'^[A-Za-z0-9][A-Za-z0-9._:/+-]{0,79}$'),
    'rate': re.compile(r'^\d{1,7}([kKmMgG]|r/s|r/m)?$'),
    'url': re.compile(r'^https?://[A-Za-z0-9.-]{1,253}(:\d{1,5})?(/[A-Za-z0-9._~/-]{0,200})?$'),
    'urlpath': re.compile(r'^/[A-Za-z0-9._~/-]{0,200}$'),
    'host': re.compile(r'^[A-Za-z0-9.-]{1,253}$'),
}
BOOL_TRUE = {'true', '1', 'on', 'yes'}
BOOL_FALSE = {'false', '0', 'off', 'no'}
SRC_RE = re.compile(r'^[a-z][a-z0-9_]{0,19}$')
KEY_RE = re.compile(r'^[A-Z][A-Z0-9_]{0,79}$')
ID_RE = re.compile(r'^[a-z0-9][a-z0-9-]{0,39}$')
LEVEL_RANK = {'red': 3, 'yellow': 2}


def log(msg):
    print(time.strftime('%F %T') + ' ' + msg, flush=True)


def alert(msg):
    log('ALERT ' + msg)
    try:
        subprocess.run(['logger', '-t', 'jdy2-config-status', msg], timeout=5, check=False)
    except Exception:
        pass


class RegError(Exception):
    pass


# ------------------------------------------------------------------ 登记表
def load_registry(path):
    with open(path, encoding='utf-8') as f:
        reg = json.load(f)
    srcs = reg.get('sources') or {}
    for sid, s in srcs.items():
        p = s.get('path', '')
        if not SRC_RE.match(sid) or '..' in p or not (p == '/opt/jdy2/jdy2.conf' or (p.startswith('/opt/jdy2/') and p.endswith('.env'))):
            raise RegError('sources.%s 的路径不在白名单（只认 /opt/jdy2/jdy2.conf 和 /opt/jdy2/**/*.env）' % sid)
    keydefs, probes, mids = {}, {}, set()
    for m in reg.get('modules') or []:
        mid = m.get('id', '')
        if not ID_RE.match(mid) or mid in mids:
            raise RegError('模块 id 不合法或重复：%r' % mid)
        mids.add(mid)
        for kd in m.get('keys') or []:
            ref = kd.get('k', '')
            src, _, key = ref.partition(':')
            if src not in srcs or not KEY_RE.match(key):
                raise RegError('%s 的键 %r 不合法' % (mid, ref))
            if kd.get('type') and kd['type'] not in TYPES and kd['type'] not in ('bool', 'enum', 'mask4'):
                raise RegError('%s 的键 %s 的 type 不认识' % (mid, ref))
            keydefs.setdefault(ref, kd)
        for p in m.get('probes') or []:
            pid = p.get('id', '')
            if not ID_RE.match(pid) or pid in probes:
                raise RegError('探针 id 不合法或重复：%r' % pid)
            probes[pid] = p
    return reg, keydefs, probes


def is_secret(ref, kd):
    """登记为密钥，或键名像密钥。键名像密钥但登记为 bool / enum 的（如 *_TOKEN_ENFORCE 开关）例外：只会输出 true/false 或枚举里的字面值。"""
    key = ref.partition(':')[2]
    if kd.get('secret'):
        return True
    return bool(SECRET_NAME.search(key)) and kd.get('type') not in ('bool', 'enum')


# ------------------------------------------------------------------ 读配置
def parse_env(path):
    try:
        st = os.stat(path)
    except OSError:
        return None, None
    data = {}
    with open(path, encoding='utf-8', errors='replace') as f:
        for line in f:
            s = line.strip()
            if not s or s.startswith('#'):
                continue
            if s.startswith('export '):
                s = s[7:].lstrip()
            m = re.match(r'^([A-Za-z_][A-Za-z0-9_]*)=(.*)$', s)
            if not m:
                continue
            v = m.group(2).strip()
            if len(v) >= 2 and v[0] == v[-1] and v[0] in '"\'':
                v = v[1:-1]
            data[m.group(1)] = v
    return data, int(st.st_mtime)


def norm_bool(v):
    lv = v.strip().lower()
    if lv in BOOL_TRUE:
        return 'true'
    if lv in BOOL_FALSE:
        return 'false'
    return None


def render_value(kd, raw):
    """只给登记了 type 的非密钥键用。返回 (value, ok)；格式不符返回 (None, False)。"""
    t = kd.get('type')
    if t == 'bool':
        b = norm_bool(raw)
        return (b, b is not None)
    if t == 'enum':
        vals = [str(x) for x in kd.get('values') or []]
        return (raw, True) if raw in vals else (None, False)
    if t == 'mask4':
        body = raw
        prefix = ''
        m = re.match(r'^(https?://)(.*)$', raw)
        if m:
            prefix, body = m.group(1), m.group(2)
        return ((prefix + body[:4] + '***') if len(body) >= 8 else (prefix + '***'), True)
    rx = TYPES.get(t)
    if rx and rx.match(raw):
        return (raw, True)
    return (None, False)


# ------------------------------------------------------------------ 探针
def curl_code(url, domain):
    args = ['curl', '-s', '-o', '/dev/null', '-m', '5', '--max-redirs', '0', '--proto', '=http,https', '-w', '%{http_code} %{time_total}']
    m = re.match(r'^https?://([A-Za-z0-9.-]+)(:(\d+))?', url)
    if m and domain and m.group(1).lower() == domain.lower():
        port = m.group(3) or ('443' if url.startswith('https') else '80')
        args += ['--resolve', '%s:%s:127.0.0.1' % (m.group(1), port)]
    try:
        r = subprocess.run(args + ['--', url], capture_output=True, text=True, timeout=8)
        code, _, t = r.stdout.strip().partition(' ')
        return int(code or 0), int(float(t or 0) * 1000)
    except Exception:
        return 0, None


def file_ok_path(p):
    return isinstance(p, str) and '..' not in p and (p.startswith('/opt/jdy2/') or p.startswith('/etc/cron.d/jdy2-'))


def run_probe(p, fact, domain):
    t = p.get('type')
    res = {'id': p['id'], 'label': p.get('label', p['id']), 'ok': None, 'num': None, 'unit': None, 'code': None, 'ms': None, 'detail': ''}
    try:
        if t == 'http':
            url = p.get('url')
            if not url and p.get('url_from'):
                st, raw, kd = fact(p['url_from'], raw=True)
                if st != 'SET':
                    res['detail'] = '地址未配置，没有探测'
                    return res
                if not TYPES['url'].match(raw):
                    res.update(ok=False, detail='地址格式不对')
                    return res
                suffix = p.get('suffix') or ''
                if p.get('suffix_from'):
                    sst, sraw, _ = fact(p['suffix_from'], raw=True)
                    suffix = sraw if sst == 'SET' and TYPES['urlpath'].match(sraw) else '/'
                url = raw.rstrip('/') + (suffix if suffix.startswith('/') else '/' + suffix)
            if not url or not re.match(r'^https?://', url):
                res.update(ok=False, detail='地址格式不对')
                return res
            code, ms = curl_code(url, domain)
            ok = code in [int(x) for x in p.get('expect') or [200]]
            res.update(ok=ok, code=code, ms=ms, detail=('HTTP %d' % code) if code else '连不上')
        elif t == 'tcp':
            host, port = p.get('host', '127.0.0.1'), int(p.get('port', 0))
            if host not in ('127.0.0.1', '::1', 'localhost'):
                raise ValueError('tcp 探针只认本机')
            t1 = time.time()
            with socket.create_connection((host, port), timeout=3):
                pass
            res.update(ok=True, ms=int((time.time() - t1) * 1000), detail='端口可连')
        elif t == 'systemd':
            unit = p.get('unit', '')
            if not re.match(r'^jdy2-[a-z0-9-]{1,40}$', unit):
                raise ValueError('systemd 探针只认 jdy2-*')
            r = subprocess.run(['systemctl', 'is-active', unit], capture_output=True, text=True, timeout=5)
            state = r.stdout.strip()
            res.update(ok=(state == 'active'), detail=state if re.match(r'^[a-z-]{1,20}$', state) else '未知')
        elif t == 'file':
            path = p.get('path')
            if not file_ok_path(path):
                raise ValueError('路径不在白名单')
            ok = os.path.isfile(path)
            res.update(ok=ok, detail='在' if ok else '不存在')
        elif t in ('age', 'newest'):
            path = p.get('path')
            if not file_ok_path(path):
                raise ValueError('路径不在白名单')
            unit = p.get('unit', 'min')
            div = 3600 if unit == 'hour' else 60
            if t == 'age':
                mt = os.stat(path).st_mtime if os.path.exists(path) else None
            else:
                mt = None
                if os.path.isdir(path):
                    for n in os.listdir(path):
                        try:
                            v = os.lstat(os.path.join(path, n)).st_mtime
                        except OSError:
                            continue
                        mt = v if mt is None or v > mt else mt
            if mt is None:
                res.update(ok=False, detail='没有')
            else:
                age = int((time.time() - mt) // div)
                res.update(ok=True, num=age, unit=unit, detail='%d %s前' % (age, '小时' if unit == 'hour' else '分钟'))
        elif t == 'disk':
            path = p.get('path')
            if not file_ok_path(path + '/'):
                raise ValueError('路径不在白名单')
            sv = os.statvfs(path)
            pct = int(sv.f_bavail * 100 // sv.f_blocks) if sv.f_blocks else 0
            res.update(ok=True, num=pct, unit='pct', detail='剩余 %d%%（%d GB）' % (pct, sv.f_bavail * sv.f_frsize // (1 << 30)))
        elif t == 'cert':
            st, raw, _ = fact(p['path_from'], raw=True)
            if st != 'SET':
                res['detail'] = '没配证书，没有检查'
                return res
            if '..' in raw or not (raw.startswith('/opt/jdy2/') or raw.startswith('/etc/letsencrypt/')):
                raise ValueError('证书路径不在白名单')
            r = subprocess.run(['openssl', 'x509', '-noout', '-enddate', '-in', raw], capture_output=True, text=True, timeout=5)
            m = re.search(r'notAfter=(.+)$', r.stdout.strip())
            if r.returncode != 0 or not m:
                res.update(ok=False, detail='读不到证书')
                return res
            end = datetime.datetime.strptime(m.group(1).replace('  ', ' ').strip(), '%b %d %H:%M:%S %Y %Z')
            days = int((end - datetime.datetime.now(datetime.timezone.utc).replace(tzinfo=None)).total_seconds() // 86400)
            res.update(ok=True, num=days, unit='day', detail='%s 到期，剩 %d 天' % (end.strftime('%Y-%m-%d'), days))
        else:
            raise ValueError('探针类型不认识')
    except Exception as e:  # 探针出错不打印异常原文（可能带路径 / 地址），只给固定文字
        if res['ok'] is None:
            res.update(ok=False, detail='探测出错' if not isinstance(e, ValueError) else '登记表有误：' + str(e))
    return res


# ------------------------------------------------------------------ 主流程
def main():
    try:
        reg, keydefs, probedefs = load_registry(REG_PATH)
    except (OSError, ValueError, RegError) as e:
        alert('登记表读不了或不合法，没有生成：%s' % (e if isinstance(e, RegError) else type(e).__name__))
        return 3

    sources, envs = [], {}
    for sid, s in reg['sources'].items():
        data, mtime = parse_env(s['path'])
        envs[sid] = data
        sources.append({'id': sid, 'label': s.get('label', sid), 'state': 'present' if data is not None else 'missing', 'mtime': mtime})

    def fact(ref, raw=False):
        src, _, key = ref.partition(':')
        kd = keydefs.get(ref, {})
        data = envs.get(src)
        if data is None or key not in data:
            st, val = 'MISSING', None
        elif data[key] == '':
            st, val = 'EMPTY', ''
        else:
            st, val = 'SET', data[key]
        if raw:
            return st, val, kd
        return st, val, kd

    def eff(ref):
        if ref not in keydefs:
            raise RegError('条件引用了没登记的键 %s' % ref)
        kd = keydefs[ref]
        if is_secret(ref, kd):
            raise RegError('条件不能比较密钥键 %s 的值' % ref)
        st, val, _ = fact(ref)
        if st != 'SET':
            val = kd.get('default')
        if val is None:
            return ''
        val = str(val)
        if kd.get('type') == 'bool':
            return norm_bool(val) or val
        return val

    domain = ''
    dst, dval, _ = fact('conf:JDY2_DOMAIN')
    if dst == 'SET' and TYPES['host'].match(dval or ''):
        domain = dval

    probes = {pid: run_probe(p, fact, domain) for pid, p in probedefs.items()}

    def cond(c):
        if not isinstance(c, dict):
            raise RegError('条件格式不对')
        if 'all' in c:
            return all(cond(x) for x in c['all'])
        if 'any' in c:
            return any(cond(x) for x in c['any'])
        if 'not' in c:
            return not cond(c['not'])
        if 'src' in c:
            return (envs.get(c['src']) is not None) == bool(c.get('exists', True))
        if 'k' in c:
            ref = c['k']
            if 'state' in c:
                if ref not in keydefs:
                    raise RegError('条件引用了没登记的键 %s' % ref)
                st = fact(ref)[0]
                return st in ('EMPTY', 'MISSING') if c['state'] == 'UNSET' else st == c['state']
            v = eff(ref)
            if 'eq' in c:
                return v == str(c['eq'])
            if 'ne' in c:
                return v != str(c['ne'])
            if 'in' in c:
                return v in [str(x) for x in c['in']]
            if 'nin' in c:
                return v not in [str(x) for x in c['nin']]
            if 'same' in c:
                return v == eff(c['same'])
            raise RegError('条件缺少比较方式')
        if 'p' in c:
            if c['p'] not in probes:
                raise RegError('条件引用了没登记的探针 %s' % c['p'])
            r = probes[c['p']]
            if 'ok' in c:
                return r['ok'] is bool(c['ok'])
            if 'lt' in c:
                return r['num'] is not None and r['num'] < c['lt']
            if 'gt' in c:
                return r['num'] is not None and r['num'] > c['gt']
            raise RegError('条件缺少比较方式')
        raise RegError('条件格式不对')

    page_of = {}
    modules, summary = [], {}
    for m in reg['modules']:
        out = {
            'id': m['id'], 'title': m.get('title', m['id']), 'group': m.get('group', ''), 'kind': m.get('kind', 'env'),
            'page': m.get('page'), 'note': m.get('note'), 'status': 'green', 'conclusion': '', 'messages': [],
            'switch': None, 'keys': [], 'probes': [], 'actions': m.get('actions') or [],
            'configure': {k: (m.get('configure') or {}).get(k) for k in ('how', 'script', 'link')},
        }
        for kd in m.get('keys') or []:
            ref = kd['k']
            src, _, key = ref.partition(':')
            st = fact(ref)[0]
            item = {'src': src, 'key': key, 'label': kd.get('label', key), 'secret': is_secret(ref, kd), 'state': st}
            if not item['secret'] and kd.get('type') and st == 'SET':
                val, ok = render_value(kd, fact(ref)[1])
                if ok:
                    item['value'] = val
                    if kd['type'] == 'mask4':
                        item['masked'] = True
                else:
                    item['value_invalid'] = True
            out['keys'].append(item)
        for p in m.get('probes') or []:
            out['probes'].append(probes[p['id']])
        try:
            if m.get('switch'):
                ks = m['switch'].get('keys') or []
                on = sum(1 for r in ks if eff(r) == 'true')
                out['switch'] = {'label': m['switch'].get('label', '开关'), 'on': on, 'total': len(ks)}
            if out['kind'] == 'excluded':
                out['status'] = 'na'
            elif m.get('deployed') is not None and not cond(m['deployed']):
                out['status'] = 'absent'
            else:
                worst = 0
                for r in m.get('rules') or []:
                    if cond(r['when']):
                        lvl = r.get('level', 'yellow')
                        out['messages'].append({'level': lvl, 'text': r.get('msg', '')})
                        worst = max(worst, LEVEL_RANK.get(lvl, 2))
                if worst == 3:
                    out['status'] = 'red'
                elif worst == 2:
                    out['status'] = 'yellow'
                elif m.get('enabled') is not None and not cond(m['enabled']):
                    out['status'] = 'off'
                if m.get('enabled') is not None:
                    out['enabled'] = bool(cond(m['enabled']))
        except RegError as e:
            out['status'] = 'unknown'
            out['messages'].append({'level': 'yellow', 'text': '登记表有误：%s' % e})
        out['conclusion'] = {'red': '开着但不可用', 'yellow': '可用，有隐患', 'green': '可用', 'off': '未启用',
                             'absent': '未部署', 'na': '本页不涉及', 'unknown': '状态未知'}[out['status']]
        summary[out['status']] = summary.get(out['status'], 0) + 1
        modules.append(out)

    now = time.time()
    tz8 = datetime.timezone(datetime.timedelta(hours=8))
    snap = {
        'schema': 1,
        'registry_version': str(reg.get('version', '')),
        'generated_ts': int(now),
        'generated_at': datetime.datetime.fromtimestamp(now, tz8).isoformat(timespec='seconds'),
        'duration_ms': int((now - T0) * 1000),
        'groups': reg.get('groups') or [],
        'pages': reg.get('pages') or {},
        'sources': sources,
        'summary': summary,
        'modules': modules,
    }
    body = json.dumps(snap, ensure_ascii=False, separators=(',', ':'), sort_keys=False)

    # ---- 回扫：jdy2.conf 的 PASS/SECRET/TOKEN/KEY 值 + 各 .env 同类键 + 登记为密钥的键
    secrets = {}
    for sid, data in envs.items():
        if data is None:
            continue
        for k, v in data.items():
            ref = sid + ':' + k
            if SCAN_NAME.search(k) or (ref in keydefs and is_secret(ref, keydefs[ref])):
                if len(v) >= SCAN_MIN_LEN:
                    secrets.setdefault(v, ref)
    hits = []
    for v, ref in secrets.items():
        forms = {v, json.dumps(v, ensure_ascii=False)[1:-1], json.dumps(v)[1:-1]}
        if any(f and f in body for f in forms):
            hits.append(ref)
    if hits:
        alert('产物里出现了这些键的值，没有写入正常产物：%s' % ','.join(sorted(set(hits))))
        body = json.dumps({'schema': 1, 'generated_ts': int(now), 'generated_at': snap['generated_at'], 'error': 'secret_scan_failed',
                           'modules': [], 'summary': {}}, ensure_ascii=False)
        rc = 4
    else:
        rc = 0

    d = os.path.dirname(OUT_PATH)
    tmp = os.path.join(d, '.config-status.%d.tmp' % os.getpid())
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as f:
        f.write(body)
    if OUT_PATH == DEFAULT_OUT:
        os.chown(tmp, 0, grp.getgrnam('nginx').gr_gid)
        os.chmod(tmp, 0o640)
    os.replace(tmp, OUT_PATH)
    if rc == 0:
        log('ok %dms 模块 %d 个：%s；扫描 %d 个密钥值，未命中' % (int((time.time() - T0) * 1000), len(modules),
            ' '.join('%s=%d' % (k, v) for k, v in sorted(summary.items())), len(secrets)))
    return rc


sys.exit(main())
PY
RUNTIME_EOF
}

render_cron() {
cat <<EOF
# jdy2：功能配置总览的状态快照（平台后台 W4）。由 /opt/jdy2/bin/33-config-status.sh 生成，别手改。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
# 每 5 分钟全量一次
*/5 * * * * root $JDY2_BIN/jdy2-cronwrap.sh config-status -- $RUNTIME >> $JDY2_LOG/config-status.log 2>&1
# 每分钟看一眼「立即探测」的触发文件（没有就什么都不做）
* * * * * root $JDY2_BIN/jdy2-cronwrap.sh config-status-trigger -- $RUNTIME --if-triggered >> $JDY2_LOG/config-status.log 2>&1
EOF
}

check_registry() {   # check_registry <文件>：JSON 能解析、源路径在白名单、键 / 探针 id 合法（和运行脚本同一套校验）
  python3 -I - "$1" <<'PY'
import json, re, sys
reg = json.load(open(sys.argv[1], encoding='utf-8'))
src_ok = re.compile(r'^[a-z][a-z0-9_]{0,19}$')
for sid, s in reg['sources'].items():
    p = s['path']
    assert src_ok.match(sid) and '..' not in p and (p == '/opt/jdy2/jdy2.conf' or (p.startswith('/opt/jdy2/') and p.endswith('.env'))), sid
ids, pids = set(), set()
for m in reg['modules']:
    assert m['id'] not in ids, m['id']; ids.add(m['id'])
    for k in m.get('keys') or []:
        s, _, key = k['k'].partition(':')
        assert s in reg['sources'] and re.match(r'^[A-Z][A-Z0-9_]{0,79}$', key), k['k']
    for p in m.get('probes') or []:
        assert p['id'] not in pids, p['id']; pids.add(p['id'])
print('登记表：%d 个模块、%d 个探针' % (len(ids), len(pids)))
PY
}

# ---------------------------------------------------------------- selftest：不安装，渲染到临时目录跑一次
if [[ "$MODE" == selftest ]]; then
  WORK=$(umask 077 && mktemp -d /tmp/jdy2-w4-selftest.XXXXXX)
  OUT="${SELF_OUT:-$WORK/config-status.json}"
  case "$OUT" in /tmp/jdy2-*/*) ;; *) die "--out 只能在 /tmp/jdy2-*/ 下" ;; esac
  [[ "$OUT" != *..* ]] || die "--out 不能含 .."
  mkdir -p "$(dirname "$OUT")"
  render_runtime > "$WORK/config-status.sh"; chmod 700 "$WORK/config-status.sh"
  cp "$REG_SRC" "$WORK/config-registry.json"
  check_registry "$WORK/config-registry.json"
  rc=0; bash "$WORK/config-status.sh" --out="$OUT" --registry="$WORK/config-registry.json" || rc=$?
  log "产物：$OUT（退出码 $rc；0=正常，4=回扫命中、只写了 error 产物）"
  python3 -I - "$OUT" <<'PY'
import json, sys
s = json.load(open(sys.argv[1], encoding='utf-8'))
if s.get('error'):
    print('   error=' + s['error']); sys.exit(0)
print('   汇总：' + ' '.join('%s=%d' % kv for kv in sorted(s['summary'].items())) + '，耗时 %dms' % s['duration_ms'])
for m in s['modules']:
    print('   %-8s %-16s %s%s' % (m['status'], m['id'], m['title'], ('  ← ' + '；'.join(x['text'] for x in m['messages'])) if m['messages'] else ''))
PY
  exit "$rc"
fi

# ---------------------------------------------------------------- 安装
mkt_dry_init 33
log "1) 登记表 $REGISTRY（来源 $REG_SRC）"
check_registry "$REG_SRC" || die "登记表不合法，没有安装"
mkt_put "$REGISTRY" 644 root:root < "$REG_SRC"
log "2) 运行脚本 $RUNTIME"
render_runtime | mkt_put "$RUNTIME" 755 root:root
log "3) 触发目录 $TRIG_DIR（2770 root:$RUN_GROUP：网关只能在这里建空文件，root 只看在不在、看到就删）"
guard_path "$TRIG_DIR"
if (( MKT_DRY )); then
  [[ -d "$TRIG_DIR" ]] && log "[dry-run] $TRIG_DIR 已有（$(stat -c '%U:%G %a' "$TRIG_DIR")）" || log "[dry-run] 会新建 $TRIG_DIR"
else
  [[ -L "$TRIG_DIR" ]] && rm -f "$TRIG_DIR"
  install -d -o root -g "$RUN_GROUP" -m 2770 "$TRIG_DIR"
  find "$TRIG_DIR" -mindepth 1 -maxdepth 1 ! -name request -exec rm -rf -- {} + 2>/dev/null || true
fi
log "4) 定时任务 $CRON_FILE"
render_cron | mkt_put "$CRON_FILE" 644 root:root
mkt_run "确认 cron 在跑" ensure_cron_running
log "5) 跑一次"
if (( MKT_DRY )); then
  log "[dry-run] 会执行：$RUNTIME（产物 $STATUS_OUT，640 root:$RUN_GROUP）"
else
  rc=0; "$RUNTIME" >> "$JDY2_LOG/config-status.log" 2>&1 || rc=$?
  tail -1 "$JDY2_LOG/config-status.log" | sed 's/^/   /'
  [[ "$rc" == 0 ]] || die "生成失败（退出码 $rc；4 = 回扫命中密钥，看 $JDY2_LOG/config-status.log 里的键名）"
  [[ -f "$STATUS_OUT" ]] && log "   $(stat -c '%U:%G %a %s 字节' "$STATUS_OUT") $STATUS_OUT"
fi
log "完成。网关接口 GET /api/v1/ops/config/status 读这份产物（apply-overlay.sh backend 叠上 W4 的网关文件后可用）"
echo JDY2_33_DONE
