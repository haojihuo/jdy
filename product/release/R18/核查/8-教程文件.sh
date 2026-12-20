# 【只读】在 6、7、9 号机上跑，走标准输入，不落文件，不走公网。前面会接上 WANT：每行 指纹<TAB>文件名<TAB>随包|要已有
set -uo pipefail; d=${R18_J:-/opt/jdy2}/ai-service/resources/guide/img; n=0; miss=0; diff=0; pack=0
echo "## $(hostname -I | cut -d' ' -f1) 教程图片和视频"
[[ -d $d && -r $d ]] || { echo "  查不了：没有目录或读不了，不能当成齐全"; exit 1; }
while IFS=$'\t' read -r h f k; do [[ -n $f ]] || continue; n=$((n+1))
  c=没有; [[ ! -s $d/$f ]] || c=$(nice -n 19 md5sum < "$d/$f" | cut -d' ' -f1)
  [[ $c != "$h" ]] || continue
  if [[ $k == 随包 ]]; then pack=$((pack+1)); elif [[ $c == 没有 ]]; then miss=$((miss+1)); echo "  缺 $f"; else diff=$((diff+1)); echo "  内容不同 $f"; fi
done <<< "$WANT"
echo "  应有 $n 个：缺 $miss 个，内容不同 $diff 个，发布包会补上 $pack 个。$([[ $n -gt 0 && $miss == 0 && $diff == 0 ]] && echo 齐全 || echo 不齐，发布前要先补)"
