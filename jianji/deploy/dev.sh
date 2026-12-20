#!/usr/bin/env bash
# 服务器端开发命令：在 node 容器里安装依赖、类型检查、跑单元测试、构建
# 用法：bash deploy/dev.sh install|test|typecheck|build|check
set -uo pipefail
cd /opt/zhenyin/src
run() { docker run --rm -v /opt/zhenyin/src:/app -w /app node:22-bookworm-slim bash -c "$1"; }
case "${1:-check}" in
  install)   run 'npm install --no-audit --no-fund --loglevel=error --no-update-notifier' ;;
  test)      run 'npx vitest run' ;;
  typecheck) run 'for p in packages/engine apps/server apps/web; do [ -f $p/tsconfig.json ] && { echo "== tsc $p"; npx tsc -p $p || exit 1; }; done; echo TYPECHECK_OK' ;;
  build)     run 'npm run build' ;;
  check)     run 'for p in packages/engine apps/server apps/web; do [ -f $p/tsconfig.json ] && { echo "== tsc $p"; npx tsc -p $p || exit 1; }; done; echo TYPECHECK_OK; npx vitest run' ;;
  *) echo "unknown: $1"; exit 2 ;;
esac
