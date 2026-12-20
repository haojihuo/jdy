# 【只读】在本机跑：发几个不登录的 GET，看 CDN 有没有改写路径、/storage/ 的缓存认不认问号参数。
# 用法：bash 5-CDN.sh <域名> [一个公开图片的 /storage/ 路径]；第二步要配合入口机的访问日志（由 核查.sh 完成）
set -uo pipefail
D=$1; M=${MARK:?}
for p in "/api/$M/plain" "/api/$M/a/./b" "/api/$M/a//b" "/api/$M/%61b" "/api/$M/a%2Fb" "/api/$M/a;x=1"; do
  echo "  送出 $p → $(curl -s -o /dev/null --path-as-is -m 15 -w '%{http_code}' "https://$D$p")"
done
[[ -n "${2:-}" ]] && for q in a=1 a=1 a=2; do
  echo "  缓存 ?$q → $(curl -s -o /dev/null -D - -m 15 "https://$D$2?r18=$M$q" | tr -d '\r' | grep -iE '^(HTTP|x-cache|age|cache-control|cf-cache|x-.*cache)' | tr '\n' ' ')"
done
true
