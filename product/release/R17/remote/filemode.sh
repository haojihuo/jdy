# 附件两个「先只记录、后拦截」的开关。filemode.sh show | set <link|refs> <enforce|log> | probe
#   link  jdy2.conf 的 JDY2_OSS_LINK_MODE → oss 的 OSS_LINK_MODE（oss 只认后一个名字，只写前一个不起作用）
#   refs  JDY2_GW_FILE_REFS → 网关同名键
# 两处一起写，免得以后跑 apply-overlay.sh 又被 jdy2.conf 的旧值盖回去。只打印这两个开关的值，不打印别的配置
source "$(dirname "$0")/common.sh"
OS=$J/newcube/services/oss-service; GW=$J/newcube/backend
val() { grep -E "^$2=" "$1" 2>/dev/null | tail -1 | cut -d= -f2- | tr -cd 'a-z' || true; }
eff() { (cd "$1"; php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config($argv[1]);' "$2" </dev/null); }
show() { local c v e bad=0 k f n; while read -r k f n p w; do c=$(val $J/jdy2.conf "$k"); v=$(val "$f/.env" "$n"); e=$(eff "$f" "$p") || e=查不出
    echo "开关 $ME $w 配置文件=${c:-没写} 服务=${v:-没写} 实际=${e:-空}"; [[ ${c:-log} == "$e" && ${v:-log} == "$e" ]] || { echo "  不对：$ME $w 三处不一致，没有真正切过去"; bad=1; }; done <<E
JDY2_OSS_LINK_MODE $OS OSS_LINK_MODE jdy2_oss.link_mode 附件地址签名
JDY2_GW_FILE_REFS $GW JDY2_GW_FILE_REFS jdy2_files.refs 附件引用核对
E
  return $bad; }
case ${1:-} in
  show) show;;
  set) case "${2:-} ${3:-}" in "link enforce"|"link log") k=JDY2_OSS_LINK_MODE f=$OS n=OSS_LINK_MODE;; "refs enforce"|"refs log") k=JDY2_GW_FILE_REFS f=$GW n=JDY2_GW_FILE_REFS;; *) echo "用法：set <link|refs> <enforce|log>"; exit 1;; esac
    [[ -f $OS/config/jdy2_oss.php && -f $B/ngx/on ]] || { echo "$ME 附件新代码或新 nginx 还没上，停"; exit 1; }
    bash -c 'source "$1/bin/lib.sh"; load_conf; set_env "$2" "$4" "$6" && set_env "$3" "$5" "$6"' r17 "$J" "$J/jdy2.conf" "$f/.env" "$k" "$n" "$3"
    (cd "$f"; php artisan config:clear </dev/null >/dev/null); bash -c 'source "$1/bin/lib.sh"; load_conf; fix_runtime_perms "$2"' r17 "$J" "$f"
    php-fpm8.3 -t >/dev/null 2>&1 || { echo "$ME php 配置校验不过"; exit 1; }; systemctl reload php8.3-fpm; show;;
  probe) cd $OS; php "$X/link-probe.php" pick > "$B/probe.$$"; { read -r id mode; read -r p; read -r good; read -r tam; } < "$B/probe.$$" || true; mv -f "$B/probe.$$" "$B/probe.last"
    [[ $id =~ ^[0-9]+$ ]] || { echo "  不对：$ME 找不到能拿来试的附件，签名拦截没验到"; exit 1; }
    want=200; [[ $mode != enforce ]] || want=403; bad=0; fp=$(grep -hoE 'listen +(127\.0\.0\.1:|172\.16\.0\.[0-9]+:)?5174' ${R17_NGX:-/etc/nginx/conf.d}/jdy2-front.conf | head -1 | grep -oE '[0-9.]+(:5174)?$' || true); [[ $fp == *:* ]] || fp=127.0.0.1:5174
    for b in http://127.0.0.1:9209 "http://$fp" ${2:+"$2"}; do for t in "签名正确 200 $good" "去掉签名 $want -" "改坏签名 $want $tam"; do read -r w x q <<< "$t"; [[ $q != - ]] && q="?jt=$q" || q=; u="$b/storage/$p$q"
      # 不打印地址，签名 10 分钟就过期。公网带随机参数避开 CDN 旧缓存，随机参数不影响验签
      [[ $b != https* ]] || { [[ -n $q ]] && u+="&r17=$RANDOM$RANDOM" || u+="?r17=$RANDOM$RANDOM"; }
      c=$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$u" || true); [[ $c == "$x" ]] && echo "  附件 $id $w：$b = $c" || { echo "  不对：附件 $id $w：$b 回 $c，应为 $x（现在是 $mode）"; bad=1; }; done
      # 不带随机参数再来一次：CDN 还在发旧缓存就会在这里露出来
      [[ $b != https* ]] || { c=$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$b/storage/$p" || true); [[ $c == "$want" ]] || { echo "  不对：附件 $id 公网原地址回 $c，应为 $want：CDN 还在发旧缓存，清 /storage/ 缓存"; bad=1; }; }; done
    [[ $bad == 0 ]] && echo "附件签名真实请求通过（$mode 档）" || exit 1;;
  *) exit 1;;
esac
