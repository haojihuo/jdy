# 输出测试账号当前的 6 位二次验证码（密钥在 run/totp.json，权限 600，不打印）。用法：range.sh totp plat_mfa1
import json, sys, os, time, hmac, hashlib, struct, base64
k = json.load(open(f"/srv/jdy-work/{os.environ['R']}/run/totp.json")).get(sys.argv[1])
if not k: sys.exit('这个账号没有靶场二次验证密钥')
n = int(time.time() // 30); h = hmac.new(base64.b32decode(k.upper() + '=' * (-len(k) % 8)), struct.pack('>Q', n), hashlib.sha1).digest(); o = h[-1] & 15
print('%06d' % ((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000))
