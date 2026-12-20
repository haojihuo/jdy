# 五台假主机的发布和回退演练。前提：假主机-准备.sh 已跑完、假主机-包.py 已出包。分段：bash 完整演练.sh 一|二|二乙|三|四|五
F=~/.jdy2-r18-fake/f; R=root@64.83.33.218; I=~/.jdy2-r18-fake/inject; G=~/.jdy2-r18-fake/prod/gate.txt; K=/srv/jdy-work; J=opt/jdy2; bad=0
s() { ssh -o BatchMode=yes -o ControlMaster=auto -o ControlPath=/tmp/r18f-%r -o ControlPersist=120 $R "$@"; }
x() { s "bash $K/R18F-run.sh $1 $RANDOM$RANDOM $(base64 <<< "$2" | tr -d '\n')" </dev/null; }
t() { echo; echo "=== 场景：$*"; }
ok() { "$@"; local r=$?; [[ $r == 0 ]] && echo ">> 通过（应成功，成功了）" || { echo ">> 不对：应成功，实际退出 $r"; bad=$((bad+1)); }; }
no() { local w=$1 o r; shift; o=$("$@" 2>&1); r=$?; echo "$o"; if [[ $r != 0 ]] && grep -q -- "$w" <<< "$o"; then echo ">> 通过（应拦下，拦下了：$w）"; else echo ">> 不对：应拦下并提示「$w」，实际退出 $r"; bad=$((bad+1)); fi; }
is() { [[ "$2" == "$3" ]] && echo ">> 通过：$1 = $3" || { echo ">> 不对：$1 应为 $3，实际 $2"; bad=$((bad+1)); }; }
inj() { s "printf '%s' '$3' > $K/R18F$1/fail-$2"; }; uninj() { s "find $K/R18F$1 -maxdepth 1 -name 'fail-$2' -delete"; }
# 前端产物另由 verify-code 比；对照的旧版树没有构建产物 dist，而退回时留下的 dist.bad / dist.r18prev 是故意留的；9 号机构建问卷页面留下的 node_modules 不是发布内容；教程视频正式站已经全有（6 号机 82 个，12-17 只读核对），对照树是旧的 68 个
same() { local d o; for d in "$@"; do o=$(s "cd $K; for h in 6 7 9; do diff -rq R18/ct/base/$d R18F\$h/$J/$d -x vendor -x storage -x cache -x .env -x '.phpunit*' -x tests -x Tests -x '*.md' -x migrations -x '.gitignore' -x phpunit.xml -x dist -x 'dist.*' -x '*.mp4' -x node_modules 2>/dev/null | while IFS= read -r l; do [[ \$l == 'Only in '* ]] && { q=\${l#Only in }; q=\${q/: //}; [[ ! -d \$q || -n \$(find \"\$q\" -type f | head -1) ]] || continue; }; echo \"\$l\"; done | sed \"s/^/假\$h /\"; done"); is "$d 三台和旧版不同" "$(grep -c . <<< "$o")" 0; [[ -z $o ]] || head -5 <<< "$o"; done; }
ng() { local h w; for h in e 6 7 9; do w=$(x $h 'curl -s -k -o /dev/null -w "%{http_code}" "$([[ $(hostname) == 172.16.0.5 ]] && echo https://jdy.jdyclouds.com || echo http://127.0.0.1:5174)/r18;b"'); is "假$h 正在用的 nginx" "$w" "$([[ $h$1 == e200 ]] && echo 502 || echo $1)"; done; }   # 分号地址：旧 200，新 404。假入口机的上游故意不通，旧配置回 502
f9() { x 6 "curl -s -o /dev/null -w '%{http_code}' 'http://127.0.0.1:9209/storage/$1'"; }
db() { s "mysql -N -B $1 -e \"SET SESSION sql_mode=''; $2\""; }
# 指纹不算：回退故意留下的迁移文件；正式站本来就有、假主机对照树里没有的 wps 编辑器文件和 src 里 installer 的 bootstrap（12-17 只读核对）
hash() { s "cd $K; for h in 6 7 9 e; do [[ \$h == e ]] && d='$J/bin etc' || d='$J/bin $J/overlay $J/packages $J/src etc'; (cd R18F\$h; find \$d $J/jdy2.conf \$(find $J -maxdepth 4 -name .env -not -path '$J/src/*') -type f -exec md5sum {} + | grep -vE '/database/migrations/|/vendor/wps/|/src/installer-service/bootstrap/' | sort -k2 | md5sum | cut -c1-12); done | tr '\n' ' '"; }
hl() { s "cd $K; for h in 6 7 9 e; do [[ \$h == e ]] && d='$J/bin etc' || d='$J/bin $J/overlay $J/packages $J/src etc'; (cd R18F\$h; find \$d $J/jdy2.conf \$(find $J -maxdepth 4 -name .env -not -path '$J/src/*') -type f -exec md5sum {} + | grep -vE '/database/migrations/|/vendor/wps/|/src/installer-service/bootstrap/' | sed \"s#^#\$h #\" | sort -k3); done > $K/R18F-hl-$1"; }   # 指纹对不上时看是哪些文件（只列文件名）
hldiff() { s "cd $K; diff R18F-hl-$1 R18F-hl-$2 | grep '^[<>]' | awk '{print \$1, \$2, \$4}' | sort -k3 -k2 | head -40"; }
tick() { if [[ $1 == on ]]; then s "touch $K/R18F-tick; setsid -f bash $K/R18F-tick.sh > /dev/null 2>&1 < /dev/null"; else s "rm -f $K/R18F-tick"; sleep 30; fi; }   # 每分钟写员工对照表的定时任务
pub() { mkdir -p ~/.jdy2-r18-fake/pub/s; s "tar cf - -C $K/R18F9/$J/vueweb/dist ." | tar xf - -C ~/.jdy2-r18-fake/pub; s "tar cf - -C $K/R18F9/$J/survey-service/h5/dist ." | tar xf - -C ~/.jdy2-r18-fake/pub/s; }   # 给本机的假公网放新产物
一() {
  hash > ~/.jdy2-r18-fake/h0; hl h0; echo "发布前指纹 $(cat ~/.jdy2-r18-fake/h0)"
  t 回单和图片的原始样子; x 6 'cd /tmp/h/opt/jdy2/newcube/services/oss-service/storage/app/public; mkdir -p 101/billing-receipt/2026 101/forms; for i in 1 2 3; do printf "receipt$i" > 101/billing-receipt/2026/r$i.png; done; printf pic > 101/forms/a.png'
  db wrap_R18F_oss "INSERT INTO oss_files (enterprise_id,biz_domain,driver,bucket,object_key,origin_filename) VALUES (101,'billing-receipt','local','public','101/billing-receipt/2026/r1.png','r1.png'),(101,'billing-receipt','local','public','101/billing-receipt/2026/r2.png','r2.png'),(101,'billing-receipt','local','public','101/billing-receipt/2026/r3.png','r3.png'),(101,'forms','local','public','101/forms/a.png','a.png')"
  is "旧版附件" "$(f9 101/forms/a.png)" 200; is "旧版回单公开可读" "$(f9 101/billing-receipt/2026/r1.png)" 200
  t 上传，7 号机传到一半断线; echo '7|cat > |执行后断线' > $I; ok $F upload
  t 没备份就发; no 先跑 $F billing
  t 库备份缺数据，要被查出来; inj 8 backup 1; no 库备份失败 $F backup; uninj 8 backup; t 正常备份; ok $F backup; tick on; sleep 45
  t 没迁移就发; no "先跑 migrate" $F billing
  t 线上 nginx 被人手改过; x 7 'cp -p /tmp/h/etc/nginx/conf.d/jdy2-front.conf /tmp/h/fr; echo "# 手改" >> /tmp/h/etc/nginx/conf.d/jdy2-front.conf'; no 手改过 $F nginx-prep; x 7 'cp -p /tmp/h/fr /tmp/h/etc/nginx/conf.d/jdy2-front.conf'; t nginx 核对; ok $F nginx-prep
  t 已通过的证件登记单（迁移要回填历史）; db wrap_R18F_ops "INSERT INTO ops_role_changes (kind,subject_type,subject_id,subject_key,payload,title,requested_by,status,reviewed_at,created_at,updated_at) VALUES ('staff.identity','staff',902,'staff:902',JSON_OBJECT('digest',REPEAT('a',64),'hint','****0000'),'演练：已通过的证件登记单',901,'approved',NOW(),NOW(),NOW())"
  t 迁移断线重连; echo '9|migrate.sh|执行后断线' > $I; ok $F migrate
  is "证件历史表迁移" "$(db wrap_R18F_ops "SELECT COUNT(*) FROM migrations WHERE migration='2026_12_28_000003_create_ops_staff_identity_history'")" 1
  is "回填：已通过的单子里、已不是现在证件的摘要记成历史" "$(db wrap_R18F_ops "SELECT COUNT(*) FROM ops_staff_identity_history WHERE staff_id=902 AND source='backfill'")" 1
  t 有待审的按订单退款，关口不过; db wrap_R18F_billing "INSERT INTO refunds (id,refund_no,company_id,order_no,status,amount_cents) VALUES (9001,'D9001',101,'O1','PENDING',100)"; ok $F gate
  t 员工服务没发就发 billing; no "两位超管还没登记证件" $F billing
  t 证件密钥没放就发员工服务; no "证件密钥" $F ops
  t 证件密钥：任务机生成、带到另两台，重跑不换钥匙; ok $F ops-key; k1=$(s "md5sum < $K/R18F9/root/r18/ops-id.key"); ok $F ops-key; is "重跑后钥匙" "$(s "md5sum < $K/R18F9/root/r18/ops-id.key")" "$k1"
  t 员工服务（第一批）; ok $F ops; is "过渡角色收回动钱的迁移" "$(db wrap_R18F_ops "SELECT COUNT(*) FROM migrations WHERE migration='2026_12_28_000002_revoke_money_from_platform_admin'")" 1
  is "第一批后 SameStaff 还是旧的" "$(s "cd $K; for h in 6 7 9; do grep -c NO_IDENTITY R18F\$h/$J/packages/jdy-ops-client/src/SameStaff.php; done | sort -u")" 0
  t 超管没登记证件就换第二批; no "两位超管还没登记证件" $F market
  t 超管没登记证件就核对; no "不足两位" $F people; is "核对没过时自动登记没动" "$(s "grep -h '^OPS_AUTO_ENROLL_SUPER=' $K/R18F{6,7,9}/$J/ops-service/.env | sort -u")" "$(s "grep -h '^OPS_AUTO_ENROLL_SUPER=' $K/R18F9/$J/ops-service/.env")"
  t 两位超管在一台 ops 机上登记证件（演练用护照号）; db wrap_R18F_ops "INSERT IGNORE INTO ops_staff_roles (staff_id,role_id,created_at) SELECT s.id, r.id, NOW() FROM ops_staff s JOIN ops_roles r ON r.code='super_admin' WHERE s.id IN (901,902)"
  ok x 9 'cd /tmp/h/opt/jdy2/ops-service; echo E1234567 | php artisan ops:staff-identity 901 --type=passport --by=演练乙 -n; echo E7654321 | php artisan ops:staff-identity 902 --type=passport --by=演练甲 -n'
  db wrap_R18F_ops "INSERT IGNORE INTO ops_staff (id,name,linked_user_id,status,created_at,updated_at) VALUES (904,'演练丁',9004,'active',NOW(),NOW())"
  no "已经有两位" x 9 'cd /tmp/h/opt/jdy2/ops-service; echo E5555555 | php artisan ops:staff-identity 904 --type=passport --by=演练甲 -n'
  t 核对证件、关自动登记; ok $F people; is "三台自动登记" "$(s "grep -h '^OPS_AUTO_ENROLL_SUPER=' $K/R18F{6,7,9}/$J/ops-service/.env | sort -u")" OPS_AUTO_ENROLL_SUPER=false
  t 旧证件不能转登记给别的账号（XF 补丁；902 换证件这一步用库里改档模拟复核通过）; db wrap_R18F_ops "INSERT INTO ops_staff_identity_history (staff_id,digest,hint,source,retired_at,created_at,updated_at) SELECT id,identity_digest,identity_hint,'change',NOW(),NOW(),NOW() FROM ops_staff WHERE id=902"
  db wrap_R18F_ops "UPDATE ops_staff SET identity_digest=REPEAT('b',64), identity_hint='****7777' WHERE id=902"   # 等于复核通过的换证件：旧的进历史、档案换成新的
  is "换证件后旧证件在历史里" "$(db wrap_R18F_ops "SELECT COUNT(*) FROM ops_staff_identity_history WHERE staff_id=902 AND source='change'")" 1
  no "以前登记过、后来换掉" x 9 'cd /tmp/h/opt/jdy2/ops-service; echo E7654321 | php artisan ops:staff-identity 904 --type=passport --by=演练甲 --force=演练旧证件转登记 -n'
  is "对照表带上以前的证件" "$(x 9 'grep -c "\"past\":{\"" /tmp/h/opt/jdy2/run/ops/staff-map.json')" 1
  t 改了员工档案，等三台对照表都换成新的（每分钟一轮）; sleep 70; ok $F staff-map
  t 顺序错：先发 market; no "先发前面的服务" $F market
  t 有待审的按订单退款，billing 不能发; no 待审的按订单退款 $F billing; db wrap_R18F_billing "DELETE FROM refunds WHERE id=9001"; ok $F gate
  t billing; ok $F billing; for v in installer ai; do t $v; ok $F $v; done
}
二() {
  t market 在第二台应用机起不来; inj 7 php 'market-service artisan route:list'; no "market 在 7 号机失败" $F market; uninj 7 php
  t 只退 market; ok $F rollback market-service; same market-service; t 再发 market; ok $F market
  for v in partner docgen; do t $v; ok $F $v; done
}
二乙() {
  for v in custops log survey; do t $v; ok $F $v; done
  t 网关那组没发就发 page; no "先发前面的服务" $F page
  t 网关没发就发 weboffice; no "nginx 还没全部换新" $F weboffice
  t 旧 oss 代码时直接换 nginx，必须拒绝; no "还不是新版" $F nginx; ng 200
  t 单退 oss 一个，必须拒绝; no "要一起退" $F rollback newcube/services/oss-service
  t 网关在第二台应用机起不来，nginx 不能跟着换; inj 7 php 'oss-service artisan route:list'; no "gateway 在 7 号机失败" $F gateway; uninj 7 php; ng 200
  t 退网关这一组; ok $F rollback newcube page-service; same newcube
}
三() {
  t "oss 和 nginx 同发：6 号机 nginx -t 不过，入口机已换的也要换回"; inj 6 nginx t; no "已全部换回旧版" $F gateway; uninj 6 nginx; ng 200; is "新代码配旧 nginx，附件" "$(f9 101/forms/a.png)" 200
  t "nginx 程序本身坏了，连旧配置也校验不过：要停下来喊人"; inj 6 nginx T; no "还有机器没换回" $F nginx; uninj 6 nginx; ok $F nginx-back; ng 200
  t 7 号机重载没生效（命令成功但还是旧配置）; inj 7 nginx r; no "已全部换回旧版" $F nginx; uninj 7 nginx; ng 200
  t 换 nginx 途中 9 号机断线重连; echo '9|nginx.sh go|执行后断线' > $I; ok $F nginx; ng 404
  is "新代码配新 nginx，附件" "$(f9 101/forms/a.png)" 200; is "没签名的回单" "$(f9 101/billing-receipt/2026/r1.png)" 403; is "上传目录里的脚本" "$(f9 101/forms/x.php)" 404
  t "绕过总入口直接在一台机上退 oss"; no "先退 nginx" x 6 'bash /tmp/h/root/r18/x/rollback.sh newcube'
  t 同退：退网关这一组，nginx 自动先退; ok $F rollback newcube page-service; ng 200; same newcube; is "同退后附件" "$(f9 101/forms/a.png)" 200; is "同退后 04 脚本" "$(s "cd $K; for h in 6 7 9 e; do cmp -s <(sed 's#/tmp/h/#/#g' R18F\$h/$J/bin/04-fpm-nginx.sh) R18/ct/base/server/04-fpm-nginx.sh || echo \$h; done")" ""
  t 同发：一次成功; ok $F gateway; ng 404; for v in page weboffice site; do t $v; ok $F $v; done
  ok $F where
}
四() {
  t 前端没切就总核对，必须不过; no "没过" $F final
  t 前端构建、取回、铺、切; x 6 'cd /tmp/h/opt/jdy2; while read -r f; do [[ -z $f || -s ai-service/resources/guide/img/$f ]] || { mkdir -p "$(dirname "ai-service/resources/guide/img/$f")"; echo x > "ai-service/resources/guide/img/$f"; }; done < /tmp/h/root/r18/x/media'; for h in 7 9; do x $h 'cd /tmp/h/opt/jdy2; while read -r f; do [[ -z $f || -s ai-service/resources/guide/img/$f ]] || { mkdir -p "$(dirname "ai-service/resources/guide/img/$f")"; echo x > "ai-service/resources/guide/img/$f"; }; done < /tmp/h/root/r18/x/media'; done
  febuild; ok $F check after; ok $F fe-pull; pub; ok $F fe-stage; ok $F fe-switch
  t 有回单没编号，不许搬; db wrap_R18F_billing "INSERT INTO recharges (id,recharge_no,company_id,receipt_url) VALUES (9001,'C9001',101,'/storage/101/billing-receipt/2026/r1.png')"; no "没有文件编号" $F receipt; db wrap_R18F_billing "DELETE FROM recharges WHERE id=9001"
  t 回单清点; ok $F receipt-count; t 搬到一半磁盘上少一张; x 6 'cd /tmp/h/opt/jdy2/newcube/services/oss-service/storage/app/public/101/billing-receipt/2026; mv r2.png /tmp/h/r2'; no "没搬成" $F receipt; x 6 'mv /tmp/h/r2 /tmp/h/opt/jdy2/newcube/services/oss-service/storage/app/public/101/billing-receipt/2026/r2.png'; t 补回来接着搬; ok $F receipt
  is "公开目录剩下的回单" "$(s "find $K/R18F6/$J/newcube/services/oss-service/storage/app/public -path '*billing-receipt*' -type f | wc -l" | tr -d ' ')" 0; is "旧回单地址" "$(f9 101/billing-receipt/2026/r1.png)" 404
  t 回单已搬，退 nginx、退网关、整体回退都要先停; no receipt-back $F nginx-back; no receipt-back $F rollback newcube page-service; no receipt-back $F rollback; ng 404
  t 搬回去再搬; ok $F receipt-back; is "搬回后公开目录的回单" "$(s "find $K/R18F6/$J/newcube/services/oss-service/storage/app/public -path '*billing-receipt*' -type f | wc -l" | tr -d ' ')" 3; ok $F receipt
  t 消息中心核对; ok $F crontab-check; t 换完不正常，自动换回; inj 9 crontab 1; no "没换成" $F crontab; uninj 9 crontab; is "消息中心有没有残留新文件" "$(s "ls $K/R18F9/$J/crontab/configs | grep -c repeat")" 0
  t 消息中心被人手改过锚点; x 9 'cd /tmp/h/opt/jdy2/crontab; cp -p sendcompanymessage.php /tmp/h/scm; printf "<?php\n" > sendcompanymessage.php'; no "补丁对不上" $F crontab; x 9 'cp -p /tmp/h/scm /tmp/h/opt/jdy2/crontab/sendcompanymessage.php'
  t 消息中心换新; ok $F crontab; ok $F crontab; t 退回再换新; ok $F crontab-back; is "退回后和旧版不同的文件" "$(s "cd $K; mkdir -p R18F-src/ctchk; diff -rq R18F-src/ctold R18F9/$J/crontab 2>/dev/null | wc -l" | tr -d ' ')" 0; ok $F crontab
  t 二维码：新版起不来，自动换回; ok $F qrstudio-check; inj 9 qr 1; no "没换成" $F qrstudio; uninj 9 qr; is "换回后用的程序包" "$(s "readlink -f $K/R18F9/$J/qrstudio/current.jar")" $K/R18F9/$J/qrstudio/releases/old.jar   # 假主机的 /tmp/h 是链接，脚本存的是 readlink -f 的真实路径；正式站 /opt/jdy2 不是链接，两者相同
  t 二维码换新、退回、再换新; ok $F qrstudio; ok $F qrstudio-back; ok $F qrstudio
  t 内部口令只记录; ok $F guard-log
  t 总核对，从头到尾一次全过; ok $F final
  t 前端退回再切; ok $F fe-back; no "没过" $F final; ok $F fe-stage; ok $F fe-switch; ok $F final
}
五() {
  t 有订单退款成功，billing 不能退; db wrap_R18F_billing "INSERT INTO refunds (id,refund_no,kind,company_id,order_no,status,amount_cents) VALUES (9002,'D9002','ORDER',101,'O2','APPROVED',100),(9003,'D9003','ORDER',101,'O3','PENDING',100)"; ok $F receipt-back
  h1=$(hash); no "billing 不能退旧代码" $F rollback billing-service; no "billing 不能退旧代码" $F rollback; is "被拦下后什么都没动" "$(hash)" "$h1"; ng 404
  t 绕过总入口直接在一台机上退 billing; no "什么都没动" x 7 'bash /tmp/h/root/r18/x/rollback.sh billing-service'
  t 查不了库时也不许退; s "mysql -e 'RENAME TABLE wrap_R18F_billing.refunds TO wrap_R18F_billing.refunds_x'"; no "查不出" $F rollback billing-service; s "mysql -e 'RENAME TABLE wrap_R18F_billing.refunds_x TO wrap_R18F_billing.refunds'"
  t 只留 billing，其余整体回退; ok $F rollback-keep-billing; ng 200; same market-service partner-service docgen-service page-service custops-service log-service survey-service site-service weboffice-service ai-service installer-service newcube mobile-h5; is "billing 留在新版的机器数" "$(s "cd $K; n=0; for h in 6 7 9; do diff -rq R18/ct/base/billing-service/app R18F\$h/$J/billing-service/app >/dev/null || n=\$((n+1)); done; echo \$n")" 3
  t 新版期间存过的页面; db wrap_R18F_page "INSERT INTO pg_versions (id,company_id,page_id,version_no,manifest,resolved,source,source_digest,build_status,origin,created_by) VALUES (9001,101,9001,1,JSON_OBJECT('id','a','data_scope','viewer'),JSON_OBJECT(),'',REPEAT('0',64),'ok','draft',1),(9002,101,9002,1,JSON_OBJECT('id','b'),JSON_OBJECT(),'',REPEAT('0',64),'ok','draft',1)"
  t 退款单都处理掉之后整体回退; db wrap_R18F_billing "DELETE FROM refunds WHERE id IN (9002,9003)"; ok $F rollback; same billing-service market-service newcube ops-service ai-service page-service packages; is "二维码退回旧包" "$(s "readlink -f $K/R18F9/$J/qrstudio/current.jar")" $K/R18F9/$J/qrstudio/releases/old.jar
  t 旧版页面服务：去掉新清单里的那一行; ok $F page-scope; ok $F page-scope-clean; is "还剩" "$(db wrap_R18F_page "SELECT COUNT(*) FROM pg_versions WHERE JSON_CONTAINS_PATH(manifest,'one','$.data_scope')")" 0
  h2=$(hash); is "脚本、配置、定时任务、nginx 全部回到发布前" "$h2" "$(cat ~/.jdy2-r18-fake/h0)"; [[ $h2 == "$(cat ~/.jdy2-r18-fake/h0)" ]] || { hl h1; hldiff h0 h1; }; is "回退后附件" "$(f9 101/forms/a.png)" 200; is "回退后回单" "$(f9 101/billing-receipt/2026/r1.png)" 200
  t 换上改过的发布脚本重新上传; python3 假主机-包.py; ok $F upload; ok $F nginx-prep
  t 旧 oss 代码时直接换 nginx，入口机也不许动; no "什么都没动" $F nginx; ng 200
  t 回退后要重新确认证件; no "两位超管还没登记证件" $F billing
  [[ -n ${k1:-} ]] || k1=$(s "md5sum < $K/R18F9/root/r18/ops-id.key")
  t 回退后重新发一遍：钥匙用回原来那把; ok $F gate; ok $F ops-key; is "重发后钥匙" "$(s "md5sum < $K/R18F9/root/r18/ops-id.key")" "$k1"; ok $F ops; ok $F people
  for v in billing installer ai market partner docgen custops log survey; do ok $F $v; done
  t 6 号机新配置校验不过，自动换回; inj 6 nginx t; no "已全部换回旧版" $F gateway; uninj 6 nginx; ng 200; is "新代码配旧 nginx，附件" "$(f9 101/forms/a.png)" 200
  t nginx 程序本身坏了，连旧配置也校验不过：停下来喊人; inj 6 nginx T; no "还有机器没换回" $F nginx; uninj 6 nginx; ok $F nginx-back; ng 200; ok $F nginx; ng 404
  for v in page weboffice site; do ok $F $v; done; ok $F page-scope-restore; is "放回" "$(db wrap_R18F_page "SELECT COUNT(*) FROM pg_versions WHERE JSON_CONTAINS_PATH(manifest,'one','$.data_scope')")" 1
  febuild; ok $F fe-pull; pub; for v in fe-stage fe-switch receipt crontab qrstudio guard-log final clean; do ok $F $v; done   # 重新构建的产物也要放到假公网上（和第四段一样）
}
febuild() { s "bash $K/R18F-nm.sh in"; ok $F fe-build; ok $F fe-log; s "bash $K/R18F-nm.sh out"; }   # 真的构建
# 备份本来就不收 hardsys*（不碰硬件系统），回退也不删它们；wps 编辑器文件和 src 里 installer 的 bootstrap 正式站本来就有，只是假主机对照树里没有
back() { s "cd $K; for h in 6 7 9; do D=\$(mktemp -d $K/R18F-src/bk.XXXXXX); for f in dirs env cron; do tar xzf R18F\$h/root/r18/bak/\$f.tgz -C \$D; done; (cd \$D; find . -type f -print0 | while IFS= read -r -d '' f; do g=$K/R18F\$h/$J/\$f; [[ \$f != ./cron.d/* ]] || g=$K/R18F\$h/etc/\$f; cmp -s -- \"\$f\" \"\$g\" || echo \"异 \$h \$f\"; done); (cd R18F\$h/$J; find bin overlay packages src -type f -not -path '*/migrations/*' -not -path '*/hardsys*' -not -path '*/node_modules/*' -not -path '*/vendor/wps/*' -not -path 'src/installer-service/bootstrap/*' | while IFS= read -r f; do [[ -e \"\$D/\$f\" ]] || echo \"多 \$h \$f\"; done); done" | tee /dev/stderr | wc -l | tr -d ' '; }
六() {   # 补验：改过的脚本。前提：新版已全部发完
  t 换上改过的脚本（业务代码不变，只换 x 里的脚本和校验单）; cp ~/.jdy2-r18-fake/prod/fe.tar ~/.jdy2-r18-fake/fe.keep; python3 假主机-包.py; mv ~/.jdy2-r18-fake/fe.keep ~/.jdy2-r18-fake/prod/fe.tar;   # 重新出包会清空 prod/，第五段取回的前端产物要留着给总核对用
  for h in 6 7 9 e; do tar czf - -C ~/.jdy2-r18-fake/prod/pk $(cd ~/.jdy2-r18-fake/prod/pk; ls *.sh *.php) sums | s "tar xzf - --no-same-owner -C $K/R18F$h/root/r18/x"; done
  t 查不了退款表时不许退 billing; ok $F receipt-back; s "mysql -e 'RENAME TABLE wrap_R18F_billing.refunds TO wrap_R18F_billing.refunds_x'"; no "查不出" $F rollback billing-service; s "mysql -e 'RENAME TABLE wrap_R18F_billing.refunds_x TO wrap_R18F_billing.refunds'"
  t 附件签名：只记录档; ok $F file-mode; ok $F link-probe
  t 只改配置文件、没写进服务，要查得出来; x 6 "echo JDY2_OSS_LINK_MODE=enforce >> /tmp/h/opt/jdy2/jdy2.conf"; no "三处不一致" $F file-mode; ok $F link-probe
  t 切拦截：去签名、改签名必须 403; ok $F file-mode-set link enforce; ok $F file-mode; is "去签名的附件" "$(f9 101/forms/a.png)" 403; t 切引用核对; ok $F file-mode-set refs enforce
  t 切回只记录; ok $F file-mode-set link log; ok $F file-mode-set refs log; is "去签名的附件" "$(f9 101/forms/a.png)" 200
  t 总核对; for v in final receipt-back; do ok $F $v; done
  t 只留 billing，其余整体回退; ok $F rollback-keep-billing; ng 200; same market-service newcube;   # 留 billing 时共用包和员工服务按设计也留新版（rollback.sh 开头的说明），不比 packages
  is "billing 留在新版的机器数" "$(s "cd $K; n=0; for h in 6 7 9; do diff -rq R18/ct/base/billing-service/app R18F\$h/$J/billing-service/app >/dev/null || n=\$((n+1)); done; echo \$n")" 3
  t 整体回退，和备份逐个比; ok $F rollback; same billing-service market-service newcube; is "和备份不同的文件" "$(back)" 0; is "回退后附件" "$(f9 101/forms/a.png)" 200
}
for p in "$@"; do $p; done; echo; echo "== 段 $*：不对 $bad 处"
