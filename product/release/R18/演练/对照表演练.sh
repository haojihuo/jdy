# R18 员工对照表这一关的演练。前提：R17 演练已整体退回旧版，假主机-加ops.sh 已跑。bash 对照表演练.sh
F=~/.jdy2-r18-fake/f; R=root@64.83.33.218; K=/srv/jdy-work; bad=0; M=/tmp/h/opt/jdy2/run/ops/staff-map.json
s() { ssh -o BatchMode=yes -o ControlMaster=auto -o ControlPath=/tmp/r17f-%r -o ControlPersist=120 $R "$@"; }
x() { s "bash $K/R17F-run.sh $1 $RANDOM$RANDOM $(base64 <<< "$2" | tr -d '\n')" </dev/null; }
t() { echo; echo "=== 场景：$*"; }
ok() { "$@"; local r=$?; [[ $r == 0 ]] && echo ">> 通过（应成功，成功了）" || { echo ">> 不对：应成功，实际退出 $r"; bad=$((bad+1)); }; }
no() { local w=$1 o r; shift; o=$("$@" 2>&1); r=$?; echo "$o"; if [[ $r != 0 ]] && grep -q -- "$w" <<< "$o"; then echo ">> 通过（应拦下，拦下了：$w）"; else echo ">> 不对：应拦下并提示「$w」，实际退出 $r"; bad=$((bad+1)); fi; }
tick() { local h; for h in 6 7 9; do x $h 'cd /tmp/h/opt/jdy2/ops-service; php artisan ops:write-staff-map --no-interaction >/dev/null' & done; wait; }   # 代替每分钟的定时任务
ed() { x $1 "php -r '\$f=\"$M\"; \$j=json_decode(file_get_contents(\$f),true); $2 file_put_contents(\$f,json_encode(\$j));'"; }
一() {
t 准备：上传、备份、nginx 核对、迁移、关口; ok $F upload; no '先跑 r18.sh backup' $F migrate; ok $F backup; ok $F nginx-prep; ok $F migrate; ok $F gate
t 员工服务没发就发 billing：旧版写的表没有停用名单; tick; no "没有停用名单" $F billing
t 共享包和员工服务; ok $F ops
t 一台 3 分钟没更新; tick; ed 7 '$j["at"]=date("c",time()-180);'; no "秒没更新" $F billing
t 一台内容不一样; tick; ed 6 '$j["users"]["999"]=999;'; no "内容不一致" $F billing
t 一台没有停用名单; tick; ed 9 'unset($j["off"]);'; no "没有停用名单" $F market
t 一台的时间在将来; tick; ed 7 '$j["at"]=date("c",time()+900);'; no "在将来" $F gateway
t 一台文件没了; tick; x 6 "mv $M $M.bak"; no "没有对照表" $F weboffice
t 一台定时任务被停; tick; x 9 'cp -p /tmp/h/etc/cron.d/jdy2-ops /tmp/h/co; sed -i "s/^\*/#*/" /tmp/h/etc/cron.d/jdy2-ops'; no "定时任务没在跑" $F billing; x 9 'cp -p /tmp/h/co /tmp/h/etc/cron.d/jdy2-ops'
t 巡检：5 分钟没更新不报，11 分钟要报; tick; ed 7 '$j["at"]=date("c",time()-300);'; ok $F patrol; ed 7 '$j["at"]=date("c",time()-660);'; no "告警" $F patrol
t 单退员工服务，必须拒绝; no "不能单独退" $F rollback ops-service
t 恢复正常后接着发; tick; ok $F staff-map; ok $F billing
t 网关和 nginx（多了清请求头这一类差异）; tick; ok $F log; tick; ok $F gateway; ok $F link-probe; ok $F file-mode-set link enforce; ok $F file-mode-set link log; x 6 'ls /tmp/h/etc/nginx/conf.d/jdy2-strip-headers.inc; grep -c staff-map: /tmp/h/opt/jdy2/bin/log-digest.php'
tick; t 只留 billing 回退：共用包和员工服务要一起留下，billing 还能用; ok $F rollback-keep-billing; ok $F staff-map; x 9 'cd /tmp/h/opt/jdy2; for p in billing-service ops-service packages/jdy-ops-client; do grep "	$p/" /tmp/h/root/r18/x/list.tsv | awk -F"\t" "\$1==\"M\"{print \$4\"  \"\$2}" | md5sum -c --quiet || exit 1; done; cd billing-service; php -r "require \"vendor/autoload.php\"; echo method_exists(\"Jdy2\\\\OpsClient\\\\SameStaff\",\"pair\")?\"有新函数\":\"没有\";"'
t 整体回退; ok $F rollback
}
二() {   # 前提：已整体退回旧版，假主机上放了推广入口文件
t 准备; ok $F upload; ok $F backup; ok $F nginx-prep; ok $F migrate; ok $F gate; ok $F ops; ok $F billing
t ai 没换就发 page; no "先发前面的服务" $F page; ok $F ai; ok $F page
t 单退 ai; no "两个一起退" $F rollback ai-service
t 网关和 nginx，推广入口也要清身份头; tick; ok $F gateway; x 6 'grep -B1 "proxy_read_timeout 600s" /tmp/h/etc/nginx/conf.d/jdy2-promo-front.inc'; ok $F link-probe
t 切拦截再切回; ok $F file-mode-set link enforce; ok $F file-mode-set link log
t 配置里写了拦截，不许继续; x 7 "echo JDY2_INTERNAL_GUARD_MODES=oss:enforce >> /tmp/h/opt/jdy2/jdy2.conf"; no "只能是只记录" $F guard-log; x 7 "sed -i /JDY2_INTERNAL_GUARD_MODES/d /tmp/h/opt/jdy2/jdy2.conf"
t 整体回退; ok $F rollback; x 6 'grep -c strip-headers /tmp/h/etc/nginx/conf.d/jdy2-promo-front.inc; ls /tmp/h/etc/nginx/conf.d | grep -c strip'
}
for p in "$@"; do $p; done
echo; echo "== 对照表演练：不对 $bad 处"
