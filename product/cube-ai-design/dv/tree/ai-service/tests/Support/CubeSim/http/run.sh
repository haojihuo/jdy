#!/bin/bash
# 起假业务服务、真 ai-service、真网关，跑 walk.php。参数：ai-service 目录 网关 backend 目录。数据库账号从环境变量来。
# 三个服务只听 127.0.0.1，随本脚本一起退出。
set -uo pipefail
AI=$1; GW=$2; HERE=$AI/tests/Support/CubeSim/http; T=$(mktemp -d); P=${WALK_PORT:-29310}
for p in $P $((P+1)) $((P+2)) $((P+3)); do if (exec 3<>/dev/tcp/127.0.0.1/$p) 2>/dev/null; then echo "端口 $p 有人用"; exit 1; fi; done
rnd() { od -An -N24 -tx1 /dev/urandom | tr -d ' \n'; }
export WALK_AI_DIR=$AI CUBE_WORLD_FILE=$T/world.json WALK_UP=http://127.0.0.1:$P WALK_AI=http://127.0.0.1:$((P+1)) WALK_GW=http://127.0.0.1:$((P+2))
export AI_INTERNAL_TOKEN=$(rnd) GATEWAY_INTERNAL_TOKEN=$(rnd) INTERNAL_SERVICE_TOKEN=$(rnd) JDY2_AI_CUBE_BUILDER_ENABLED=true INTERNAL_GUARD_MODE=enforce INTERNAL_GUARD_SERVICE=ai-service AI_CUBE_RATE_PER_MINUTE=100000
export ATOMIC_MODE=remote ATOMIC_AI_URL=$WALK_AI AI_SELF_URL=$WALK_AI APP_ENV=local APP_DEBUG=false LOG_CHANNEL=single QUEUE_CONNECTION=sync SESSION_DRIVER=array CACHE_STORE=file TENANT_DB_ENABLED=false JDY2_GW_THROTTLE=off LOG_CENTER_ENABLED=false
for s in USERS COMPANY FORMS WORKFLOW PRINT DATAFACTORY RULES METADATA OSS ORDERS ORCHESTRATION; do export ATOMIC_${s}_URL=$WALK_UP; done
export PHP_CLI_SERVER_WORKERS=6 no_proxy=127.0.0.1
APP_KEY=base64:$(head -c 32 /dev/urandom | base64); export APP_KEY
pids=(); trap 'kill "${pids[@]}" 2>/dev/null; wait 2>/dev/null; rm -rf "${T:?}"' EXIT
(cd "$AI" && rm -rf "${AI:?}"/storage/framework/cache/data/* && exec env DB_CONNECTION=mysql php artisan migrate --force --no-interaction) > "$T/migrate.log" 2>&1 || { tail -5 "$T/migrate.log"; exit 1; }
php -S 127.0.0.1:$P "$HERE/upstream.php" > "$T/up.log" 2>&1 & pids+=($!)
(cd "$AI" && exec env DB_CONNECTION=mysql php -S 127.0.0.1:$((P+1)) -t public "$HERE/ai-router.php") > "$T/ai.log" 2>&1 & pids+=($!)
touch "$T/gw.sqlite"
(cd "$GW/public" && exec env DB_CONNECTION=sqlite DB_DATABASE="$T/gw.sqlite" php -S 127.0.0.1:$((P+2)) ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) > "$T/gw.log" 2>&1 & pids+=($!)
# 第二个网关：只把网关这边的开关关掉（ai-service 开着），看「任一边关掉就全关」（S11-4）
touch "$T/gw-off.sqlite"; export WALK_GW_OFF=http://127.0.0.1:$((P+3))
(cd "$GW/public" && exec env DB_CONNECTION=sqlite DB_DATABASE="$T/gw-off.sqlite" JDY2_AI_CUBE_BUILDER_ENABLED=false php -S 127.0.0.1:$((P+3)) ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) > "$T/gw-off.log" 2>&1 & pids+=($!)
for p in $P $((P+1)) $((P+2)) $((P+3)); do for _ in $(seq 50); do (exec 3<>/dev/tcp/127.0.0.1/$p) 2>/dev/null && break; sleep 0.2; done; done
php "${WALK_SCRIPT:-$HERE/walk.php}"; rc=$?
if [ $rc -ne 0 ]; then for d in "$AI" "$GW"; do echo "--- $d"; grep -h "ERROR\|WARNING" "$d"/storage/logs/*.log 2>/dev/null | tail -8 | cut -c1-500; done; fi
exit $rc
