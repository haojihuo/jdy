#!/usr/bin/env bash
# 复测人员自己的企业：$1 = 名字（字母数字，例如 rt1）。编号从 101 起往上排（靶场 Mongo 账号只认 1 到 400 号企业）
. "$(dirname "$0")/lib.sh"; set -e; S=$(cd "$(dirname "$0")" && pwd)/seed; export R; k0=$(tr 'A-Z' 'a-z' <<<"${1:?缺名字}"); [[ $k0 =~ ^[a-z0-9]{2,10}$ ]] || { echo 名字只能是字母数字; exit 2; }
mkdir -p "$RUN/co"; exec 9>"$RUN/co/.lock"; flock 9; i=1; while [[ -d $RUN/co/$k0-$i ]]; do i=$((i+1)); done; k=$k0-$i
c=101; while ls "$RUN"/co/*/no-"$c" >/dev/null 2>&1; do c=$((c+1)); done; ((c<=400)) || { echo 编号用完了; exit 1; }
mkdir -m 700 "$RUN/co/$k"; touch "$RUN/co/$k/no-$c"; flock -u 9; export NEWCO=$c:$k
for x in company users biz1 perm cofinal cocheck; do f=$S/$x.php; [[ $x != cocheck ]] || f=$S/../cocheck.php; php -d memory_limit=512M "$f" > "$RUN/co/$k/log" 2>&1 || { tail -5 "$RUN/co/$k/log"; echo "断在 $x"; exit 1; }; grep -v '^好' "$RUN/co/$k/log" || true; done
php -r '$d=$argv[1]; $t=array_keys(json_decode(file_get_contents("$d/tokens.json"),true)); $i=json_decode(file_get_contents("$d/ids.json"),true)["obj"]; echo "企业编号 $argv[2]，目录 $d\n身份：",implode(" ",$t),"\n编号：",json_encode($i,JSON_UNESCAPED_UNICODE),"\n";' "$RUN/co/$k" "$c"
