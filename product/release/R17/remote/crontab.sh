# 消息中心：crontab.sh check | go | back。只在对外提供消息中心的那台跑（任务机）。
# 只打补丁文件，不重跑整个 14-crontab.sh：那个脚本还会重写数据库配置、授权和任务登记，这次都不需要。
source "$(dirname "$0")/common.sh"; C=$J/crontab; W=$B/ct; PD=$X/tree/server/crontab-patches; mkdir -p -m 700 "$W"; H=http://127.0.0.1:$(bash -c 'source '"$J"'/bin/lib.sh; load_conf; echo ${JDY2_CRONTAB_PORT:-9217}' r17)
bash -c 'source '"$J"'/bin/lib.sh; svc_here crontab' r17 >/dev/null 2>&1 || { echo "$ME 不提供消息中心，跳过"; exit 1; }
ok='apps/unit/controllers/Api.php|sendcompanymessage.php|configs/jdy2_repeat.php'
try() {   # 在副本上打，得出要换的文件
  aside "$W/try"; mkdir "$W/try"; tar cf - -C "$C" --exclude=.git --exclude=./runtime --exclude=./upload --exclude=./crontab . | tar xf - -C "$W/try"
  php "$PD/apply-patches.php" "$W/try" > "$W/try.log" 2>&1 || { tail -5 "$W/try.log"; echo "$ME 补丁对不上，线上没动"; exit 1; }
  (cd "$W/try"; find . -type f | sed 's#^\./##' | while read -r f; do cmp -s "$f" "$C/$f" || echo "$f"; done) > "$W/list"
  x=$(grep -vxE "$ok" "$W/list" || true); [[ -z $x ]] || { echo "$ME 会改到预期以外的文件，停：$x"; exit 1; }
  while read -r f; do [[ $f != *.php ]] || php -l "$W/try/$f" >/dev/null || { echo "语法错 $f"; exit 1; }; done < "$W/list"
  for f in $(grep -ohE "configs/jdy2_[a-z_]+\.php" "$W/try/apps/unit/controllers/Api.php" "$W/try/sendcompanymessage.php" | sort -u); do [[ -f $W/try/$f ]] || { echo "代码引用了 $f，但它不在，停"; exit 1; }; done; }
health() { local c; c=$(curl -s -o /dev/null -m 10 -w '%{http_code}' "$H/web/Api.x" || true); [[ $c == 401 ]] || { echo "  消息中心接口回 $c，应为 401"; return 1; }; }
restore() { while read -r f; do if [[ -f $W/bak/$f ]]; then cp -a "$W/bak/$f" "$C/$f.r17tmp"; mv -f "$C/$f.r17tmp" "$C/$f"; else drop "$C/$f"; fi; done < "$W/done"; }
case "${1:?}" in
  check) try; tail -1 "$W/try.log"; if [[ -s $W/list ]]; then echo "$ME 会换：$(tr '\n' ' ' < "$W/list")"; else echo "$ME 已经是新版"; fi;;
  go)
    try; if [[ ! -s $W/list ]]; then echo "$ME 消息中心已经是新版"; exit 0; fi
    health || { echo "换之前就不正常，停"; exit 1; }
    if [[ ! -f $W/done ]]; then mkdir -p "$W/bak"; while read -r f; do if [[ -f $C/$f ]]; then install -d "$W/bak/$(dirname "$f")"; cp -a "$C/$f" "$W/bak/$f"; fi; done < "$W/list"; cp "$W/list" "$W/done"; fi
    for f in $(tac "$W/list"); do   # 新文件先到位，引用它的后换；沿用原文件的属主和权限
      r=$C/$f; [[ -f $r ]] || r=$C/configs/common.php; cp -a "$r" "$C/$f.r17tmp"; cat "$W/try/$f" > "$C/$f.r17tmp"; mv -f "$C/$f.r17tmp" "$C/$f"; done
    systemctl reload php8.3-fpm; if ! health; then restore; systemctl reload php8.3-fpm; echo "$ME 已换回旧版"; exit 1; fi; echo "$ME 消息中心已换新：$(tr '\n' ' ' < "$W/list")";;
  back) [[ -f $W/done ]] || { echo "$ME 消息中心没换过"; exit 0; }; restore; systemctl reload php8.3-fpm; health || exit 1; rm -f "$W/done"; mv "$W/bak" "$W/bak.$(date +%s)"; echo "$ME 消息中心已换回旧版";;
  *) exit 2;;
esac
