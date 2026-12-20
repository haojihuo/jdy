#!/bin/bash
# 本机：把最新工作区代码放进 /srv/jdy-work/D3（不含任何 .env、newcube、node_modules）
cd /Users/apple/Desktop/claude-project/low-code || exit 1
H=root@64.83.33.218:/srv/jdy-work/D3
rsync -a --delete --exclude node_modules --exclude '.env*' --exclude dist upstream/vueweb/ "$H/up/"
rsync -a --delete --exclude newcube --exclude '.env*' overlay/ "$H/ov/"
rsync -a --delete product/cube-ai-design/d3-harness/ "$H/t/"
rsync -a product/cube-ai-design/sample-run.json "$H/"
