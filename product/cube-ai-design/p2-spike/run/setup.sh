#!/bin/bash
# 在 jdy-safe-run P2 里执行，当前目录 /srv/jdy-work/P2。
# 前提（root 只做放文件）：fe/ 上游源码（不含 .env*），ov/ overlay，node_modules 用 cp -a 真拷贝
set -euo pipefail
W=/srv/jdy-work/P2
[[ "$PWD" == "$W" ]] || exit 1
cp -r ov/vueweb/. fe/
node ov/patch-upstream.mjs --vueweb "$W/fe" | tail -3
# 自己写的试验配置，不含任何密钥，不复制线上 .env
cat > fe/.env.production <<'E'
VITE_BASE_URL=/
VITE_APP_TITLE=P2
VITE_APP_DESC=P2
VITE_ICON_PREFIX=icon
VITE_ICON_LOCAL_PREFIX=icon-local
VITE_AUTH_ROUTE_MODE=static
VITE_ROUTE_HOME=home
VITE_ROUTER_HISTORY_MODE=history
VITE_SERVICE_SUCCESS_CODE=0000
VITE_SERVICE_LOGOUT_CODES=8888,8889
VITE_SERVICE_MODAL_LOGOUT_CODES=7777,7778
VITE_SERVICE_EXPIRED_TOKEN_CODES=9999
VITE_SOURCE_MAP=N
VITE_STORAGE_PREFIX=SOY_
VITE_AUTOMATICALLY_DETECT_UPDATE=N
VITE_FORMS_COMPANY_ID=1
VITE_DF_API_PREFIX=/api/v1/data-factory
VITE_DF_APP_ID=1
VITE_API_BASE_URL=http://127.0.0.1:19527
VITE_AI_API_BASE_URL=http://127.0.0.1:19527
VITE_CRONTAB_API_BASE_URL=http://127.0.0.1:19527/crontab
VITE_QRSTUDIO_IFRAME_URL=http://127.0.0.1:19527/qr
VITE_QRSTUDIO_API_BASE_URL=http://127.0.0.1:19527/qr
VITE_MQTT_ENABLED=false
VITE_BUILD_OUT_DIR=dist
E
cp fe/src/main.ts main.orig.ts
bash spike/run/build.sh
