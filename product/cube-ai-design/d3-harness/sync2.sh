#!/bin/bash
# 只更新动作代码和测试脚本，不重打补丁（engine/ 以外改了要用 sync.sh + setup.sh）
cd /Users/apple/Desktop/claude-project/low-code || exit 1
H=root@64.83.33.218:/srv/jdy-work/D3
rsync -a --delete overlay/vueweb/src/jdy2/cube-ai/ "$H/fe/src/jdy2/cube-ai/"
rsync -a --delete product/cube-ai-design/d3-harness/ "$H/t/"
