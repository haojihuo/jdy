#!/usr/bin/env bash
# 演示数据：演示租户 + 一个做好的促销模板（含示例视频、Logo、发布、出一条示例成片）
# 凭据写入 /opt/zhenyin/demo-tenant.json（仅 root 可读）
set -euo pipefail
cd /opt/zhenyin/src
B=http://127.0.0.1:5174
F=/opt/zhenyin/demo-tenant.json
FIX=/opt/zhenyin/fixtures
if [ ! -s $F ]; then
  docker compose exec -T app node dist/main.cjs cli create-tenant --name 演示平台 --concurrency 2 --rate 600 | tail -1 > $F
  chmod 600 $F
fi
KEY=$(jq -r .api_key $F)
A=(-H "Authorization: Bearer $KEY")

# 示例素材：渐变背景视频 + 橙色圆角 Logo
if [ ! -s $FIX/demo_bg.mp4 ]; then
  docker run --rm --user 0 --entrypoint ffmpeg -v $FIX:/out zhenyin:latest -hide_banner -loglevel error -y \
    -f lavfi -i "gradients=s=1280x720:c0=0x14213d:c1=0x3a0ca3:c2=0xf72585:x0=0:y0=0:x1=1280:y1=720:speed=0.015:r=25" \
    -f lavfi -i "sine=frequency=220:sample_rate=44100" -t 12 -af volume=0.05 \
    -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -shortest /out/demo_bg.mp4
fi
vid=$(curl -s "${A[@]}" -F file=@$FIX/demo_bg.mp4 $B/v1/assets | jq -r .id)
logo=$(curl -s "${A[@]}" -F file=@$FIX/logo.png $B/v1/assets | jq -r .id)

tpl=$(curl -s "${A[@]}" -H 'Content-Type: application/json' -d '{"name":"双十一促销 · 横版 16:9","aspect":"16:9","aspect_policy":"crop","editor_expires_in":604800}' $B/v1/templates)
tid=$(echo "$tpl" | jq -r .id)
link=$(echo "$tpl" | jq -r .editor_url)
path=$(echo "$link" | sed -E 's#https?://[^/]+##')
cookie=$(curl -s -o /dev/null -D - "$B$path" | grep -i set-cookie | sed -E 's/.*(zy_ed=[^;]+).*/\1/')
E=(-H "Cookie: $cookie" -H "x-zhenyin-editor: 1")
curl -s "${E[@]}" -F purpose=sample -F file=@$FIX/demo_bg.mp4 $B/api/editor/$tid/assets >/dev/null
rev=$(curl -s "${E[@]}" $B/api/editor/$tid | jq .template.rev)

doc=$(cat <<'JSON'
{"schema_version":1,"canvas":{"aspect":"16:9","aspect_policy":"crop","ref_duration":12},
 "variables":[
  {"key":"title","label":"主标题","type":"text","required":true,"max_len":20},
  {"key":"price","label":"价格","type":"text","required":false,"default":"199","max_len":8},
  {"key":"brand","label":"品牌名","type":"text","required":false,"default":"LUMEN","max_len":16},
  {"key":"logo","label":"Logo","type":"image","required":false,"max_len":50}],
 "layers":[
  {"id":"title","name":"主标题","type":"text","text":"{{title}}","x":0.5,"y":0.42,"w":0.82,"opacity":1,"rotation":0,
   "time":{"in":0.6,"out":9,"anchor":"start"},"enter":{"type":"slide_up","dur":0.6},"exit":{"type":"fade","dur":0.5},
   "font":{"family":"Noto Sans SC","weight":700,"size":0.11,"color":"#ffffff","align":"center","line_height":1.2},
   "stroke":{"enabled":false,"color":"#000000","width":0.05},"shadow":{"enabled":true,"color":"#00000088"},
   "bg":{"enabled":false,"color":"#000000aa","padding":0.3,"radius":0.2},"overflow":"shrink","min_scale":0.6,"max_lines":2},
  {"id":"price","name":"价格角标","type":"text","text":"¥{{price}} 起","x":0.5,"y":0.62,"w":0.4,"opacity":1,"rotation":0,
   "time":{"in":1.6,"out":10.5,"anchor":"start"},"enter":{"type":"zoom","dur":0.4},"exit":{"type":"slide_left","dur":0.5},
   "font":{"family":"Noto Sans SC","weight":700,"size":0.065,"color":"#161616","align":"center","line_height":1.2},
   "stroke":{"enabled":false,"color":"#000000","width":0},"shadow":{"enabled":false,"color":"#00000088"},
   "bg":{"enabled":true,"color":"#ffd23f","padding":0.35,"radius":0.25},"overflow":"shrink","min_scale":0.6,"max_lines":1},
  {"id":"logo","name":"Logo","type":"image","src":"{{logo}}","x":0.92,"y":0.12,"w":0.07,"opacity":1,"rotation":0,"radius":0.5,
   "time":{"in":0,"out":12,"anchor":"start"},"enter":{"type":"fade","dur":0.8},"exit":{"type":"none","dur":0}},
  {"id":"brand","name":"品牌字幕","type":"text","text":"{{brand}} · 官方旗舰店","x":0.5,"y":0.9,"w":0.6,"opacity":0.92,"rotation":0,
   "time":{"in":3,"out":12,"anchor":"end"},"enter":{"type":"typewriter","dur":1.2},"exit":{"type":"none","dur":0},
   "font":{"family":"Noto Serif SC","weight":400,"size":0.04,"color":"#f1f1f1","align":"center","line_height":1.25},
   "stroke":{"enabled":false,"color":"#000000","width":0},"shadow":{"enabled":true,"color":"#00000099"},
   "bg":{"enabled":false,"color":"#000000aa","padding":0.3,"radius":0.2},"overflow":"ellipsis","min_scale":0.6,"max_lines":1}]}
JSON
)
rev=$(curl -s -X PUT "${E[@]}" -H 'Content-Type: application/json' -d "{\"doc\":$doc,\"rev\":$rev}" $B/api/editor/$tid/draft | jq .rev)
curl -s -X POST "${E[@]}" -H 'Content-Type: application/json' -d "{\"rev\":$rev}" $B/api/editor/$tid/publish | jq -c .
rid=$(curl -s "${A[@]}" -H 'Content-Type: application/json' -H "Idempotency-Key: demo-$(date +%s)" \
  -d "{\"template_id\":\"$tid\",\"source\":{\"asset_id\":\"$vid\"},\"variables\":{\"title\":\"双十一 限时首发\",\"price\":\"199\",\"logo\":\"asset:$logo\"}}" $B/v1/renders | jq -r .id)
for i in $(seq 1 60); do s=$(curl -s "${A[@]}" $B/v1/renders/$rid | jq -r .status); [ "$s" = succeeded ] || [ "$s" = failed ] && break; sleep 1; done
out=$(curl -s "${A[@]}" $B/v1/renders/$rid)
echo "$out" | jq -c '{status, output: .output.url, error}'
jq --arg t "$tid" --arg l "$link" --arg r "$rid" --arg v "$vid" --arg g "$logo" '. + {demo_template:$t, editor_url:$l, demo_render:$r, demo_video_asset:$v, demo_logo_asset:$g}' $F > $F.tmp && mv $F.tmp $F
echo "EDITOR_URL=$link"
echo "TEMPLATE=$tid"
echo "$out" | jq -r .output.url > /tmp/demo_output_url
