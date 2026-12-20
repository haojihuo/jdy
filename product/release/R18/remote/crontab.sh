# 消息中心：crontab.sh check | go | back。只在对外提供消息中心的那台跑（任务机）。
# 只打补丁文件，不重跑整个 14-crontab.sh：那个脚本还会重写数据库配置、授权和任务登记，这次都不需要。
source "$(dirname "$0")/common.sh"; C=$J/crontab; W=$B/ct; PD=$X/tree/server/crontab-patches; mkdir -p -m 700 "$W"; H=http://127.0.0.1:$(bash -c 'source '"$J"'/bin/lib.sh; load_conf; echo ${JDY2_CRONTAB_PORT:-9217}' r18)
bash -c 'source '"$J"'/bin/lib.sh; svc_here crontab' r18 >/dev/null 2>&1 || { echo "$ME 不提供消息中心，跳过"; exit 1; }
ok='apps/unit/controllers/Api.php|sendcompanymessage.php|configs/jdy2_repeat.php|configs/jdy2_guard.php|configs/jdy2_scope.php|configs/jdy2_formtask.php'
G=$C/configs/jdy2_guard_config.php
# XL：谁能管哪些任务要问网关，网关地址和内部口令写进 jdy2_guard_config.php（和 14-crontab.sh 写的一样：root:运行组 640，jdy2cron 只读）。
# 只补这两项，别的项原样不动；口令走环境变量，不进命令行，不打印
gcfg() { local u g; [[ -f $G ]] || { echo "$ME 没有 $G，停"; return 1; }
  # 组跟 db.php 一样取消息中心运行组（php-fpm 池的组）。正式站这个文件现在是 root:root 644，照它的组改成 640 后网页读不到
  g=$(stat -c %G "$C/configs/db.php" 2>/dev/null); [[ -n $g && $g != root ]] || { echo "$ME 从 configs/db.php 读不出消息中心运行组，停"; return 1; }
  bash -c 'source '"$J"'/bin/lib.sh; load_conf; [[ "${JDY2_INTERNAL_SERVICE_TOKEN:-}" =~ ^[A-Za-z0-9_-]{16,}$ ]] || { echo "jdy2.conf 里没有可用的 JDY2_INTERNAL_SERVICE_TOKEN"; exit 1; }
    R18_T=$JDY2_INTERNAL_SERVICE_TOKEN R18_U=$(svc_url gateway "$GW_PORT") php -r '"'"'$f=$argv[1]; $c=include $f; if(!is_array($c)){fwrite(STDERR,"旧配置读不出\n"); exit(1);} $c["gateway_url"]=getenv("R18_U"); $c["internal_token"]=getenv("R18_T");
      $o="<?php\n// jdy2：由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。各项含义见同目录 jdy2_guard.php 的 jdy2_guard_config()。（R18 补了 gateway_url、internal_token）\nreturn ".var_export($c,true).";\n"; file_put_contents($argv[2],$o);'"'"' "$1" "$2"' r18 "$G" "$W/guard_config.new" || return 1
  [[ -f $W/guard_config.bak ]] || cp -a "$G" "$W/guard_config.bak"; php -l "$W/guard_config.new" >/dev/null || return 1
  cp -a "$G" "$G.r18tmp"; cat "$W/guard_config.new" > "$G.r18tmp"; chown root:"$g" "$G.r18tmp"; chmod 640 "$G.r18tmp"; ! id jdy2cron >/dev/null 2>&1 || setfacl -m u:jdy2cron:r "$G.r18tmp"; mv -f "$G.r18tmp" "$G"; rm -f "$W/guard_config.new"
  echo "$ME 消息中心配置已补网关地址和内部口令（权限 $(stat -c '%U:%G %a' "$G")）"; }
try() {   # 在副本上打，得出要换的文件
  aside "$W/try"; mkdir "$W/try"; tar cf - -C "$C" --exclude=.git --exclude=./runtime --exclude=./upload --exclude=./crontab . | tar xf - -C "$W/try"
  php "$PD/apply-patches.php" "$W/try" > "$W/try.log" 2>&1 || { tail -5 "$W/try.log"; echo "$ME 补丁对不上，线上没动"; exit 1; }
  (cd "$W/try"; find . -type f | sed 's#^\./##' | while read -r f; do cmp -s "$f" "$C/$f" || echo "$f"; done) > "$W/list"
  x=$(grep -vxE "$ok" "$W/list" || true); [[ -z $x ]] || { echo "$ME 会改到预期以外的文件，停：$x"; exit 1; }
  while read -r f; do [[ $f != *.php ]] || php -l "$W/try/$f" >/dev/null || { echo "语法错 $f"; exit 1; }; done < "$W/list"
  for f in $(grep -ohE "configs/jdy2_[a-z_]+\.php" "$W/try/apps/unit/controllers/Api.php" "$W/try/sendcompanymessage.php" | sort -u); do [[ -f $W/try/$f ]] || { echo "代码引用了 $f，但它不在，停"; exit 1; }; done; }
health() { local c; c=$(curl -s -o /dev/null -m 10 -w '%{http_code}' "$H/web/Api.x" || true); [[ $c == 401 ]] || { echo "  消息中心接口回 $c，应为 401"; return 1; }; }
restore() { while read -r f; do if [[ -f $W/bak/$f ]]; then cp -a "$W/bak/$f" "$C/$f.r18tmp"; mv -f "$C/$f.r18tmp" "$C/$f"; else drop "$C/$f"; fi; done < "$W/done"; }
case "${1:?}" in
  check) try; tail -1 "$W/try.log"; if [[ -s $W/list ]]; then echo "$ME 会换：$(tr '\n' ' ' < "$W/list")"; else echo "$ME 已经是新版"; fi;;
  go)
    try; if [[ ! -s $W/list ]]; then echo "$ME 消息中心已经是新版"; exit 0; fi
    health || { echo "换之前就不正常，停"; exit 1; }
    gcfg || { echo "$ME 配置没补成，代码没换"; exit 1; }
    if [[ ! -f $W/done ]]; then mkdir -p "$W/bak"; while read -r f; do if [[ -f $C/$f ]]; then install -d "$W/bak/$(dirname "$f")"; cp -a "$C/$f" "$W/bak/$f"; fi; done < "$W/list"; cp "$W/list" "$W/done"; fi
    for f in $(tac "$W/list"); do   # 新文件先到位，引用它的后换；沿用原文件的属主和权限
      r=$C/$f; [[ -f $r ]] || r=$C/configs/common.php; cp -a "$r" "$C/$f.r18tmp"; cat "$W/try/$f" > "$C/$f.r18tmp"; mv -f "$C/$f.r18tmp" "$C/$f"; done
    systemctl reload php8.3-fpm; if ! health; then restore; systemctl reload php8.3-fpm; echo "$ME 已换回旧版"; exit 1; fi; echo "$ME 消息中心已换新：$(tr '\n' ' ' < "$W/list")";;
  back) [[ -f $W/done ]] || { echo "$ME 消息中心没换过"; exit 0; }; restore; [[ ! -f $W/guard_config.bak ]] || { cp -a "$W/guard_config.bak" "$G.r18tmp"; mv -f "$G.r18tmp" "$G"; }; systemctl reload php8.3-fpm; health || exit 1; rm -f "$W/done"; mv "$W/bak" "$W/bak.$(date +%s)"; echo "$ME 消息中心已换回旧版";;
  *) exit 2;;
esac
