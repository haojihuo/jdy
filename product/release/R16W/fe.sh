# 在服务器上跑：fe.sh before|stage|go|after|back [w]。w = 任务机（另外把两个编辑器文件放进源码，以后在那里构建就不会再缺）
set -euo pipefail; export LC_ALL=C; J=${R16W_J:-/opt/jdy2}; B=${R16W_B:-/root/r16w-20261216}; X=$B/x; D=$J/vueweb/dist; O=$D.r16wold; T=$(date +%s); ME=$(hostname -I | cut -d' ' -f1)
(cd $X && md5sum -c --quiet sums) || { echo "$ME 包校验不过"; exit 1; }
[[ -f $D/index.html ]] || { echo "$ME 没有 $D"; exit 1; }
is() { grep -qF "$(cat "$X/$1")" $D/index.html; }
sdk() { for t in $J/vueweb $J/overlay/vueweb $J/src/overlay/vueweb; do [[ ! -d $t/src ]] || echo $t/src/vendor/wps; done; }
case "${1:?}" in
  before) is index.old || { echo "$ME 现在的前端不是 R16 那一版，这个热修包不能用"; exit 1; }; (cd $D && md5sum -c --quiet $X/old.md5) || { echo "$ME 现在的前端文件和 R16 产物对不上"; exit 1; }; echo "$ME 现在是 R16 前端，$(wc -l < $X/old.md5) 个文件都对得上，空闲 $(df -h $J | awk 'END{print $4}')";;
  stage) if is index.new; then echo "$ME 已经是热修版"; exit 0; fi; bash "$0" before; [[ ! -e $D.new ]] || mv $D.new $B/new.$T; [[ -d $B/bak-dist ]] || { cp -a $D $B/bak-dist.tmp; mv $B/bak-dist.tmp $B/bak-dist; }
    cp -a $D $D.new; tar xzf $X/dist.tgz --no-same-owner -C $D.new; chmod -R a+rX,go-w $D.new; (cd $D.new && md5sum -c --quiet $X/new.md5); cp -a --update=none $D.new/assets/. $D/assets/; echo "$ME 新文件就位，还没切换";;
  go) if is index.new; then echo "$ME 已经切过"; else [[ -d $D.new ]] || { echo "$ME 先跑 stage"; exit 1; }; [[ ! -e $O ]] || mv $O $B/old.$T; mv $D $O; mv $D.new $D; fi
    if [[ "${2:-}" == w ]]; then for t in $(sdk); do mkdir -p $t; install -m 644 $X/sdk/* $t/; done; fi; bash "$0" after "${2:-}";;
  after) is index.new || { echo "$ME 首页不是热修版"; exit 1; }; (cd $D && md5sum -c --quiet $X/new.md5) || { echo "$ME 前端文件不对"; exit 1; }
    (cd $D && cut -c35- $X/old.md5 | grep '^\./assets/' | xargs ls >/dev/null) || { echo "$ME 有旧资源丢了"; exit 1; }
    if [[ "${2:-}" == w ]]; then for t in $(sdk); do for f in $X/sdk/*; do cmp -s $f $t/$(basename $f) || { echo "$ME 源码里缺编辑器文件 $t"; exit 1; }; done; done; echo "$ME 源码里编辑器文件 $(sdk | wc -l) 处都在"; fi; echo "$ME 热修版，文件核对通过，旧资源都在";;
  back) if is index.old; then echo "$ME 本来就是 R16 版"; exit 0; fi; [[ -d $O ]] || { echo "$ME 没有可退的旧版"; exit 1; }; cp -a --update=none $D/assets/. $O/assets/; mv $D $B/bad.$T; mv $O $D; (cd $D && md5sum -c --quiet $X/old.md5); echo "$ME 已退回 R16 前端（源码里的编辑器文件留着，不影响线上）";;
  *) exit 2;; esac
