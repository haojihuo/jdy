#!/bin/bash
# 在 Mac 上跑：把 overlay 和自测文件放到开发服务器的隔离目录
set -euo pipefail
cd "$(dirname "$0")/../../.."
H=root@64.83.33.218; D=/srv/jdy-work/D4
rsync -a --delete --exclude node_modules --exclude '.env*' overlay/ $H:$D/ov/
rsync -a --delete product/cube-ai-design/d4-harness/ $H:$D/h/
rsync -a product/cube-ai-design/d3-harness/mock.py $H:$D/h/d3-mock.py
rsync -a product/cube-ai-design/sample-run.json $H:$D/
# 干净的上游源码：有的补丁不能重复打，每次都从头来
rsync -a --delete upstream/vueweb/src/ $H:$D/up-src/
