#!/usr/bin/env python3
"""公网入口清掉外面带进来的内部请求头。

平台里各服务凭 X-Company-Id、X-User-Id 这类头认人，凭内部口令头认服务。这些头只该由网关和内部服务写；
外面的请求自己带了，到公网入口就清掉。nginx 的 proxy_set_header 只要某个 location 自己写过，就不再继承上一层的，
所以每个转发的地方都要 include 一次，这个脚本负责补齐，跑几遍结果都一样。

  44-strip-headers.py [--dir /etc/nginx/conf.d] --check   少了就列出来，退出码 1
  44-strip-headers.py [--dir ...] --write                 补齐并写两个清单文件（不重载 nginx）

04 / 10 / 13 / 30 / 35 / 40 会重写 nginx 文件，它们在重载之前自动跑 --write（strip-hook.sh）；别的办法改了入口文件，要自己再跑一遍。
"""
import os, re, sys

# 内部口令：任何公网入口都不该收到
TOKENS = """X-Gateway-Internal-Token X-Internal-Service-Token X-Internal-Token X-Ai-Internal-Token X-Billing-Internal-Token
X-Billing-Gateway-Token X-Billing-Cost-Token X-Cost-Event-Token X-Market-Internal-Token X-Market-Gateway-Token
X-Partner-Internal-Token X-Partner-Gateway-Token X-Page-Gateway-Token X-Site-Gateway-Token X-Site-Internal-Token
X-Docgen-Internal-Token X-Docgen-Gateway-Token X-Installer-Internal-Token X-Installer-Undo-Token X-Customer-Stats-Token
X-Custops-Ops-Token X-Custops-Gateway-Token X-Ops-Internal-Token X-Ops-Gateway-Token X-Log-Internal-Token X-Log-Gateway-Token
X-Oss-Raw-Token X-HS-Bridge-Token X-Service-Name""".split()
# 网关算好以后告诉下游的结论（是不是管理员、能看哪些数据、是不是代操作……）
MARKS = """X-Company-Role X-Platform-Admin X-Platform-Company X-User-Is-Admin X-User-Is-Super-Admin X-User-Id X-User-Name X-Real-User-Id
X-Delegate-Id X-Delegate-Mode X-Delegate-Payer-Company-Id X-Operator-Id X-Operator-Name X-Operator-Email
X-Form-Is-Super-Admin X-Form-Access-Enforce X-Form-Created-By-In X-Form-Can-Read X-Form-Can-Mutate X-Form-Can-Create X-Form-Data-Scope
X-Ops-Staff-Id X-Ops-Verified X-Ops-Scope X-Ops-2fa-User X-Ops-2fa-At X-Log-Scope X-HS-On-Behalf
X-Jdy2-Io-Admin X-Jdy2-Designable X-Jdy2-Design-Scope X-Jdy2-Submit-Source X-Jdy2-Flow-Check X-Jdy2-Client-Ip X-Jdy2-Device X-Jdy2-Delegation-Mirror
X-Site-Delegate-Ts X-Site-Delegate-Sig X-Site-Delegate-Role X-Site-Delegate-Partner-Company X-Site-Delegate-Grant""".split()
# 企业号：二维码服务（9218）的页面自己带，它拿来和登录企业比对，不一致就拒绝，那里要留着
IDENTITY = ["X-Company-Id"]

INC = "/etc/nginx/conf.d/"
FILES = {
    "jdy2-strip-tokens.inc": ("内部口令、用户号和网关算出的结论", TOKENS + MARKS),
    "jdy2-strip-company.inc": ("企业号（二维码 /qr/ 不用这个）", IDENTITY),
}
HASH = "# 由 44-strip-headers.py 生成，别手改。清的头多，把 nginx 存头名的表放大，免得启动时报警\nproxy_headers_hash_max_size 2048;\nproxy_headers_hash_bucket_size 128;\n"
# 会从 80 / 443 进来的站点文件；内部端口（8081、92xx）各自的文件不动，内部服务之间要靠这些头
ENTRY = ["jdy2-domain.conf", "jdy2-front.conf", "jdy2-hs-front.inc", "jdy2-page-front.inc", "jdy2-promo-front.inc",
         "jdy2-site-front.inc", "jdy2-zhenyin-front.inc", "jdy2-market-front.inc", "jdy2-mobile-front.inc",
         "jdy2-site-host.conf"]   # 官网二级域名入口，40 号脚本配了泛域名才有
NO_HEADERS = ":9220"   # 消息推送 MQTT，不看这些头
KEEP_IDENTITY = ":9218"


def rendered(name):
    why, heads = FILES[name]
    return "# 由 44-strip-headers.py 生成，别手改。公网入口清掉外面带进来的：%s\n" % why + "".join('proxy_set_header %s "";\n' % h for h in heads)


def patch(text):
    out, prev_inc = [], re.compile(r"^\s*include /etc/nginx/conf\.d/jdy2-strip-(tokens|identity|company)\.inc;\s*$")
    for line in text.splitlines(keepends=True):
        if prev_inc.match(line):
            continue   # 先去掉旧的再补，跑几遍都一样
        out.append(line)
        m = re.match(r"^(\s*)proxy_pass\s+(\S+);", line)
        if m and NO_HEADERS not in m.group(2):
            out.append("%sinclude %sjdy2-strip-tokens.inc;\n" % (m.group(1), INC))
            if KEEP_IDENTITY not in m.group(2):
                out.append("%sinclude %sjdy2-strip-company.inc;\n" % (m.group(1), INC))
    return "".join(out)


def main():
    a = sys.argv[1:]
    d = a[a.index("--dir") + 1] if "--dir" in a else INC
    want = {n: rendered(n) for n in FILES}
    want["jdy2-00-strip.conf"] = HASH
    for n in ENTRY:
        p = os.path.join(d, n)
        if os.path.exists(p):
            with open(p, encoding="utf-8") as f:
                text = f.read()
            # 写成别的样子（同一行还有别的指令）就认不出来，宁可停下
            seen = len(re.findall(r"^[^#\n]*\bproxy_pass\s", text, re.M))
            known = len(re.findall(r"^\s*proxy_pass\s+\S+;", text, re.M))
            if seen != known:
                sys.exit("%s 里有 %d 处转发的写法认不出来，没动任何文件" % (n, seen - known))
            want[n] = patch(text)
    bad = []
    for n, t in want.items():
        p = os.path.join(d, n)
        now = open(p, encoding="utf-8").read() if os.path.exists(p) else None
        if now != t:
            bad.append(n)
    if "--write" in a:
        for n in bad:
            p = os.path.join(d, n)
            with open(p + ".new", "w", encoding="utf-8") as f:
                f.write(want[n])
            os.chmod(p + ".new", 0o644)
            os.replace(p + ".new", p)
        print("改了：" + ("、".join(bad) or "没有要改的"))
    elif "--check" in a:
        print("没补齐：" + "、".join(bad) if bad else "公网入口都补齐了")
        sys.exit(1 if bad else 0)
    else:
        sys.exit(__doc__)


main()
