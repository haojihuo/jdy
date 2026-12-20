#!/usr/bin/env bash
# 帧印 · 平台租户与 API Key 初始化（root，在渲染机上执行；可重复执行）
#
#   bash deploy/init-platform-tenant.sh --name 津点云 [--concurrency 1 --queue 2000 --rate 600] [--out 文件] [--dry-run]
#
# - 完整的 API Key 和 Webhook 秘钥只写进 --out 文件（默认 $ZY_HOME/secrets/platform-tenant.json，目录 700、文件 600），
#   终端只打印租户 ID 和 Key 前缀（zy_live_xxxx），不打印完整 Key / 秘钥。
# - 文件已存在：不再创建，只打印前缀（重复执行安全）。要换 Key：cli create-key --tenant <ID> 后手工替换，再 revoke-key 旧前缀。
# - 把文件里的值交给 jdy2 主服务器（jdy2.conf 的 JDY2_PROMO_ZHENYIN_API_KEY / JDY2_PROMO_ZHENYIN_WEBHOOK_SECRET）：
#   用 scp 直接拷文件或在两台机器上各自读取，不要贴到聊天或工单里。
set -euo pipefail

ZY_HOME="${ZY_HOME:-/opt/zhenyin}"
SRC="$ZY_HOME/src"
NAME=""; CONC=1; QUEUE=2000; RATE=600; OUT=""; DRY=0
while [ $# -gt 0 ]; do
  case "$1" in
    --name) NAME="${2:-}"; shift 2 ;;
    --concurrency) CONC="${2:-}"; shift 2 ;;
    --queue) QUEUE="${2:-}"; shift 2 ;;
    --rate) RATE="${2:-}"; shift 2 ;;
    --out) OUT="${2:-}"; shift 2 ;;
    --dry-run) DRY=1; shift ;;
    -h|--help) sed -n '2,12p' "$0"; exit 0 ;;
    *) echo "未知参数：$1" >&2; exit 2 ;;
  esac
done
OUT="${OUT:-$ZY_HOME/secrets/platform-tenant.json}"
[ -n "$NAME" ] || { echo "缺少 --name" >&2; exit 2; }
for n in "$CONC" "$QUEUE" "$RATE"; do echo "$n" | grep -Eq '^[0-9]{1,6}$' || { echo "数值参数不对：$n" >&2; exit 2; }; done

prefix_of() { sed -n 's/.*"api_key_prefix":"\([^"]*\)".*/\1/p' "$1"; }
tenant_of() { sed -n 's/.*"tenant_id":"\([^"]*\)".*/\1/p' "$1"; }

if [ -f "$OUT" ]; then
  echo "==> 已初始化过：$OUT"
  echo "    tenant_id=$(tenant_of "$OUT")  api_key_prefix=$(prefix_of "$OUT")"
  perm="$(stat -c %a "$OUT" 2>/dev/null || stat -f %Lp "$OUT")"
  [ "$perm" = 600 ] || { echo "!!  文件权限是 $perm，改成 600"; [ "$DRY" = 1 ] || chmod 600 "$OUT"; }
  exit 0
fi

CMD="docker compose exec -T app node dist/main.cjs cli init-platform --name \"$NAME\" --concurrency $CONC --queue $QUEUE --rate $RATE"
if [ "$DRY" = 1 ]; then
  echo "[dry-run] mkdir -m 700 $(dirname "$OUT")"
  echo "[dry-run] (cd $SRC && umask 077 && $CMD) > $OUT.tmp   # 完整 Key 只进文件"
  echo "[dry-run] 校验 JSON → mv $OUT.tmp $OUT → chmod 600"
  echo "[dry-run] 终端只打印 tenant_id 和 api_key_prefix"
  echo "DRY_RUN_OK"
  exit 0
fi

[ -f "$SRC/docker-compose.yml" ] || { echo "找不到 $SRC/docker-compose.yml" >&2; exit 1; }
mkdir -p "$(dirname "$OUT")"; chmod 700 "$(dirname "$OUT")"
TMP="$OUT.tmp"
trap 'rm -f "$TMP"' EXIT
( umask 077; cd "$SRC" && eval "$CMD" ) > "$TMP"
grep -q '"api_key":"zy_live_' "$TMP" && grep -q '"webhook_secret":"whsec_' "$TMP" || { echo "初始化输出不对（未写入文件，见 docker compose logs app）" >&2; exit 1; }
chmod 600 "$TMP"; mv "$TMP" "$OUT"; trap - EXIT
echo "==> 平台租户已创建，完整 Key 与 Webhook 秘钥已写入 $OUT（600）"
echo "    tenant_id=$(tenant_of "$OUT")  api_key_prefix=$(prefix_of "$OUT")"
