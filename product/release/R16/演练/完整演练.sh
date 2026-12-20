F=~/.jdy2-r16-fake/f; R=root@64.83.33.218; I=~/.jdy2-r16-fake/inject; G=~/.jdy2-r16-fake/prod/gate.txt; K=/srv/jdy-work; J=opt/jdy2
s() { ssh -o BatchMode=yes $R "$@"; }
t() { echo; echo "=== 场景：$*"; }
same() { s "cd $K; for h in 6 7 9; do n=\$(diff -rq R16/ct/base/$1 R16F\$h/opt/jdy2/$1 -x vendor -x storage -x cache -x .env -x '.phpunit*' -x tests -x Tests -x '*.md' -x migrations -x '.gitignore' 2>/dev/null | tee /tmp/r16same | wc -l); echo \"假\$h $1 和旧版不同 \$n 处\"; head -4 /tmp/r16same; done"; }
idx() { s "cd $K; for h in e 6 7; do echo \"假\$h \$(grep -ho 'index-[A-Za-z0-9_-]*\\.js' R16F\$h/$J/{vueweb,mobile-h5}/dist/index.html | tr '\n' ' ') \$(ls -d R16F\$h/$J/vueweb/dist* | xargs -n1 basename | tr '\n' ' ')\"; done"; }
s "jdy-safe-run R16F9 'ln -s $K/R16F9 /tmp/h; cd /tmp/h/opt/jdy2/ops-service; php artisan migrate --force --no-interaction 2>&1 | tail -1'"
echo "$(date +%s) 0" > $G
t 上传，7 号机传到一半断线; echo '7|cat > |执行后断线' > $I; $F upload
t 没备份就发; $F billing
t 备份文件缺数据，必须被查出来; s "touch $K/R16F8/fail-backup"; $F backup; s "rm -f $K/R16F8/fail-backup"
t 正常备份; $F backup
t 顺序错：先发 market; $F market
for x in migrate billing installer; do t "$x"; $F $x; done
t market 在第二台应用机起不来; s "echo 'market-service artisan route:list' > $K/R16F7/fail-php"; $F market; s "rm -f $K/R16F7/fail-php"
t 只退 market; $F rollback market-service; same market-service; t 再发 market; $F market
t partner 在第二台应用机起不来; s "echo 'partner-service artisan route:list' > $K/R16F7/fail-php"; $F partner; s "rm -f $K/R16F7/fail-php"
t 只退 partner; $F rollback partner-service; same partner-service; t 再发 partner; $F partner
for x in ops ai gateway; do t "$x"; $F $x; done
t 前端没切就总核对，必须不过; $F final
t 构建、取回、铺、切; $F fe-build; $F fe-log; $F check after; $F fe-pull; $F fe-stage; idx; $F fe-switch; idx
t 总核对; $F final
t 某台被人改了一个文件，总核对要查出来; s "echo '// x' >> $K/R16F7/$J/partner-service/app/Support/Clock.php; echo '//x' >> $K/R16F6/$J/custops-service/artisan 2>/dev/null"; $F final | grep -E '不符|不一致|不对|总核对|没过'; s "sed -i '\$d' $K/R16F7/$J/partner-service/app/Support/Clock.php"
t 只退前端再切回; $F fe-back; idx; $F fe-stage; $F fe-switch; idx
t 全部发完后单退 market、partner 再发回; $F rollback market-service partner-service; same market-service; same partner-service; $F market; $F partner; $F final | tail -3
t 整体回退; $F rollback; idx; for x in billing-service installer-service market-service partner-service ops-service ai-service newcube packages mobile-h5; do same $x; done
s "cd $K; for h in 6 7 9; do mkdir -p /tmp/r16e\$h; tar xzf R16F\$h/root/r16-20261216/bak/env.tgz -C /tmp/r16e\$h; (cd /tmp/r16e\$h; find . -type f | while read f; do cmp -s \$f $K/R16F\$h/$J/\$f || echo \"假\$h 配置没还原 \$f\"; done); diff <(cd $K/R16F\$h; tar xzOf root/r16-20261216/bak/cron.tgz | md5sum) <(cd $K/R16F\$h/etc; cat \$(tar tzf ../root/r16-20261216/bak/cron.tgz | grep -v /$) | md5sum) && echo 假\$h 定时任务还原; done; rm -rf /tmp/r16e6 /tmp/r16e7 /tmp/r16e9"
$F clean; echo DRILL5_DONE
