#!/usr/bin/env bash
# 在服务器上制作《低代码》60 秒概念片
# 用法：bash film/render.sh [frames 0,300,...]   传帧号时只导出样张 PNG
set -euo pipefail
cd /opt/zhenyin/src
mkdir -p film/out
RUN=(docker run --rm --user 0 --network host -v /opt/zhenyin/src:/repo -v /opt/zhenyin/demo-tenant.json:/opt/zhenyin/demo-tenant.json:ro -w /repo --entrypoint node zhenyin:latest node_modules/tsx/dist/cli.mjs)
if [ "${1:-}" != "" ]; then
  docker run --rm --user 0 -e ONLY_FRAMES="$1" -v /opt/zhenyin/src:/repo -w /repo --entrypoint node zhenyin:latest node_modules/tsx/dist/cli.mjs film/bg.ts
  exit 0
fi
echo "==> 配乐"
"${RUN[@]}" film/audio.ts
echo "==> 背景画面（1920x1080 · 30fps · 1800 帧）"
"${RUN[@]}" film/bg.ts
echo "==> 帧印出片"
"${RUN[@]}" film/make.ts
