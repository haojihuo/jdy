# 【只读】在 6、7、9 号机上跑。口令只输出加盐后的前 8 位指纹（盐每次随机，只能用来比是否相同），其余只输出开关值。需要变量 SALT
set -uo pipefail
B=/opt/jdy2; N=$B/newcube; host=$(hostname -I | awk '{print $1}')
v() { sed -n "s/^$2=//p" "$1/.env" 2>/dev/null | tail -1 | tr -d "\"'\r"; }
fp() { local x; x=$(v "$1" "$2"); [[ -z "$x" ]] && echo 空 || printf '%s%s' "$SALT" "$x" | sha256sum | cut -c1-8; }
echo "## $host 内部口令指纹（同一个键在所有机器、所有服务上应该都一样，且不为空）"
for s in $N/backend $N/services/*-service $B/*-service $B/bridge*; do
  [[ -f "$s/.env" ]] || continue
  grep -qE '^(INTERNAL_SERVICE_TOKEN|OSS_RAW_TOKEN|JDY2_OSS_LINK_KEY)=' "$s/.env" || continue
  printf '  %-24s INTERNAL_SERVICE_TOKEN=%-9s OSS_RAW_TOKEN=%-9s JDY2_OSS_LINK_KEY=%s\n' "${s##*/}" "$(fp "$s" INTERNAL_SERVICE_TOKEN)" "$(fp "$s" OSS_RAW_TOKEN)" "$(fp "$s" JDY2_OSS_LINK_KEY)"
done
echo "## $host 开关（空 = 没配，用代码默认值）"
for k in JDY2_SMS_LOGIN JDY2_SMS_RESET_PASSWORD INTERNAL_TOKEN_ENFORCE LEGACY_SMS_FLOWS WEAK_PASSWORD_GUARD; do echo "  users $k=$(v $N/services/users-service $k)"; done
for k in INTERNAL_TOKEN_ENFORCE JDY2_OPS_RBAC_ENFORCE JDY2_GW_FILE_ACCESS JDY2_GW_FILE_REFS JDY2_GW_PATH_HYGIENE; do echo "  网关 $k=$(v $N/backend $k)"; done
for k in INTERNAL_TOKEN_ENFORCE OSS_LINK_MODE; do echo "  oss $k=$(v $N/services/oss-service $k)"; done
echo "  网关信任的代理条数=$(v $N/backend JDY2_GW_TRUSTED_PROXIES | tr ',' '\n' | grep -c .)"
echo "## $host 员工账号对照表（双人审核按员工判断要用；没有就退回按账号比）"
for f in $B/run/ops/staff-map.json; do
  [[ -s "$f" ]] && php -r '$j=json_decode(file_get_contents($argv[1]),true); $m=is_array($j)?($j["map"]??$j["users"]??$j):[]; echo "  有，",count((array)$m)," 条，更新于 ",date("m-d H:i",filemtime($argv[1])),"\n";' "$f" || echo "  没有或为空"
done
