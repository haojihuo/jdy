# nginx 三处改动：nginx.sh prep | can | go | back | state。代码机和入口机通用。和 oss、网关同发同退：由 r18.sh 在换完网关那一组后马上调用。
#   prep  只读（只写 /tmp 和发布目录）：用旧脚本渲染一份，必须和线上正在用的一字不差，说明没人手改过；再用新脚本渲染，只许出现那三处改动和「清掉外面带进来的身份头」
#   can   只读：这台的 oss 和网关是不是都已经是新版
#   go    备份 → 换文件 → nginx -t → 重载 → 打一条请求确认新规则真的生效；任何一步不对就当场换回
#   back  换回备份并确认
source "$(dirname "$0")/common.sh"; N=${R18_NGX:-/etc/nginx/conf.d}; W=$B/ngx; mkdir -p -m 700 "$W"
CODE=1; [[ -f $J/newcube/services/oss-service/artisan ]] || CODE=0; ROLE=入口机; (( ! CODE )) || ROLE=代码机
kill_tmp() { case "${T:-}" in /tmp/jdy2-r18.*) rm -rf "${T:?}";; esac; }; trap kill_tmp EXIT
render() {   # <脚本目录> <输出目录>：先铺现用的 jdy2-*（页面、手机端等入口文件是别的脚本写的，04 要看它们在不在），再渲染覆盖，路径换回正式目录
  T=$(mktemp -d /tmp/jdy2-r18.XXXXXX); mkdir "$T/n" "$T/f"; cp -a "$N"/jdy2-* "$T/n/"
  JDY2_RENDER_ONLY=1 JDY2_NGX_DIR=$T/n JDY2_FPM_DIR=$T/f bash "$1/04-fpm-nginx.sh" > "$W/render.log" 2>&1 || { tail -5 "$W/render.log"; echo "$ME 渲染失败，线上没动"; exit 1; }
  find "$T/n" -type f -exec sed -i "s#$T/n#$N#g" {} +; aside "$2"; mkdir "$2"; cp "$T/n"/* "$2/"; kill_tmp; T=; }
s04() { local t; for t in "$J/bin" "$J/src/server"; do [[ ! -f $t/04-fpm-nginx.sh ]] || { put "$1" "$t/04-fpm-nginx.sh"; chmod 755 "$t/04-fpm-nginx.sh"; }; done; }   # 04 脚本和 nginx 配置始终同一版
sumdir() { (cd "$1"; find . -maxdepth 1 -type f -name 'jdy2-*' -exec md5sum {} + | sort -k2); }
# 顺序：换新时入口机先、代码机后；换回时代码机先、入口机后。否则入口机的探针会被代码机的结果盖住。
# 探针：地址里带分号，旧配置当成页面回 200，新配置在入口就拒绝回 404。重载没生效时两者不变，能看出来
probe() { if (( CODE )); then curl -s -o /dev/null -m 10 -w '%{http_code}' 'http://127.0.0.1:5174/r18;b'; else d=$(sed -n 's/^JDY2_DOMAIN=//p' $J/jdy2.conf | tail -1); curl -s -k -o /dev/null -m 10 -w '%{http_code}' --resolve "$d:443:127.0.0.1" "https://$d/r18;b"; fi; }
want() { local i c; for i in 1 2 3 4 5 6; do c=$(probe || true); [[ "$c" != "$1" ]] || return 0; [[ $1$CODE != 2000 || $c == 404 || $c == 000 ]] || return 0; sleep 1; done;   # 入口机自己不出页面，旧配置时转给应用机，回什么都行，只要不是自己拒绝的 404
  echo "  探针应为 $1，实际 $c"; return 1; }
isnew() { while IFS=$'\t' read -r a p _ w _; do [[ $a == D || "$(sum "$J/${p#overlay/}")" == "$w" ]] || { echo "  还是旧的 ${p#overlay/}"; return 1; }; done < <(list overlay/newcube/services/oss-service/); while read -r m p; do [[ $p != newcube/services/oss-service/* && $p != newcube/backend/* || "$(sum "$J/$p")" == "$m" ]] || { echo "  还是旧的 $p"; return 1; }; done < "$X/newcube.after.md5"; }
load() { nginx -t >/dev/null 2>&1 || { nginx -t 2>&1 | tail -3 || true; return 1; }; systemctl reload nginx; }
restore() { local f; for f in $(cat "$W/changed"); do [[ ! -f $W/bak/$f ]] || put "$W/bak/$f" "$N/$f"; done; for f in $(cat "$W/changed"); do [[ -f $W/bak/$f || ! -f $N/$f ]] || mv -f "$N/$f" "$W/撤下的-$f"; done; load || { echo "$ME 换回旧配置后 nginx 还是校验不过，马上人工看"; return 1; }; want 200 || return 1; rm -f "$W/on"; }
case "${1:?}" in
  prep)
    [[ ! -f $W/on ]] || { echo "$ME（$ROLE）nginx 已经是新版"; exit 0; }
    rm -f "$W/ready"; O=$J/bin; if (( CODE )); then [[ -f $B/bak/done ]] || { echo "还没备份"; exit 1; }; aside "$W/ob"; mkdir "$W/ob"; tar xzf "$B/bak/dirs.tgz" -C "$W/ob" bin; O=$W/ob/bin; fi
    render "$O" "$W/old"; sumdir "$N" > "$W/live.md5"
    x=$(diff -rq "$W/old" "$N" 2>/dev/null | grep -E 'jdy2-' | grep -vE 'jdy2-[^ ]*\.bak-' || true)
    [[ -z $x ]] || { echo "$ME 线上 nginx 配置和旧脚本生成的不一样（有人手改过，或 jdy2.conf 变过），停："; sed 's/^/  /' <<< "$x" | head; diff -r "$W/old" "$N" 2>/dev/null | grep '^[<>]' | head -10 || true; exit 1; }
    aside "$W/nb"; mkdir "$W/nb"; cp "$O/lib.sh" "$W/nb/"; cp "$X/tree/server/04-fpm-nginx.sh" "$W/nb/"; [[ ! -f $X/tree/server/lib.sh ]] || cp "$X/tree/server/lib.sh" "$W/nb/"
    render "$W/nb" "$W/new"
    # 推广那份入口文件是 30 号脚本写的，里面有一段经网关，也要清身份头。只加这一行，不整套重跑 30（它还会改配置和伙伴服务）
    p=$W/new/jdy2-promo-front.inc; P=0; if (( CODE )) && [[ -f $p ]] && ! grep -q strip-headers "$p"; then [[ $(grep -c "^    proxy_read_timeout 600s;$" "$p") == 1 ]] || { echo "$ME 推广入口文件和预期不同，停"; exit 1; }; sed -i "s#^    proxy_read_timeout 600s;\$#    include $N/jdy2-strip-headers.inc;\n&#" "$p"; P=1; fi
    diff -rq "$W/old" "$W/new" | sed -nE 's#.* and .*/(jdy2-[^/ ]+) differ#\1#p; s#^Only in .*/new: (jdy2-strip-headers\.inc)$#\1#p' | sort > "$W/changed" || true
    exp="jdy2-00-security.conf"; (( ! CODE )) || exp=$(printf 'jdy2-00-security.conf\njdy2-domain.conf\njdy2-front.conf\njdy2-oss.conf\njdy2-strip-headers.inc'); (( ! P )) || exp=$(printf '%s\njdy2-promo-front.inc' "$exp" | sort)
    [[ "$(cat "$W/changed")" == "$exp" ]] && ! diff -rq "$W/old" "$W/new" | grep '^Only in' | grep -qv 'new: jdy2-strip-headers.inc$' || { echo "$ME 改动的文件和预期不同，停："; diff -rq "$W/old" "$W/new" | head; exit 1; }
    if (( CODE )) && grep -vE '^(#.*|proxy_set_header X-[A-Za-z0-9-]+ "";|proxy_headers_hash_(max|bucket)_size [0-9]+;)$' "$W/new/jdy2-strip-headers.inc"; then echo "$ME 清请求头的文件里有别的内容，停"; exit 1; fi
    for f in $exp; do [[ $f != *strip* ]] || continue   # 逐行：去掉注释后，删的只能是这三种，加的行数固定
      d=$(diff "$W/old/$f" "$W/new/$f" | grep -E '^[<>]' | grep -vE '^[<>]\s*(#|$)' || true)
      y=$(grep '^<' <<< "$d" | grep -vE 'expires 7d;|add_header Cache-Control "public";|include .*jdy2-sec-php\.inc;' || true); n=$(grep -c '^>' <<< "$d" || true)
      case $f in *security*) e=3;; *oss*) e=14;; *promo*) e=1;; *) e=0; [[ $(grep -c '^> .*include .*/jdy2-strip-headers\.inc;' <<< "$d") == "$n" && $n -ge 6 ]] && e=$n;; esac
      [[ -z $y && $n == "$e" ]] || { echo "$ME $f 里有预期以外的改动（多 $n 行，应为 $e 行），停"; echo "$y" | head -5; exit 1; }; done
    date > "$W/ready"; echo "$ME（$ROLE）nginx 可以换：$(tr '\n' ' ' < "$W/changed")";;
  go)
    if [[ -f $W/on ]]; then want 404 || exit 1; echo "$ME（$ROLE）nginx 已经是新版"; exit 0; fi
    [[ -f $W/ready ]] || { echo "先 prep"; exit 1; }
    sumdir "$N" | diff -q - "$W/live.md5" >/dev/null || { echo "$ME 核对之后 nginx 配置又被人改过，停"; exit 1; }
    if (( CODE )); then isnew || { echo "$ME oss 或网关还不是新版：新 nginx 配旧代码，所有附件都会打不开，停"; exit 1; }; fi
    if [[ ! -d $W/bak ]]; then mkdir "$W/bak.t"; cp -a "$N"/jdy2-* "$W/bak.t/"; mv "$W/bak.t" "$W/bak"; fi
    want 200 || { echo "$ME 换之前探针就不对，停"; exit 1; }
    for f in $(tac "$W/changed"); do put "$W/new/$f" "$N/$f"; done   # 被引用的新文件先到位
    
    if load && want 404; then :; else echo "$ME 新配置没生效，换回旧的"; restore && echo "$ME 已换回"; exit 1; fi
    if (( CODE )); then c=$(curl -s -o /dev/null -m 10 -w '%{http_code}' http://127.0.0.1:9209/storage/r18-none.png || true); [[ $c == 404 || $c == 403 ]] || { echo "$ME oss 出口回 $c，换回旧的"; restore; exit 1; }; fi
    [[ -f $W/04.old ]] || cp -a "$J/bin/04-fpm-nginx.sh" "$W/04.old"; s04 "$X/tree/server/04-fpm-nginx.sh"; date > "$W/on"
    echo "$ME（$ROLE）nginx 已换新并生效";;
  back)
    if compgen -G "$J/run/r18-receipt/*.jsonl" >/dev/null; then echo "$ME 回单已搬进私有目录，旧配置打不开它们：先 r18.sh receipt-back"; exit 1; fi
    [[ -d $W/bak ]] || { echo "$ME（$ROLE）nginx 没换过"; exit 0; }
    restore || exit 1; if [[ -f $W/04.old ]]; then s04 "$W/04.old"; fi
    for f in $(cat "$W/changed"); do { [[ ! -f $W/bak/$f && ! -f $N/$f ]] || cmp -s "$W/bak/$f" "$N/$f"; } || { echo "没还原 $f"; exit 1; }; done; echo "$ME（$ROLE）nginx 已换回旧版";;
  can) isnew || { echo "$ME oss 或网关还不是新版：新 nginx 配旧代码，所有附件都会打不开，停"; exit 1; };;
  state) [[ -f $W/on ]] && echo "nginx 新" || echo "nginx 旧";;
  *) exit 2;;
esac
