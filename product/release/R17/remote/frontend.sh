# 只在任务机：放前端和手机端源码，依次构建。任务机的产物不直接对客户，线上不变。放后台跑，日志 frontend.log，完成标志 R17_FE_DONE
source "$(dirname "$0")/common.sh"; (( WORKER )) || exit 1; [[ -f $B/bak/done ]] || { echo "还没备份"; exit 1; }
for t in $J $J/src; do [[ ! -d $t/overlay ]] || { rsync -a --delete "$X/tree/overlay/vueweb/" "$t/overlay/vueweb/"; }; done
while read -r m p; do put "$X/tree/$p" "$J/$p"; done < "$X/vueweb.after.md5"
while IFS=$'\t' read -r a p _; do for t in $J $J/src; do [[ -d $t/mobile-h5 ]] || continue; if [[ $a == D ]]; then drop "$t/$p"; else put "$X/tree/$p" "$t/$p"; fi; done; done < <(list mobile-h5/)
(cd $J && md5sum -c --quiet "$X/vueweb.after.md5") || { echo "前端源码不符"; exit 1; }
# 手机端的公式程序是从电脑端源码生成的：用这次的电脑端源码重新生成一份来比，不一样就停（两端公式会算得不同）
if [[ -f $J/mobile-h5/cli/gen-pc-engine.mjs ]]; then
  aside $B/gen; install -D -m 644 $J/mobile-h5/cli/gen-pc-engine.mjs $B/gen/cli/gen-pc-engine.mjs; node $B/gen/cli/gen-pc-engine.mjs $J/vueweb
  for f in $(ls $B/gen/utils/form-runtime/generated $J/mobile-h5/utils/form-runtime/generated | grep '\.js$' | sort -u); do   # 依赖目录的位置会写进注释，不算差别
    diff -q <(sed 's#[^" ]*node_modules/#node_modules/#g' $B/gen/utils/form-runtime/generated/$f) <(sed 's#[^" ]*node_modules/#node_modules/#g' $J/mobile-h5/utils/form-runtime/generated/$f) || d=1; done; [[ -z "${d:-}" ]] || { echo "手机端公式程序和电脑端源码不一致：重新生成后再出包"; exit 1; }; echo "手机端公式程序和电脑端一致"
fi
bash $J/bin/05-frontend.sh; bash $J/bin/29-mobile-h5.sh build
if grep -rlE 'cube-ai|cube-build' $J/vueweb/dist/assets $J/mobile-h5/dist/assets; then echo "产物里有 AI 鼠标搭建"; exit 1; fi
cd $B; aside $B/o; mkdir o; export LC_ALL=C
for t in "vueweb/dist dist" "mobile-h5/dist h5dist"; do read -r s n <<< "$t"
  (cd $J/$s; find . -type f ! -name 'pin-*' -exec md5sum {} + | sort -k2) > o/$n.md5; (cd bak/$n; find . -type f ! -name 'pin-*' -exec md5sum {} + | sort -k2) > old.md5
  comm -13 <(sort old.md5) <(sort o/$n.md5) | cut -c35- > delta; tar czf o/$n.tgz -C $J/$s -T delta; echo "$n 变化 $(wc -l < delta) 个文件"; done
grep -o 'index-[A-Za-z0-9_-]*\.js' $J/vueweb/dist/index.html | head -1 > o/index; tar cf fe.tar -C o .; md5sum < fe.tar | cut -d' ' -f1 > fe.md5; ls -l fe.tar | awk '{print "产物包",$5}'; echo R17_FE_DONE
