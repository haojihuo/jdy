#!/usr/bin/env bash
# root 跑：把「开发服现版」放进 ws/（只读 /opt/jdy2，不带 .env、依赖、运行数据、密钥文件），再叠 AI 鼠标精简集（range 旁边的 tree/）。
# 上游 newcube / vueweb 取开发服那两棵树的 git HEAD（git archive，不带本地改动），之后由 prep.sh 照 apply-overlay 的做法叠 overlay、打补丁。
set -euo pipefail; D=/srv/jdy-work/DV; W=$D/ws; L=/opt/jdy2; T=$D/tree
[[ -d $T/ai-service && -d $T/overlay ]] || { echo "没有精简集 $T"; exit 1; }
mkdir -p "$W/up"
EX=(--exclude .env --exclude '.env.*' --exclude vendor --exclude node_modules --exclude .git --exclude '/storage' --exclude 'bootstrap/cache/*.php' --exclude '*.pem' --exclude '*.key' --exclude '*.mp4' --exclude dist --exclude 'dist.*')
for x in ai billing bridge custops docgen installer log market ops page partner site survey weboffice; do rsync -a --delete "${EX[@]}" $L/$x-service/ $W/$x-service/; done
rsync -a --delete "${EX[@]}" --exclude '/film' $L/jianji/ $W/jianji/
rsync -a --delete "${EX[@]}" $L/packages/ $W/packages/
rsync -a --delete "${EX[@]}" $L/overlay/ $W/overlay/
rsync -a --delete "${EX[@]}" --exclude 'hs-*' --exclude '*hardsys*' $L/bin/ $W/server/
for x in newcube vueweb; do rm -rf "${W:?}/up/$x"; mkdir -p "$W/up/$x"; git -c safe.directory='*' -C $L/$x archive HEAD | tar xf - -C "$W/up/$x"; done
rm -f "$W"/up/vueweb/.env.local
rsync -a $T/ai-service/ $W/ai-service/; rsync -a $T/overlay/ $W/overlay/
chown -RPh nobody:nogroup "$D"; echo "ws 就绪：开发服现版 + 精简集 $(find $T -type f | wc -l) 个文件"
