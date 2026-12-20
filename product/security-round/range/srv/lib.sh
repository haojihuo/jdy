# 靶场公共变量（服务器端）。R=靶场名（也是 jdy-safe-run 的包名）；端口 = 基数 + 原端口的偏移
set -uo pipefail
R=${R:?缺靶场名}; [[ "$R" =~ ^RG[0-9]{0,2}$ ]] || { echo "靶场名只能是 RG、RG2 …"; exit 2; }
D=/srv/jdy-work/$R; A=$D/app; RUN=$D/run; LOGS=$RUN/logs; DBP=wrap_${R}_
case "$R" in RG) BASE=26000 ;; *) BASE=$((26000 + ${R#RG} * 1000)) ;; esac      # RG2 → 28000、RG3 → 29000
[[ "$R" != RG1 ]] || { echo "没有 RG1（端口会撞 27017），第二份用 RG2"; exit 2; }
P() { local p=$1; case $p in 8081|8082) echo $((BASE+p-8000)) ;; 5174) echo $((BASE+174)) ;; 27017) echo $((BASE+17)) ;; 5432) echo $((BASE+32)) ;; *) echo $((BASE+p-9000)) ;; esac; }
NC=newcube/services
# 名字 原端口 目录 库名后缀
SVCS=(
 "gateway 8081 newcube/backend newcube" "users 9206 $NC/users-service newcube_users" "company 9207 $NC/company-service newcube_company"
 "forms 9202 $NC/forms-service newcube_forms" "workflow 9203 $NC/workflow-service newcube_workflow" "rules 9204 $NC/rules-service newcube_rules"
 "print 9212 $NC/print-service newcube_print" "datafactory 9210 $NC/datafactory-service newcube_data_factory" "oss 9209 $NC/oss-service newcube_oss"
 "ai 9213 ai-service newcube_ai" "weboffice 9214 weboffice-service weboffice" "survey 9215 survey-service survey" "bridge 9216 bridge-service bridge"
 "ops 9222 ops-service ops" "docgen 9223 docgen-service docgen" "page 9224 page-service page" "billing 9225 billing-service billing"
 "market 9226 market-service market" "installer 9227 installer-service installer" "partner 9229 partner-service partner" "log 9231 log-service log"
 "custops 9232 custops-service custops" "site 9233 site-service site"
 "metadata 9201 $NC/metadata-service newcube_metadata" "orchestration 9205 $NC/orchestration-service newcube_orchestration"
)
each() { local l; for l in "${SVCS[@]}"; do set -- $l; "$CB" "$1" "$2" "$3" "$4"; done; }
