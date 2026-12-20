#!/bin/bash
# 放在每台假主机的 stub/ 里。load：把现在的 nginx 配置当作「已重载」记下来；test：真的 nginx -t；get <端口> curl参数…：用已重载的那份起真 nginx 和真 php，问一次就停。
# 端口一律换成本目录下的 socket，往别的服务转发的地址一律换成不通的端口：不会碰到开发服务器上正在跑的服务。
H=/tmp/h; mkdir -p $H/s $H/log $H/run/php-fpm $H/ngt $H/ngx
conv() { D=$H/ngx/$1; [[ ! -e $D ]] || mv "$D" "$D.$(date +%s%N)"; mkdir -p "$D/conf.d"; cp $H/etc/nginx/conf.d/jdy2-* "$D/conf.d/"; ln -s /etc/nginx/{fastcgi_params,fastcgi.conf,proxy_params,mime.types} "$D/"
  sed -i -E "s#proxy_pass http://(127\.0\.0\.1|172\.16\.0\.6):9209;#proxy_pass http://unix:$H/s/9209.sock;#; s#\\\$host:\\\$server_port#\$host:5174#" "$D"/conf.d/jdy2-front.conf   # 前端站转给 oss 的那一段是真的通，才能从前端站验附件签名
  sed -i -E "s#$H/etc/nginx/conf\.d#$D/conf.d#g; s#/run/php-fpm/#$H/run/php-fpm/#g; s#/var/log/nginx#$H/log#g; /^\s*listen (\[::\]|172\.16\.)/d; s#^(\s*)listen (127\.0\.0\.1:)?([0-9]+)#\1listen unix:$H/s/\3.sock#; /set_real_ip_from/! s#(127\.0\.0\.1|172\.16\.0\.[0-9]+):[0-9]+#127.0.0.1:9#g; /^\s*server /s#(172\.16\.0\.[0-9]+);#127.0.0.1:9;#" "$D"/conf.d/jdy2-*
  sed -E "s#^user .*##; s#^include /etc/nginx/modules-enabled.*##; s#^pid .*#pid $D/pid;#; s#^worker_processes.*#worker_processes 1;#; s#/var/log/nginx#$H/log#g; s#include /etc/nginx/conf\.d/\*\.conf;#include $D/conf.d/*.conf; client_body_temp_path $H/ngt/a; proxy_temp_path $H/ngt/b; fastcgi_temp_path $H/ngt/c; uwsgi_temp_path $H/ngt/d; scgi_temp_path $H/ngt/e;#" /etc/nginx/nginx.conf > "$D/nginx.conf"; }
case $1 in
  test) conv try; exec /usr/sbin/nginx -e $H/log/t.log -t -c $H/ngx/try/nginx.conf;;
  load) conv on;;
  get) p=$2; shift 2; mv -f $H/s/*.sock $H/run/php-fpm/*.sock $H/ngt/ 2>/dev/null
    printf '[global]\nerror_log=%s/log/fpm.log\n[oss]\nlisten=%s/run/php-fpm/jdy2-oss.sock\npm=static\npm.max_children=2\nclear_env=no\n' $H $H > $H/fpm.conf; /usr/sbin/php-fpm8.3 -F -y $H/fpm.conf >/dev/null 2>&1 & a=$!
    /usr/sbin/nginx -e $H/log/e.log -c $H/ngx/on/nginx.conf -g 'daemon off;' >/dev/null 2>&1 & b=$!
    for i in $(seq 50); do [[ -S $H/s/$p.sock && -S $H/run/php-fpm/jdy2-oss.sock ]] && break; sleep 0.1; done
    /usr/bin/curl --unix-socket $H/s/$p.sock "$@"; r=$?; kill $a $b; wait 2>/dev/null; exit $r;;
esac
