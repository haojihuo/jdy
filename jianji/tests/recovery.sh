#!/usr/bin/env bash
# 故障恢复测试：渲染进行中强杀 Worker 容器，验证任务被自动重新排队并最终成功，且不重复出片
set -uo pipefail
cd /opt/zhenyin/src
T=/opt/zhenyin/test-tenants.json
KEY=$(jq -r .load.api_key $T)
B=http://127.0.0.1:5174
H=(-H "Authorization: Bearer $KEY" -H "Content-Type: application/json")
out=test-results/recovery.json
fail() { echo "  ✗ $1"; jq -n --arg e "$1" '{suite:"recovery",passed:0,total:1,results:[{name:"Worker 崩溃后任务自动恢复",ok:false,error:$e}]}' > $out; exit 1; }

echo "===== recovery ====="
vid=$(curl -s "${H[@]:0:2}" -F file=@/opt/zhenyin/fixtures/h1080.mp4 $B/v1/assets | jq -r .id)
tpl=$(curl -s "${H[@]}" -d '{"name":"恢复测试"}' $B/v1/templates)
tid=$(echo "$tpl" | jq -r .id); link=$(echo "$tpl" | jq -r .editor_url)
path=$(echo "$link" | sed -E 's#https?://[^/]+##')
cookie=$(curl -s -o /dev/null -D - "$B$path" | grep -i set-cookie | sed -E 's/.*(zy_ed=[^;]+).*/\1/')
rev=$(curl -s -H "Cookie: $cookie" $B/api/editor/$tid | jq .template.rev)
doc='{"schema_version":1,"canvas":{"aspect":"16:9","aspect_policy":"reject","ref_duration":30},"variables":[{"key":"title","label":"标题","type":"text","required":true,"max_len":20}],"layers":[{"id":"t","name":"t","type":"text","text":"{{title}}","x":0.5,"y":0.5,"w":0.8,"opacity":1,"rotation":0,"time":{"in":0,"out":30,"anchor":"start"},"enter":{"type":"fade","dur":0.5},"exit":{"type":"none","dur":0},"font":{"family":"Noto Sans SC","weight":700,"size":0.08,"color":"#ffffff","align":"center","line_height":1.25},"stroke":{"enabled":true,"color":"#000000","width":0.06},"shadow":{"enabled":false,"color":"#00000099"},"bg":{"enabled":false,"color":"#000000aa","padding":0.3,"radius":0.2},"overflow":"shrink","min_scale":0.6,"max_lines":2}]}'
rev=$(curl -s -X PUT -H "Cookie: $cookie" -H "x-zhenyin-editor: 1" -H "Content-Type: application/json" -d "{\"doc\":$doc,\"rev\":$rev}" $B/api/editor/$tid/draft | jq .rev)
curl -s -X POST -H "Cookie: $cookie" -H "x-zhenyin-editor: 1" -H "Content-Type: application/json" -d "{\"rev\":$rev}" $B/api/editor/$tid/publish >/dev/null
rid=$(curl -s "${H[@]}" -d "{\"template_id\":\"$tid\",\"source\":{\"asset_id\":\"$vid\"},\"variables\":{\"title\":\"恢复-$(date +%s)\"}}" $B/v1/renders | jq -r .id)
[ "$rid" != "null" ] || fail "提交失败"
for i in $(seq 1 60); do
  st=$(curl -s "${H[@]:0:2}" $B/v1/renders/$rid | jq -r '.status + " " + (.progress|tostring)')
  case "$st" in running*) p=${st#running }; awk "BEGIN{exit !($p>0.1)}" && break;; esac
  sleep 0.5
done
echo "  渲染中强杀 Worker：$st"
t0=$(date +%s)
docker compose kill -s SIGKILL worker >/dev/null 2>&1
docker compose up -d worker >/dev/null 2>&1
for i in $(seq 1 120); do
  j=$(curl -s "${H[@]:0:2}" $B/v1/renders/$rid)
  s=$(echo "$j" | jq -r .status)
  [ "$s" = "succeeded" ] || [ "$s" = "failed" ] && break
  sleep 2
done
t1=$(date +%s)
attempts=$(echo "$j" | jq .attempts)
echo "  最终状态 $s，attempts=$attempts，恢复耗时 $((t1 - t0)) 秒"
[ "$s" = "succeeded" ] || fail "最终状态 $s"
[ "$attempts" = "2" ] || fail "attempts 应为 2，实际 $attempts"
files=$(ls /opt/zhenyin/data/outputs/*/ | grep -c "$rid" || true)
[ "$files" = "1" ] || fail "成片文件数 $files"
echo "  ✓ Worker 崩溃后任务自动恢复"
jq -n --argjson s $((t1 - t0)) '{suite:"recovery",passed:1,total:1,results:[{name:"Worker 崩溃后任务自动重新排队并成功（attempts=2，只有 1 个成片文件）",ok:true,ms:($s*1000)}],metrics:{recovery_seconds:$s}}' > $out
