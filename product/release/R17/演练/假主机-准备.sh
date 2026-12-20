# 在开发服务器上以 root 跑：只在 /srv/jdy-work/R17F{6,7,8,9,e} 里搭五台「假主机」。不碰 /opt/jdy2 和线上库，不碰 R17/range-ready。
# 先把 R17F-src（live 的 mobile-h5、vueweb、旧消息中心补丁、假主机-web.sh）放好。只建新目录，已经有假主机就停，由人先清
set -euo pipefail; W=/srv/jdy-work; S=$W/R17/ct/base; L=$W/R17F-src; umask 077
for h in 6 7 8 9 e; do [[ ! -e $W/R17F$h ]] || { echo "$W/R17F$h 还在，先清理再搭"; exit 1; }; done
if [[ ! -f $W/R17F-db.env ]]; then p=$(openssl rand -hex 16); echo "DB_USERNAME=wrap_R17F DB_PASSWORD=$p" > $W/R17F-db.env; mysql -e "CREATE USER IF NOT EXISTS 'wrap_R17F'@'127.0.0.1' IDENTIFIED BY '$p'; CREATE USER IF NOT EXISTS 'wrap_R17F'@'localhost' IDENTIFIED BY '$p'; GRANT ALL ON \`wrap\\_R17\\_%\`.* TO 'wrap_R17F'@'127.0.0.1'; GRANT ALL ON \`wrap\\_R17\\_%\`.* TO 'wrap_R17F'@'localhost'"; fi
. $W/R17F-db.env; umask 022
SV="billing market partner docgen page custops log survey site weboffice"
# 消息中心：上游原文 + 旧补丁 = 正式站发布前的样子。只取仓库里提交过的内容，不复制线上的配置和密码
if [[ ! -d $L/crontab ]]; then mkdir $L/crontab; git -c safe.directory='*' -C /opt/jdy2/crontab archive HEAD | tar xf - -C $L/crontab; mv $L/crontab/configs/db.php.example $L/crontab/configs/db.php; fi
for h in 6 7 8 9 e; do H=$W/R17F$h; mkdir -p $H/{opt/jdy2/{run,ssl},root,etc/{cron.d,nginx/conf.d},stub,io}; J=$H/opt/jdy2; cp $L/假主机-web.sh $H/stub/web
  cat > $H/stub/_ <<'Q'
#!/bin/bash
n=${0##*/}; echo "$n $*" >> /tmp/h/stub.log
case $n in
  hostname) cat /tmp/h/ip;;
  runuser) while [[ $1 != -- ]]; do shift; done; shift; exec "$@";;
  nginx) m=$(cat /tmp/h/fail-nginx 2>/dev/null); { [[ $m != t ]] || ! grep -q S13-1 /tmp/h/etc/nginx/conf.d/jdy2-00-security.conf; } && [[ $m != T ]] || { echo "（演练：nginx -t 故意不过）"; exit 1; }; exec bash /tmp/h/stub/web test;;
  curl) a=("$@"); o=; u=; w=; while (($#)); do case $1 in -o) o=$2; shift;; -w) w=$2; shift;; -m|--resolve) shift;; http*) u=$1;; esac; shift; done
    case $u in */assets/pin-*) f=/srv/jdy-work/R17Fe/opt/jdy2/vueweb/dist/assets/${u##*/}; [[ -f $f ]] || exit 22; cp "$f" "$o";;
      http://127.0.0.1:5174/*) exec bash /tmp/h/stub/web get 5174 "${a[@]}";; http://127.0.0.1:9209/*) exec bash /tmp/h/stub/web get 9209 "${a[@]}";; https://jdy.jdyclouds.com/*) exec bash /tmp/h/stub/web get 443 "${a[@]}";;
      *:9217/*) if [[ -f /tmp/h/fail-crontab && -f /tmp/h/opt/jdy2/crontab/configs/jdy2_repeat.php ]]; then printf 500; else printf 401; fi;;
      *) [[ -z $o || $o == /dev/null ]] || : > "$o"; [[ -z $w ]] || printf 200;; esac;;
  composer) if [[ -f /tmp/h/fail-composer ]]; then exit 1; fi; exec /usr/bin/env -i HOME=/tmp/h PATH=/usr/local/bin:/usr/bin:/bin COMPOSER_ALLOW_SUPERUSER=1 "$(PATH=/usr/local/bin:/usr/bin command -v composer)" "$@";;
  php) if [[ -s /tmp/h/fail-php && "$PWD $*" =~ $(cat /tmp/h/fail-php) ]]; then echo "（演练：故意失败）" >&2; exit 1; fi; exec /usr/bin/php "$@";;
  install) a=(); while (($#)); do case $1 in -o|-g) shift;; *) a+=("$1");; esac; shift; done; exec /usr/bin/install "${a[@]}";;
  systemctl) case "$*" in is-active*) echo active;; "reload nginx") [[ "$(cat /tmp/h/fail-nginx 2>/dev/null)" == r ]] || bash /tmp/h/stub/web load;; esac;;
  *) exit 0;;
esac
Q
  chmod +x $H/stub/_; for n in hostname runuser curl php systemctl php-fpm8.3 chown chgrp setfacl nginx composer install; do ln -s _ $H/stub/$n; done
  case $h in 6) ip=172.16.0.6 r=app;; 7) ip=172.16.0.7 r=app;; 8) ip=172.16.0.8 r=db;; 9) ip=172.16.0.9 r=worker;; e) ip=172.16.0.5 r=edge;; esac; echo $ip > $H/ip
  printf 'JDY2_DB_PASS=fake\nJDY2_ENV=production\nJDY2_ROLES=%s\nJDY2_APP_HOSTS=172.16.0.6,172.16.0.7\nJDY2_WORKER_HOST=172.16.0.9\nJDY2_DB_HOST=172.16.0.8\nJDY2_EDGE_HOST=172.16.0.5\nJDY2_PUBLIC_BASE=https://jdy.jdyclouds.com\nJDY2_DOMAIN=jdy.jdyclouds.com\nJDY2_BIND_ADDR=%s\nJDY2_OSS_RAW_TOKEN=drill0drill0drill0drill0drill0dr\n' $r $ip > $J/jdy2.conf; touch $J/.cluster-secrets-imported
  [[ $h != e ]] || printf 'JDY2_SSL_CERT=/tmp/h/opt/jdy2/ssl/inner.crt\nJDY2_SSL_KEY=/tmp/h/opt/jdy2/ssl/inner.key\n' >> $J/jdy2.conf
  [[ -f $L/inner.crt ]] || openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 30 -subj /CN=jdy.jdyclouds.com -addext subjectAltName=DNS:jdy.jdyclouds.com -keyout $L/inner.key -out $L/inner.crt >/dev/null 2>&1; cp $L/inner.* $J/ssl/
  if [[ $h != 8 ]]; then for t in "vueweb $W/R17/vueweb/dist.new" "mobile-h5 $W/R17/h5out"; do read -r n s <<< "$t"; mkdir -p $J/$n $H/少的; cp -a $s $J/$n/dist; ls $J/$n/dist/assets | sort | awk 'NR%60==7' | while read -r f; do mv "$J/$n/dist/assets/$f" "$H/少的/"; done; sed -i 's/index-[A-Za-z0-9_-]*\.js/index-OLDOLDOL.js/' $J/$n/dist/index.html; echo old > $J/$n/dist/assets/index-OLDOLDOL.js; done; fi
  if [[ $h == 8 ]]; then mkdir -p $J/bin; cat > $J/bin/backup.sh <<'Q'
D=/tmp/h/opt/jdy2/backup-daily/$(date +%Y%m%d-%H%M%S); mkdir -p $D; for d in $(cat /tmp/h/dbs); do printf -- 'CREATE TABLE `t1` (\n);\nCREATE TABLE `t2` (\n);\nINSERT INTO `t1` VALUES (1);\n-- Dump completed\n' | gzip > $D/$d.sql.gz; done; [[ ! -f /tmp/h/fail-backup ]] || printf 'CREATE TABLE `t1` (\n);\n-- Dump completed\n' | gzip > $D/jdy2_billing.sql.gz; echo x | gzip > $D/mongo-a.archive.gz; echo x > $D/pg-a.dump; tar czf $D/conf.tar.gz -C /tmp/h ip; echo ok
Q
    printf 'jdy2_%s\n' billing market partner installer ops newcube newcube_ai newcube_company newcube_users newcube_oss weboffice company_1 > $H/dbs
    cat > $H/stub/mysql <<'Q'
#!/bin/bash
case "$*" in *schemata*) cat /tmp/h/dbs;; *information_schema.tables*) printf 't1\nt2\n';; *EXISTS*) echo t1;; *.migrations*) echo 1;; esac
Q
    printf '#!/bin/bash\necho "1; 1 TABLE DATA x"\n' > $H/stub/pg_restore; chmod +x $H/stub/{mysql,pg_restore}; continue
  fi
  cp -a $S/server $J/bin; [[ $h == e ]] || { mkdir -p $J/src; cp -a $S/server $J/src/server; }
  if [[ $h != e ]]; then
    for d in $SV installer; do rsync -a --exclude '/bootstrap/cache/*.php' $S/$d-service/ $J/$d-service/; done; cp -a $S/packages $S/overlay $J/; rsync -a --exclude '/*/bootstrap/cache/*.php' --exclude '/services/*/bootstrap/cache/*.php' $S/newcube/ $J/newcube/; cp -a $L/mobile-h5/. $J/mobile-h5/
    [[ $h == 9 ]] || (cd $J/overlay; ls patches.d | tail -3 | while read f; do echo '// 旧' >> patches.d/$f; done)     # 6、7 的 overlay 比线上实际旧
    for d in $SV; do rsync -a --exclude vendor --exclude storage --exclude .env $S/$d-service $J/src/; done; cp -a $S/packages $S/overlay $J/src/; cp -a $L/mobile-h5 $J/src/
    printf '* * * * * root /opt/jdy2/bin/partner-task.sh tick\n' > $H/etc/cron.d/jdy2-partner; printf '* * * * * root /opt/jdy2/bin/billing-task.sh pay-sync\n' > $H/etc/cron.d/jdy2-billing
    [[ $h == 9 ]] || sed -i -E 's/^([*0-9])/# jdy2-multihost：不在本机跑 \1/' $H/etc/cron.d/jdy2-*
  fi
  fx='s#/opt/jdy2#/tmp/h/opt/jdy2#g; s#/etc/cron\.d#/tmp/h/etc/cron.d#g; s#/etc/nginx/conf\.d#/tmp/h/etc/nginx/conf.d#g'
  for t in $J/bin $J/src/server $H/etc; do [[ ! -d $t ]] || find $t -type f -exec sed -i "$fx" {} +; done
  for f in market mobile; do sed "$fx" /etc/nginx/conf.d/jdy2-$f-front.inc > $H/etc/nginx/conf.d/jdy2-$f-front.inc; done
  [[ $h != 9 ]] || sed "$fx" /etc/nginx/conf.d/jdy2-page-front.inc > $H/etc/nginx/conf.d/jdy2-page-front.inc
  if [[ $h != e ]]; then
    mkenv() { local e=$1 d=$2 x0; x0=$(dirname $e)/.env.example; [[ -f $x0 ]] || x0=/opt/jdy2/${x0#$J/}; [[ -f $x0 ]] || x0=/dev/null; grep -vE '^(APP_KEY|DB_[A-Z]+|CACHE_STORE|QUEUE_CONNECTION|SESSION_DRIVER)=' $x0 > $e.n || true; printf '\nAPP_KEY=base64:%s\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=wrap_R17_%s\nDB_USERNAME=%s\nDB_PASSWORD=%s\nCACHE_STORE=file\nSESSION_DRIVER=file\nQUEUE_CONNECTION=database\nOSS_RAW_TOKEN=drill0drill0drill0drill0drill0dr\n' "$(echo 01234567890123456789012345678901 | head -c 32 | base64)" $d $DB_USERNAME $DB_PASSWORD >> $e.n; mv $e.n $e; }
    for x in $SV; do mkenv $J/$x-service/.env $x; done; mkenv $J/newcube/backend/.env gw; for x in company users forms workflow print rules oss; do mkenv $J/newcube/services/$x-service/.env $x; done
  fi
  [[ $h == e ]] || ln -sfn /tmp/h/opt/jdy2/newcube/services/oss-service/storage/app/public $J/newcube/services/oss-service/public/storage
  if [[ $h == 9 ]]; then rsync -a --exclude node_modules --exclude 'dist*' $L/vueweb/ $J/vueweb/; ln -s $W/R17/vueweb/node_modules $J/vueweb/node_modules; cp -a $L/crontab $J/crontab
    printf 'cd /tmp/h/opt/jdy2/vueweb; [[ ! -e dist.prev ]] || mv dist.prev /tmp/h/root/dp.$(date +%%s%%N); mv dist dist.prev; cp -a /srv/jdy-work/R17/vueweb/dist.new dist\n' > $J/bin/05-frontend.sh
    printf 'cd /tmp/h/opt/jdy2/mobile-h5; [[ ! -e dist.old ]] || mv dist.old /tmp/h/root/do.$(date +%%s%%N); mv dist dist.old; cp -a /srv/jdy-work/R17/h5out dist\n' > $J/bin/29-mobile-h5.sh
  fi
done
cat > $W/R17F-run.sh <<'Q'
# R17F-run.sh <假主机> <编号>：在那台假主机里跑一条命令（jdy-safe-run，非 root）
h=$1; id=$2; H=/srv/jdy-work/R17F$h; [[ $h =~ ^[6789e]$ ]] || exit 97; cat > $H/io/$id.in; base64 -d > $H/io/$id.cmd <<< "$3"; if grep -q 'bash -s' $H/io/$id.cmd; then sed -i 's#/opt/jdy2#/tmp/h/opt/jdy2#g; s#/root/r17#/tmp/h/root/r17#g; s#/etc/cron\.d#/tmp/h/etc/cron.d#g; s#/etc/nginx/conf\.d#/tmp/h/etc/nginx/conf.d#g' $H/io/$id.in; fi
JDY_MEM=4G exec jdy-safe-run R17F$h "ln -s $H /tmp/h; export PATH=/tmp/h/stub:\$PATH HOME=/tmp/h/root; cd /tmp/h/root; bash /tmp/h/io/$id.cmd < /tmp/h/io/$id.in; exit \$?"
Q
# 第三方依赖换成指向只读副本的软链：jdy-safe-run 每次都要把目录里所有文件改一遍属主，文件太多会拖慢整台机器
for h in 6 7 9; do J=$W/R17F$h/opt/jdy2; for v in $(cd $J; ls -d *-service/vendor newcube/backend/vendor newcube/services/*/vendor); do for o in $J/$v/*/; do o=${o%/}; n=${o##*/}; [[ -L $o || $n == composer || $n == bin || $n == jdy2 || $n == newcube || ! -d $S/$v/$n ]] && continue; [[ -z $(find $o -maxdepth 1 -type l | head -1) ]] || continue; mkdir -p $L/旧依赖/$h/$v; mv $o $L/旧依赖/$h/$v/$n; ln -s $S/$v/$n $o; done; done; done
for d in $SV gw company users forms workflow print rules oss; do mysql -e "CREATE DATABASE IF NOT EXISTS \`wrap_R17_$d\` CHARACTER SET utf8mb4"; done
x() { bash $W/R17F-run.sh "$1" "$RANDOM$RANDOM" "$(base64 -w0 <<< "$2")" </dev/null; }
x 9 'cd /tmp/h/opt/jdy2; php bin/crontab-patches/apply-patches.php crontab | tail -1; for d in billing-service weboffice-service newcube/services/oss-service newcube/services/users-service; do echo "$d $(cd $d; php artisan migrate --force --no-interaction 2>&1 | tail -2 | tr "\n" " ")"; done'
for h in 6 7 9 e; do x $h 'mkdir /tmp/jdy2-n /tmp/jdy2-f; N=/tmp/h/etc/nginx/conf.d; cp $N/* /tmp/jdy2-n/; JDY2_RENDER_ONLY=1 JDY2_NGX_DIR=/tmp/jdy2-n JDY2_FPM_DIR=/tmp/jdy2-f bash /tmp/h/opt/jdy2/bin/04-fpm-nginx.sh > /tmp/r.log 2>&1 || tail -5 /tmp/r.log; sed -i "s#/tmp/jdy2-n#$N#g" /tmp/jdy2-n/*; cp /tmp/jdy2-n/* $N/; nginx -t 2>&1 | tail -2; systemctl reload nginx; echo "$(hostname) 配置 $(ls $N | wc -l) 个，探针 $(curl -s -k -o /dev/null -w "%{http_code}" "$([[ $(hostname) == 172.16.0.5 ]] && echo https://jdy.jdyclouds.com || echo http://127.0.0.1:5174)/r17;b")"'; done
du -sh $W/R17F? | tr '\n' ' '; echo 假主机就绪
