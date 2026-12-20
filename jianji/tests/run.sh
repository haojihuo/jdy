#!/usr/bin/env bash
# 测试编排（在服务器上执行）：准备租户、放行回调端口、在带 ffmpeg 的镜像里跑测试套件
# 用法：bash tests/run.sh api functional concurrency security
set -uo pipefail
cd /opt/zhenyin/src
T=/opt/zhenyin/test-tenants.json
mk() { docker compose exec -T app node dist/main.cjs cli create-tenant "$@" 2>/dev/null | tail -1; }
if [ ! -s $T ]; then
  a=$(mk --name 测试租户A --concurrency 2 --rate 1000)
  b=$(mk --name 测试租户B --concurrency 2 --rate 1000)
  load=$(mk --name 压测租户 --concurrency 1 --rate 100000 --queue 5000)
  small=$(mk --name 小配额租户 --concurrency 1 --rate 30 --queue 3)
  echo "{\"a\":$a,\"b\":$b,\"load\":$load,\"small\":$small}" > $T
  chmod 600 $T
fi
# 回调接收端口只对 Docker 网段开放（Worker 容器经宿主机公网 IP 回调）
ufw allow from 172.16.0.0/12 to any port 5175 proto tcp >/dev/null 2>&1 || true
mkdir -p test-results
status=0
for suite in "$@"; do
  if [ "$suite" = "recovery" ]; then bash tests/recovery.sh || status=1; continue; fi
  if [ "$suite" = "ui" ]; then
    docker run --rm --network host --ipc=host \
      -v /opt/zhenyin/src:/repo -v /opt/zhenyin/fixtures:/opt/zhenyin/fixtures -w /repo/tests/ui \
      -e TENANTS="$(cat $T)" mcr.microsoft.com/playwright:v1.48.2-noble \
      bash -c 'npm install --no-audit --no-fund --loglevel=error >/dev/null && npx playwright test' || status=1
    continue
  fi
  REVOKED_KEY=""
  if [ "$suite" = "security" ]; then
    # 新建一个 Key，先用一次（进入缓存），再吊销，交给测试验证失效
    tid=$(jq -r .a.tenant_id $T)
    REVOKED_KEY=$(docker compose exec -T app node dist/main.cjs cli create-key --tenant "$tid" | tail -1 | jq -r .api_key)
    curl -s -o /dev/null -H "Authorization: Bearer $REVOKED_KEY" http://127.0.0.1:5174/v1/templates
    docker compose exec -T app node dist/main.cjs cli revoke-key --prefix "${REVOKED_KEY:0:12}" >/dev/null
  fi
  docker run --rm --network host --user 0 \
    -v /opt/zhenyin/src:/repo -v /opt/zhenyin/fixtures:/opt/zhenyin/fixtures -w /repo \
    -e TENANTS="$(cat $T)" -e OUT=/repo/test-results -e REVOKED_KEY="$REVOKED_KEY" \
    --entrypoint node zhenyin:latest node_modules/tsx/dist/cli.mjs tests/$suite.test.ts || status=1
done
ufw delete allow from 172.16.0.0/12 to any port 5175 proto tcp >/dev/null 2>&1 || true
exit $status
