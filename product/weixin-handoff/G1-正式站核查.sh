#!/usr/bin/env bash
# 只读核查：有几家企业已经在用公众号自动登录（契约 product/31）。
# 这次更新后，自动登录要管理员在向导里扫码测过才打开，所以下面这些企业会先退回手机号 + 密码登录，要提前通知。
# 只输出企业编号和数量；不读、不输出 AppID、密钥、openid、手机号、企业名称。全部查询在只读会话里跑，不写任何东西。
# 在数据库机上以能用 mysql 命令直连的账号运行；库名不同时用环境变量改。
set -euo pipefail
CDB="${COMPANY_DB:-jdy2_newcube_company}"; UDB="${USERS_DB:-jdy2_newcube_users}"; DAYS="${DAYS:-30}"
[[ "$CDB$UDB" =~ ^[A-Za-z0-9_]+$ && "$DAYS" =~ ^[0-9]+$ ]] || { echo "参数写法不对" >&2; exit 2; }
q() { mysql -N -B --init-command='SET SESSION TRANSACTION READ ONLY' -e "$1" </dev/null; }

# 配了 AppID 和密钥的企业（和程序同一口径：有 company_weixin_config 行就以它为准，没有才看 companies 的老字段）
rows=$(q "SELECT c.id, IFNULL(c.mysql_database,'') FROM \`$CDB\`.companies c LEFT JOIN \`$CDB\`.company_weixin_config w ON w.company_id=c.id
  WHERE c.status='active' AND IFNULL(TRIM(IF(w.id IS NULL, c.wechat_appid, w.appid)),'')<>'' AND IFNULL(TRIM(IF(w.id IS NULL, c.wechat_appsecret, w.appsecret)),'')<>'' ORDER BY c.id")

configured=(); bound=(); recent=(); unknown=()
while IFS=$'\t' read -r id db; do
  [[ "$id" =~ ^[0-9]+$ ]] || continue
  configured+=("$id")
  # 有成员绑过微信 = 有人走通过自动登录
  if [[ "$db" =~ ^[A-Za-z0-9_]+$ ]] && n=$(q "SELECT COUNT(*) FROM \`$db\`.weixin_member_bind" 2>/dev/null); then
    (( n > 0 )) && bound+=("$id")
  else
    unknown+=("$id")
  fi
  n=$(q "SELECT COUNT(*) FROM \`$UDB\`.personal_access_tokens WHERE name='auth:wechat_oa' AND company_id=$id AND created_at > NOW() - INTERVAL $DAYS DAY")
  (( n > 0 )) && recent+=("$id")
done <<< "$rows"

show() { printf '%s：%s 家  编号：%s\n' "$1" "$2" "${3:-无}"; }
show "配好公众号的企业" "${#configured[@]}" "${configured[*]:-}"
show "其中有员工绑过微信（更新后会先退回手机号登录，要通知）" "${#bound[@]}" "${bound[*]:-}"
show "其中最近 $DAYS 天有人用公众号自动登录（优先通知）" "${#recent[@]}" "${recent[*]:-}"
show "查不到绑定表、需要人工看一眼的" "${#unknown[@]}" "${unknown[*]:-}"
