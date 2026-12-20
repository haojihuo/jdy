# 五台假主机的发布和回退演练。前提：假主机-准备.sh 已跑完、假主机-包.py 已出包。分段：bash 完整演练.sh 一|二|二乙|三|四|五
F=~/.jdy2-r17-fake/f; R=root@64.83.33.218; I=~/.jdy2-r17-fake/inject; G=~/.jdy2-r17-fake/prod/gate.txt; K=/srv/jdy-work; J=opt/jdy2; bad=0
s() { ssh -o BatchMode=yes -o ControlMaster=auto -o ControlPath=/tmp/r17f-%r -o ControlPersist=120 $R "$@"; }
x() { s "bash $K/R17F-run.sh $1 $RANDOM$RANDOM $(base64 <<< "$2" | tr -d '\n')" </dev/null; }
t() { echo; echo "=== 场景：$*"; }
ok() { "$@"; local r=$?; [[ $r == 0 ]] && echo ">> 通过（应成功，成功了）" || { echo ">> 不对：应成功，实际退出 $r"; bad=$((bad+1)); }; }
no() { local w=$1 o r; shift; o=$("$@" 2>&1); r=$?; echo "$o"; if [[ $r != 0 ]] && grep -q -- "$w" <<< "$o"; then echo ">> 通过（应拦下，拦下了：$w）"; else echo ">> 不对：应拦下并提示「$w」，实际退出 $r"; bad=$((bad+1)); fi; }
is() { [[ "$2" == "$3" ]] && echo ">> 通过：$1 = $3" || { echo ">> 不对：$1 应为 $3，实际 $2"; bad=$((bad+1)); }; }
inj() { s "printf '%s' '$3' > $K/R17F$1/fail-$2"; }; uninj() { s "find $K/R17F$1 -maxdepth 1 -name 'fail-$2' -delete"; }
same() { local d o; for d in "$@"; do o=$(s "cd $K; for h in 6 7 9; do diff -rq R17/ct/base/$d R17F\$h/$J/$d -x vendor -x storage -x cache -x .env -x '.phpunit*' -x tests -x Tests -x '*.md' -x migrations -x '.gitignore' -x phpunit.xml 2>/dev/null | while IFS= read -r l; do [[ \$l == 'Only in '* ]] && { q=\${l#Only in }; q=\${q/: //}; [[ ! -d \$q || -n \$(find \"\$q\" -type f | head -1) ]] || continue; }; echo \"\$l\"; done | sed \"s/^/假\$h /\"; done"); is "$d 三台和旧版不同" "$(grep -c . <<< "$o")" 0; [[ -z $o ]] || head -5 <<< "$o"; done; }
ng() { local h w; for h in e 6 7 9; do w=$(x $h 'curl -s -k -o /dev/null -w "%{http_code}" "$([[ $(hostname) == 172.16.0.5 ]] && echo https://jdy.jdyclouds.com || echo http://127.0.0.1:5174)/r17;b"'); is "假$h 正在用的 nginx" "$w" "$([[ $h$1 == e200 ]] && echo 502 || echo $1)"; done; }   # 分号地址：旧 200，新 404。假入口机的上游故意不通，旧配置回 502
f9() { x 6 "curl -s -o /dev/null -w '%{http_code}' 'http://127.0.0.1:9209/storage/$1'"; }
db() { s "mysql -N -B $1 -e \"SET SESSION sql_mode=''; $2\""; }
hash() { s "cd $K; for h in 6 7 9 e; do [[ \$h == e ]] && d='$J/bin etc' || d='$J/bin $J/overlay $J/packages $J/src etc'; (cd R17F\$h; find \$d $J/jdy2.conf \$(find $J -maxdepth 4 -name .env -not -path '$J/src/*') -type f -exec md5sum {} + | sort -k2 | md5sum | cut -c1-12); done | tr '\n' ' '"; }
一() {
  hash > ~/.jdy2-r17-fake/h0; echo "发布前指纹 $(cat ~/.jdy2-r17-fake/h0)"
  t 回单和图片的原始样子; x 6 'cd /tmp/h/opt/jdy2/newcube/services/oss-service/storage/app/public; mkdir -p 101/billing-receipt/2026 101/forms; for i in 1 2 3; do printf "receipt$i" > 101/billing-receipt/2026/r$i.png; done; printf pic > 101/forms/a.png'
  db wrap_R17_oss "INSERT INTO oss_files (enterprise_id,biz_domain,driver,bucket,object_key,origin_filename) VALUES (101,'billing-receipt','local','public','101/billing-receipt/2026/r1.png','r1.png'),(101,'billing-receipt','local','public','101/billing-receipt/2026/r2.png','r2.png'),(101,'billing-receipt','local','public','101/billing-receipt/2026/r3.png','r3.png'),(101,'forms','local','public','101/forms/a.png','a.png')"
  is "旧版附件" "$(f9 101/forms/a.png)" 200; is "旧版回单公开可读" "$(f9 101/billing-receipt/2026/r1.png)" 200
  t 上传，7 号机传到一半断线; echo '7|cat > |执行后断线' > $I; ok $F upload
  t 没备份就发; no 先跑 $F billing
  t 库备份缺数据，要被查出来; inj 8 backup 1; no 库备份失败 $F backup; uninj 8 backup; t 正常备份; ok $F backup
  t 没迁移就发; no "先跑 migrate" $F billing
  t 线上 nginx 被人手改过; x 7 'cp -p /tmp/h/etc/nginx/conf.d/jdy2-front.conf /tmp/h/fr; echo "# 手改" >> /tmp/h/etc/nginx/conf.d/jdy2-front.conf'; no 手改过 $F nginx-prep; x 7 'cp -p /tmp/h/fr /tmp/h/etc/nginx/conf.d/jdy2-front.conf'; t nginx 核对; ok $F nginx-prep
  t 迁移断线重连; echo '9|migrate.sh|执行后断线' > $I; ok $F migrate
  t 有待审的按订单退款，关口不过; db wrap_R17_billing "INSERT INTO refunds (id,refund_no,company_id,order_no,status,amount_cents) VALUES (9001,'D9001',101,'O1','PENDING',100)"; ok $F gate; no 待审的按订单退款 $F billing
  db wrap_R17_billing "DELETE FROM refunds WHERE id=9001"; ok $F gate
  t 顺序错：先发 market; no "先发前面的服务" $F market
  t billing; ok $F billing
}
二() {
  t market 在第二台应用机起不来; inj 7 php 'market-service artisan route:list'; no "market 在 7 号机失败" $F market; uninj 7 php
  t 只退 market; ok $F rollback market-service; same market-service; t 再发 market; ok $F market
  for v in partner docgen; do t $v; ok $F $v; done
}
二乙() {
  for v in page custops log survey; do t $v; ok $F $v; done
  t 网关没发就发 weboffice; no "nginx 还没全部换新" $F weboffice
  t 旧 oss 代码时直接换 nginx，必须拒绝; no "还不是新版" $F nginx; ng 200
  t 单退 oss 一个，必须拒绝; no "要一起退" $F rollback newcube/services/oss-service
  t 网关在第二台应用机起不来，nginx 不能跟着换; inj 7 php 'oss-service artisan route:list'; no "gateway 在 7 号机失败" $F gateway; uninj 7 php; ng 200
  t 退网关这一组; ok $F rollback newcube; same newcube
}
三() {
  t "oss 和 nginx 同发：6 号机 nginx -t 不过，入口机已换的也要换回"; inj 6 nginx t; no "已全部换回旧版" $F gateway; uninj 6 nginx; ng 200; is "新代码配旧 nginx，附件" "$(f9 101/forms/a.png)" 200
  t "nginx 程序本身坏了，连旧配置也校验不过：要停下来喊人"; inj 6 nginx T; no "还有机器没换回" $F nginx; uninj 6 nginx; ok $F nginx-back; ng 200
  t 7 号机重载没生效（命令成功但还是旧配置）; inj 7 nginx r; no "已全部换回旧版" $F nginx; uninj 7 nginx; ng 200
  t 换 nginx 途中 9 号机断线重连; echo '9|nginx.sh go|执行后断线' > $I; ok $F nginx; ng 404
  is "新代码配新 nginx，附件" "$(f9 101/forms/a.png)" 200; is "没签名的回单" "$(f9 101/billing-receipt/2026/r1.png)" 403; is "上传目录里的脚本" "$(f9 101/forms/x.php)" 404
  t "绕过总入口直接在一台机上退 oss"; no "先退 nginx" x 6 'bash /tmp/h/root/r17/x/rollback.sh newcube'
  t 同退：退网关这一组，nginx 自动先退; ok $F rollback newcube; ng 200; same newcube; is "同退后附件" "$(f9 101/forms/a.png)" 200; is "同退后 04 脚本" "$(s "cd $K; for h in 6 7 9 e; do cmp -s <(sed 's#/tmp/h/#/#g' R17F\$h/$J/bin/04-fpm-nginx.sh) R17/ct/base/server/04-fpm-nginx.sh || echo \$h; done")" ""
  t 同发：一次成功; ok $F gateway; ng 404; for v in weboffice site; do t $v; ok $F $v; done
  ok $F where
}
四() {
  t 前端没切就总核对，必须不过; no "没过" $F final
  t 前端构建、取回、铺、切; ok $F fe-build; ok $F check after; ok $F fe-pull; ok $F fe-stage; ok $F fe-switch
  t 有回单没编号，不许搬; db wrap_R17_billing "INSERT INTO recharges (id,recharge_no,company_id,receipt_url) VALUES (9001,'C9001',101,'/storage/101/billing-receipt/2026/r1.png')"; no "没有文件编号" $F receipt; db wrap_R17_billing "DELETE FROM recharges WHERE id=9001"
  t 回单清点; ok $F receipt-count; t 搬到一半磁盘上少一张; x 6 'cd /tmp/h/opt/jdy2/newcube/services/oss-service/storage/app/public/101/billing-receipt/2026; mv r2.png /tmp/h/r2'; no "没搬成" $F receipt; x 6 'mv /tmp/h/r2 /tmp/h/opt/jdy2/newcube/services/oss-service/storage/app/public/101/billing-receipt/2026/r2.png'; t 补回来接着搬; ok $F receipt
  is "公开目录剩下的回单" "$(s "find $K/R17F6/$J/newcube/services/oss-service/storage/app/public -path '*billing-receipt*' -type f | wc -l" | tr -d ' ')" 0; is "旧回单地址" "$(f9 101/billing-receipt/2026/r1.png)" 404
  t 回单已搬，退 nginx、退网关、整体回退都要先停; no receipt-back $F nginx-back; no receipt-back $F rollback newcube; no receipt-back $F rollback; ng 404
  t 搬回去再搬; ok $F receipt-back; is "搬回后公开目录的回单" "$(s "find $K/R17F6/$J/newcube/services/oss-service/storage/app/public -path '*billing-receipt*' -type f | wc -l" | tr -d ' ')" 3; ok $F receipt
  t 消息中心核对; ok $F crontab-check; t 换完不正常，自动换回; inj 9 crontab 1; no "没换成" $F crontab; uninj 9 crontab; is "消息中心有没有残留新文件" "$(s "ls $K/R17F9/$J/crontab/configs | grep -c repeat")" 0
  t 消息中心被人手改过锚点; x 9 'cd /tmp/h/opt/jdy2/crontab; cp -p sendcompanymessage.php /tmp/h/scm; printf "<?php\n" > sendcompanymessage.php'; no "补丁对不上" $F crontab; x 9 'cp -p /tmp/h/scm /tmp/h/opt/jdy2/crontab/sendcompanymessage.php'
  t 消息中心换新; ok $F crontab; ok $F crontab; t 退回再换新; ok $F crontab-back; is "退回后和旧版不同的文件" "$(s "cd $K; mkdir -p R17F-src/ctchk; diff -rq R17F-src/ctold R17F9/$J/crontab 2>/dev/null | wc -l" | tr -d ' ')" 0; ok $F crontab
  t 总核对; ok $F final
}
五() {
  t 有订单退款成功，billing 不能退; db wrap_R17_billing "INSERT INTO refunds (id,refund_no,kind,company_id,order_no,status,amount_cents) VALUES (9002,'D9002','ORDER',101,'O2','APPROVED',100),(9003,'D9003','ORDER',101,'O3','PENDING',100)"; ok $F receipt-back
  h1=$(hash); no "billing 不能退旧代码" $F rollback billing-service; no "billing 不能退旧代码" $F rollback; is "被拦下后什么都没动" "$(hash)" "$h1"; ng 404
  t 绕过总入口直接在一台机上退 billing; no "什么都没动" x 7 'bash /tmp/h/root/r17/x/rollback.sh billing-service'
  t 查不了库时也不许退; s "mysql -e 'RENAME TABLE wrap_R17_billing.refunds TO wrap_R17_billing.refunds_x'"; no "查不出" $F rollback billing-service; s "mysql -e 'RENAME TABLE wrap_R17_billing.refunds_x TO wrap_R17_billing.refunds'"
  t 只留 billing，其余整体回退; ok $F rollback-keep-billing; ng 200; same market-service partner-service docgen-service page-service custops-service log-service survey-service site-service weboffice-service newcube packages mobile-h5; is "billing 留在新版的机器数" "$(s "cd $K; n=0; for h in 6 7 9; do diff -rq R17/ct/base/billing-service/app R17F\$h/$J/billing-service/app >/dev/null || n=\$((n+1)); done; echo \$n")" 3
  t 退款单都处理掉之后整体回退; db wrap_R17_billing "DELETE FROM refunds WHERE id IN (9002,9003)"; ok $F rollback; same billing-service market-service newcube
  is "脚本、配置、定时任务、nginx 全部回到发布前" "$(hash)" "$(cat ~/.jdy2-r17-fake/h0)"; is "回退后附件" "$(f9 101/forms/a.png)" 200; is "回退后回单" "$(f9 101/billing-receipt/2026/r1.png)" 200
  t 换上改过的发布脚本重新上传; python3 假主机-包.py; ok $F upload; ok $F nginx-prep
  t 旧 oss 代码时直接换 nginx，入口机也不许动; no "什么都没动" $F nginx; ng 200
  t 回退后重新发一遍; ok $F gate; for v in billing market partner docgen page custops log survey; do ok $F $v; done
  t 6 号机新配置校验不过，自动换回; inj 6 nginx t; no "已全部换回旧版" $F gateway; uninj 6 nginx; ng 200; is "新代码配旧 nginx，附件" "$(f9 101/forms/a.png)" 200
  t nginx 程序本身坏了，连旧配置也校验不过：停下来喊人; inj 6 nginx T; no "还有机器没换回" $F nginx; uninj 6 nginx; ok $F nginx-back; ng 200; ok $F nginx; ng 404
  for v in weboffice site fe-build fe-pull fe-stage fe-switch receipt crontab final clean; do ok $F $v; done
}
back() { s "cd $K; for h in 6 7 9; do D=\$(mktemp -d $K/R17F-src/bk.XXXXXX); for f in dirs env cron; do tar xzf R17F\$h/root/r17/bak/\$f.tgz -C \$D; done; (cd \$D; find . -type f -print0 | while IFS= read -r -d '' f; do g=$K/R17F\$h/$J/\$f; [[ \$f != ./cron.d/* ]] || g=$K/R17F\$h/etc/\$f; cmp -s -- \"\$f\" \"\$g\" || echo \"异 \$h \$f\"; done); (cd R17F\$h/$J; find bin overlay packages src -type f -not -path '*/migrations/*' | while IFS= read -r f; do [[ -e \"\$D/\$f\" ]] || echo \"多 \$h \$f\"; done); done" | tee /dev/stderr | wc -l | tr -d ' '; }
六() {   # 补验：改过的脚本。前提：新版已全部发完
  t 换上改过的脚本（业务代码不变，只换 x 里的脚本和校验单）; python3 假主机-包.py; for h in 6 7 9 e; do tar czf - -C ~/.jdy2-r17-fake/prod/pk $(cd ~/.jdy2-r17-fake/prod/pk; ls *.sh *.php) sums | s "tar xzf - --no-same-owner -C $K/R17F$h/root/r17/x"; done
  t 查不了退款表时不许退 billing; ok $F receipt-back; s "mysql -e 'RENAME TABLE wrap_R17_billing.refunds TO wrap_R17_billing.refunds_x'"; no "查不出" $F rollback billing-service; s "mysql -e 'RENAME TABLE wrap_R17_billing.refunds_x TO wrap_R17_billing.refunds'"
  t 附件签名：只记录档; ok $F file-mode; ok $F link-probe
  t 只改配置文件、没写进服务，要查得出来; x 6 "echo JDY2_OSS_LINK_MODE=enforce >> /tmp/h/opt/jdy2/jdy2.conf"; no "三处不一致" $F file-mode; ok $F link-probe
  t 切拦截：去签名、改签名必须 403; ok $F file-mode-set link enforce; ok $F file-mode; is "去签名的附件" "$(f9 101/forms/a.png)" 403; t 切引用核对; ok $F file-mode-set refs enforce
  t 切回只记录; ok $F file-mode-set link log; ok $F file-mode-set refs log; is "去签名的附件" "$(f9 101/forms/a.png)" 200
  t 总核对; for v in fe-build fe-pull fe-stage fe-switch receipt crontab final receipt-back; do ok $F $v; done
  t 只留 billing，其余整体回退; ok $F rollback-keep-billing; ng 200; same market-service newcube packages; is "billing 留在新版的机器数" "$(s "cd $K; n=0; for h in 6 7 9; do diff -rq R17/ct/base/billing-service/app R17F\$h/$J/billing-service/app >/dev/null || n=\$((n+1)); done; echo \$n")" 3
  t 整体回退，和备份逐个比; ok $F rollback; same billing-service market-service newcube; is "和备份不同的文件" "$(back)" 0; is "回退后附件" "$(f9 101/forms/a.png)" 200
}
for p in "$@"; do $p; done; echo; echo "== 段 $*：不对 $bad 处"
