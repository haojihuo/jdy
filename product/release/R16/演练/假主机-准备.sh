# 在开发服务器上以 root 跑：只在 /srv/jdy-work/R16F{6,7,8,9,e} 里搭五台「假主机」。不碰 /opt/jdy2 和线上库。
set -euo pipefail; W=/srv/jdy-work; S=$W/R16/ct/base
. $W/R16/db.env
for h in 6 7 8 9 e; do H=$W/R16F$h; [[ -n "$h" && "$H" == /srv/jdy-work/R16F? ]]; rm -rf "${H:?}"; mkdir -p $H/{opt/jdy2,root,etc/cron.d,stub,io}; J=$H/opt/jdy2
  cat > $H/stub/_ <<'Q'
#!/bin/bash
n=${0##*/}; echo "$n $*" >> /tmp/h/stub.log
case $n in
  hostname) cat /tmp/h/ip;;
  runuser) while [[ $1 != -- ]]; do shift; done; shift; exec "$@";;
  curl) o=; u=; w=; while (($#)); do case $1 in -o) o=$2; shift;; -w) w=$2; shift;; -m) shift;; http*) u=$1;; esac; shift; done
    case $u in */assets/pin-*) f=/srv/jdy-work/R16Fe/opt/jdy2/vueweb/dist/assets/${u##*/}; [[ -f $f ]] || exit 22; cp "$f" "$o";; *) [[ -z $o || $o == /dev/null ]] || : > "$o"; [[ -z $w ]] || printf 200;; esac;;
  composer) if [[ -f /tmp/h/fail-composer ]]; then exit 1; fi; exec /usr/bin/env -i HOME=/tmp/h PATH=/usr/local/bin:/usr/bin:/bin COMPOSER_ALLOW_SUPERUSER=1 "$(PATH=/usr/local/bin:/usr/bin command -v composer)" "$@";;
  php) if [[ -s /tmp/h/fail-php && "$PWD $*" =~ $(cat /tmp/h/fail-php) ]]; then echo "（演练：故意失败）" >&2; exit 1; fi; exec /usr/bin/php "$@";;
  install) a=(); while (($#)); do case $1 in -o|-g) shift;; *) a+=("$1");; esac; shift; done; exec /usr/bin/install "${a[@]}";;
  systemctl) [[ $1 != is-active ]] || echo active;;
  *) exit 0;;
esac
Q
  chmod +x $H/stub/_; for n in hostname runuser curl php systemctl php-fpm8.3 chown chgrp setfacl nginx composer install; do ln -s _ $H/stub/$n; done
  case $h in 6) ip=172.16.0.6 r=app;; 7) ip=172.16.0.7 r=app;; 8) ip=172.16.0.8 r=db;; 9) ip=172.16.0.9 r=worker;; e) ip=172.16.0.5 r=edge;; esac; echo $ip > $H/ip
  printf 'JDY2_DB_PASS=fake\nJDY2_ENV=production\nJDY2_ROLES=%s\nJDY2_APP_HOSTS=172.16.0.6,172.16.0.7\nJDY2_WORKER_HOST=172.16.0.9\nJDY2_DB_HOST=172.16.0.8\nJDY2_EDGE_HOST=172.16.0.5\nJDY2_PUBLIC_BASE=https://jdy.jdyclouds.com\nJDY2_DOMAIN=jdy.jdyclouds.com\nJDY2_BIND_ADDR=%s\n' $r $ip > $J/jdy2.conf
  if [[ $h != 8 ]]; then for t in "vueweb $W/R16/vueweb/dist.new" "mobile-h5 $W/R16/h5out"; do read -r n s <<< "$t"; mkdir -p $J/$n; cp -a $s $J/$n/dist; (cd $J/$n/dist/assets; ls | sort | awk 'NR%60==7' | xargs rm -f); sed -i 's/index-[A-Za-z0-9_-]*\.js/index-OLDOLDOL.js/' $J/$n/dist/index.html; echo old > $J/$n/dist/assets/index-OLDOLDOL.js; done; fi
  if [[ $h == 8 ]]; then mkdir -p $J/bin; cat > $J/bin/backup.sh <<'Q'
D=/tmp/h/opt/jdy2/backup-daily/$(date +%Y%m%d-%H%M%S); mkdir -p $D; for d in $(cat /tmp/h/dbs); do printf -- 'CREATE TABLE `t1` (\n);\nCREATE TABLE `t2` (\n);\nINSERT INTO `t1` VALUES (1);\n-- Dump completed\n' | gzip > $D/$d.sql.gz; done; [[ ! -f /tmp/h/fail-backup ]] || printf 'CREATE TABLE `t1` (\n);\n-- Dump completed\n' | gzip > $D/jdy2_market.sql.gz; echo x | gzip > $D/mongo-a.archive.gz; echo x > $D/pg-a.dump; tar czf $D/conf.tar.gz -C /tmp/h ip; echo ok
Q
    echo jdy2_{billing,market,partner,installer,ops,newcube,newcube_ai,newcube_company,newcube_users,company_1} | tr ' ' '\n' > $H/dbs; rm $H/stub/mysql 2>/dev/null || true
    cat > $H/stub/mysql <<'Q'
#!/bin/bash
case "$*" in *schemata*) cat /tmp/h/dbs;; *information_schema.tables*) printf 't1\nt2\n';; *EXISTS*) echo t1;; *.migrations*) echo 1;; esac
Q
    printf '#!/bin/bash\necho "1; 1 TABLE DATA x"\n' > $H/stub/pg_restore; chmod +x $H/stub/{mysql,pg_restore}
  fi
  [[ $h == 6 || $h == 7 || $h == 9 ]] || continue
  for d in market billing installer partner ops ai; do cp -a $S/$d-service $J/; done; cp -a $S/packages $S/overlay $S/newcube $J/; cp -a $S/server $J/bin; cp -a $W/R16Flive/mobile-h5/. $J/mobile-h5/
  [[ $h == 9 ]] || (cd $J/overlay; ls patches.d | tail -3 | while read f; do echo '// 旧' >> patches.d/$f; done)     # 6、7 的 overlay 比线上实际旧
  mkdir -p $J/src; for d in market billing installer partner ops ai; do rsync -a --exclude vendor --exclude storage --exclude .env $S/$d-service $J/src/; done; cp -a $S/packages $S/overlay $J/src/; cp -a $S/server $J/src/server; cp -a $W/R16Flive/mobile-h5 $J/src/
  cp /etc/cron.d/jdy2-partner /etc/cron.d/jdy2-billing $H/etc/cron.d/
  sed -i '/在线付款补查/d; /billing-task.sh pay-sync/d' $H/etc/cron.d/jdy2-billing   # 开发服已经是新版，正式站还没有这一条
  [[ $h == 9 ]] || sed -i -E '/log-flush/! s/^([*0-9])/# jdy2-multihost：不在本机跑 \1/' $H/etc/cron.d/jdy2-*   # 应用机上的任务行都注释着
  find $J/bin $J/src/server $H/etc -type f -exec sed -i 's#/opt/jdy2#/tmp/h/opt/jdy2#g; s#/etc/cron\.d#/tmp/h/etc/cron.d#g' {} +
  for x in market:market billing:billing partner:partner ai:ai installer:installer ops:ops; do e=$J/${x%:*}-service/.env; cp $S/${x%:*}-service/.env.example $e; printf '\nAPP_KEY=base64:%s\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=wrap_R16_%s\nDB_USERNAME=%s\nDB_PASSWORD=%s\nCACHE_STORE=file\nQUEUE_CONNECTION=database\n' "$(echo ${x}0123456789012345678901234567890 | head -c 32 | base64)" ${x#*:} $DB_USERNAME $DB_PASSWORD > $e.add; grep -vE '^(APP_KEY|DB_[A-Z]+|CACHE_STORE|QUEUE_CONNECTION)=' $e > $e.n; cat $e.n $e.add > $e; rm -f $e.n $e.add; done
  for x in backend:gw services/company-service:company services/users-service:users services/forms-service:forms services/workflow-service:workflow; do e=$J/newcube/${x%:*}/.env; cp $J/newcube/${x%:*}/.env.example $e; grep -vE '^(APP_KEY|DB_[A-Z]+|CACHE_STORE)=' $e > $e.n; printf '\nAPP_KEY=base64:%s\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_DATABASE=wrap_R16_%s\nDB_USERNAME=%s\nDB_PASSWORD=%s\nCACHE_STORE=file\n' "$(echo 01234567890123456789012345678901 | head -c 32 | base64)" ${x#*:} $DB_USERNAME $DB_PASSWORD >> $e.n; mv $e.n $e; done
  rm -f $J/*/bootstrap/cache/*.php $J/newcube/backend/bootstrap/cache/*.php $J/newcube/services/*/bootstrap/cache/*.php
  if [[ $h == 9 ]]; then rsync -a --exclude node_modules --exclude 'dist*' $W/R16Flive/vueweb/ $J/vueweb/; ln -s $W/R16/vueweb/node_modules $J/vueweb/node_modules
    cat > $J/bin/05-frontend.sh <<'Q'
cd /tmp/h/opt/jdy2/vueweb; [[ ! -e dist.prev ]] || mv dist.prev /tmp/h/root/dp.$(date +%s%N); mv dist dist.prev; cp -a /srv/jdy-work/R16/vueweb/dist.new dist; echo JDY2_05_DONE
Q
    cat > $J/bin/29-mobile-h5.sh <<'Q'
cd /tmp/h/opt/jdy2/mobile-h5; [[ ! -e dist.old ]] || mv dist.old /tmp/h/root/do.$(date +%s%N); mv dist dist.old; cp -a /srv/jdy-work/R16/h5out dist
Q
  fi
done
cat > $W/R16F-run.sh <<'Q'
# R16F-run.sh <假主机> <编号>：在那台假主机里跑一条命令（jdy-safe-run，非 root）
h=$1; id=$2; H=/srv/jdy-work/R16F$h; cat > $H/io/$id.in; base64 -d > $H/io/$id.cmd <<< "$3"; if grep -q 'bash -s' $H/io/$id.cmd; then sed -i 's#/opt/jdy2#/tmp/h/opt/jdy2#g; s#/root/r16-20261216#/tmp/h/root/r16-20261216#g; s#/etc/cron\.d#/tmp/h/etc/cron.d#g' $H/io/$id.in; fi
exec jdy-safe-run R16F$h "ln -s $H /tmp/h; export PATH=/tmp/h/stub:\$PATH HOME=/tmp/h/root; cd /tmp/h/root; bash /tmp/h/io/$id.cmd < /tmp/h/io/$id.in; r=\$?; find /tmp/h/io -name '$id.*' -delete; exit \$r"
Q
for d in billing market partner ai company; do mysql -e "DROP DATABASE IF EXISTS \`wrap_R16_$d\`"; done; mysql < $W/R16/mig/schema.w.sql; mysql < $W/R16/mig/mig.w.sql; for d in gw users forms workflow installer ops; do mysql -e "CREATE DATABASE IF NOT EXISTS \`wrap_R16_$d\`"; done
du -sh $W/R16F? | tr '\n' ' '; echo 假主机就绪
