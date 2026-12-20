# 只读（XL 上线前第 1 步）：网关、forms、datafactory 的 INTERNAL_SERVICE_TOKEN 非空且相同（只比指纹）；forms 的 CRONTAB_API_BASE_URL、网关的 ATOMIC_CRONTAB_URL 是本机或内网地址。不打印值
source "$(dirname "$0")/common.sh"; N=$J/newcube; bad=0
val() { grep -E "^$2=" "$1" 2>/dev/null | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' || true; }
fp=(); for f in backend services/forms-service services/datafactory-service; do v=$(val "$N/$f/.env" INTERNAL_SERVICE_TOKEN); [[ -n $v ]] || { echo "  $ME $f 没有 INTERNAL_SERVICE_TOKEN"; bad=1; }; fp+=("$(printf %s "$v" | md5sum | cut -c1-8)"); done
[[ $(printf '%s\n' "${fp[@]}" | sort -u | wc -l) == 1 ]] || { echo "  $ME 三个服务的内部口令不一样（指纹 ${fp[*]}）"; bad=1; }
for x in "services/forms-service CRONTAB_API_BASE_URL" "backend ATOMIC_CRONTAB_URL"; do set -- $x; u=$(val "$N/$1/.env" $2); h=$(sed -E 's#^[a-z]+://([^/:]+).*#\1#' <<< "$u")
  [[ $h =~ ^(127\.|10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.|localhost$) ]] || { echo "  $ME $1 的 $2 不是本机或内网地址（${h:+域名或公网}${h:-没配}）"; bad=1; }; done
(( bad )) || echo "$ME 内部口令三个服务一致（指纹 ${fp[0]}），消息中心地址走内网"; exit $bad
