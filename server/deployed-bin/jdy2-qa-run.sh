#!/usr/bin/env bash
# 20 题质量门禁：company 2 / system 1（E2E设备点检），结果追加到 /tmp/jdy2-qa.jsonl
OUT=/tmp/jdy2-qa.jsonl
: > $OUT
ASK=/opt/jdy2/bin/jdy2-ask.sh
sid() { echo "$1" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["session"] ?? "";'; }

run() { # run "<q>" [session]
  local r; r=$(bash $ASK 2 1 "$1" ${2:-})
  echo "$r" >> $OUT
  echo "$r" | php -r '$j=json_decode(stream_get_contents(STDIN),true); fprintf(STDERR, "[%s] %ss %s calls | %s\n", $j["status"]??"?", $j["sec"]??"?", $j["rounds"]??"?", mb_substr($j["q"]??"",0,30));'
  echo "$r"
}

r=$(run "今天点检了多少台设备？有异常吗？"); S1=$(sid "$r")
run "昨天点检发现了几项异常？" $S1 >/dev/null
run "本周的点检情况怎么样，和上周比呢？" >/dev/null
r=$(run "最近7天哪台设备异常最多？"); S4=$(sid "$r")
run "那它的异常主要是什么类型的？" $S4 >/dev/null
run "这个月一共发生了多少起设备异常？备件花了多少钱？" >/dev/null
run "异常处理单按异常类型看，哪类最多？" >/dev/null
run "严重和紧急的异常有多少？分别是哪些设备？" >/dev/null
run "哪个车间的点检异常率最高？" >/dev/null
run "设备台账里一共多少台设备？在用的有几台？" >/dev/null
run "设备原值合计多少？按车间分一下" >/dev/null
run "还有哪些异常处理单没有修复完成？" >/dev/null
run "本月停机时长一共多少小时？哪台设备停得最久？" >/dev/null
run "最近一周哪个点检员点检次数最多？各点了多少次" >/dev/null
run "上周备件费用和这周比变化大吗？" >/dev/null
run "验收不合格的处理单有几单？" >/dev/null
run "今天晚班点检了吗？" >/dev/null
run "给我一份本周的设备点检周报" >/dev/null
run "你好" >/dev/null
run "帮我把CNC加工中心2号的状态改成维修中" >/dev/null
run "10月1日到10月15日每天发现的异常项数趋势" >/dev/null
echo QA_DONE >> $OUT
echo QA_DONE
