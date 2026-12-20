#!/usr/bin/env bash
# 用法: jdy2-ask.sh <company_id> <system_app_id> "<问题>" [session_id]
# 经 5174 网关（127.0.0.1:8081）→ ai-service 非流式问数；输出 JSON 摘要
set -e
source /opt/jdy2/bin/lib.sh; load_conf
GW="http://127.0.0.1:$GW_PORT"
CID=$1; SYS=$2; Q=$3; SID=${4:-}
TOK=/tmp/jdy2-insight-token-$CID
if [[ ! -s $TOK ]]; then
  curl -s -m 30 -X POST "$GW/api/v1/auth/login" -H 'Content-Type: application/json' -H 'Accept: application/json' \
    -d "{\"username\":\"${JDY2_ASK_USER:?set JDY2_ASK_USER}\",\"password\":\"${JDY2_ASK_PASS:?set JDY2_ASK_PASS}\",\"company_id\":$CID}" \
    | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["data"]["token"] ?? $j["token"] ?? "";' > $TOK
  chmod 600 $TOK
fi
T=$(cat $TOK)
H=(-H 'Content-Type: application/json' -H 'Accept: application/json' -H "Authorization: Bearer $T")
if [[ -z "$SID" ]]; then
  SID=$(curl -s -m 60 -X POST "$GW/api/v1/ai-generator/insight/sessions" "${H[@]}" -d "{\"system_app_id\":$SYS}" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["data"]["id"] ?? "";')
  [[ -n "$SID" ]] || { echo "create session failed"; exit 1; }
fi
start=$(date +%s)
resp=$(curl -s -m 600 -X POST "$GW/api/v1/ai-generator/insight/sessions/$SID/chat" "${H[@]}" --data-binary "$(php -r 'echo json_encode(["question"=>$argv[1]], JSON_UNESCAPED_UNICODE);' "$Q")")
el=$(( $(date +%s) - start ))
echo "$resp" | php -r '
$j=json_decode(stream_get_contents(STDIN),true); $t=$j["data"]??$j; $sid=$argv[1]; $el=$argv[2]; $q=$argv[3];
$steps=array_map(fn($s)=>($s["title"]??"").":".($s["status"]??"").(isset($s["summary"])?" (".$s["summary"].")":"").(isset($s["error"])?" !".$s["error"]:""), $t["steps"]??[]);
echo json_encode(["session"=>(int)$sid,"turn"=>$t["id"]??null,"q"=>$q,"status"=>$t["status"]??($j["message"]??"?"),"sec"=>(int)$el,"rounds"=>count($steps),"steps"=>$steps,"scope"=>$t["scope_label"]??null,"reasoning_chars"=>mb_strlen($t["reasoning"]??""),"error"=>$t["error"]??null,"answer"=>$t["answer_md"]??null], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES), "\n";
' "$SID" "$el" "$Q"
