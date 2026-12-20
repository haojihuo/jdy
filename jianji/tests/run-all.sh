#!/usr/bin/env bash
# 全量测试：单元 → 接口 → 功能 → 并发 → 故障恢复 → 安全 → UI → 预览一致性
set -uo pipefail
cd /opt/zhenyin/src
rm -rf test-results && mkdir -p test-results
{
  echo "##### unit"
  bash deploy/dev.sh check 2>&1 | grep -vE 'npm notice|CJS build'
  bash tests/run.sh api functional features concurrency recovery security ui compare
} > test-results/run-all.log 2>&1
echo "RUN_ALL_DONE $(date '+%F %T')" >> test-results/run-all.log
