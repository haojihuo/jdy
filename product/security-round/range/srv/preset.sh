#!/usr/bin/env bash
# 一次造好三家专用企业：s10（AI 攻击测试）、mon（月付，能续费升级）、par（服务商，能结算和发佣金）。只许在没人共用的靶场上跑
H=$(cd "$(dirname "$0")" && pwd); . "$H/lib.sh"; export R; run() { php -d memory_limit=512M "$H/seed/$1.php" 2>&1 | grep -v '^好'; return "${PIPESTATUS[0]}"; }
# 已有同名企业（带口令文件）就直接用，不重复建；newco 头几行是身份表，所以先挑出「企业编号」那行再取第一条
mk() { local d n; for d in "$RUN"/co/"$1"-*; do n=$(ls "$d" | grep -oE '^no-[0-9]+$' | cut -c4-); [[ -s $d/tokens.json && -n $n ]] && { echo "企业编号 $n，目录 $d"; return 0; }; done; bash "$H/newco.sh" "$1" | grep -oE '^企业编号 [0-9]+，目录 \S+' | head -1 | grep . ; }
out=$RUN/preset.txt; : > "$out"
one() { local l; l=$(mk "$1") || { echo "$1 没建成"; exit 1; }; C1=$(grep -oE '[0-9]+' <<<"$l" | head -1); K1=$(basename "${l##*目录 }"); echo "$1 企业 $C1 目录 $RUN/co/$K1" | tee -a "$out"; }
one s10; NEWCO=$C1:$K1 run pre_s10
one mon; M=$C1; MK=$K1; one par; export MON=$M; NEWCO=$C1:$K1 STEP=1 run pre_par; NEWCO=$M:$MK run pre_mon; NEWCO=$C1:$K1 run pre_par
