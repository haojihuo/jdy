# 写死系统运行时镜像：localhost/jdy2-hs-runtime:php8.3
# 只装运行需要的扩展；代码不打进镜像，部署时把装配好的工作区只读挂到 /app。
# 容器 --network none（只有 loopback）：对外全部走 bind-mount 的 unix socket ——
#   入口 /run/hs/web/app.sock（socat → 127.0.0.1:8080，宿主 nginx 反代它）
#   平台 /run/hs/gw/gateway.sock、数据库 /run/hs/db/mysql.sock
# 构建：podman build -t localhost/jdy2-hs-runtime:php8.3 -f Dockerfile .   （在 jdy2-hs 用户下，rootless）
FROM docker.io/library/php:8.3-cli-alpine

RUN set -eux; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers; \
    apk add --no-cache tzdata icu-libs libzip socat; \
    apk add --no-cache --virtual .build-icu icu-dev libzip-dev; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath pcntl opcache intl zip; \
    apk del .build-deps .build-icu; \
    cp /usr/share/zoneinfo/Asia/Shanghai /etc/localtime; echo Asia/Shanghai > /etc/timezone; \
    { \
      echo 'opcache.enable=1'; echo 'opcache.enable_cli=1'; echo 'opcache.memory_consumption=96'; \
      echo 'opcache.validate_timestamps=0'; echo 'opcache.max_accelerated_files=20000'; \
      echo 'memory_limit=256M'; echo 'expose_php=Off'; echo 'display_errors=Off'; echo 'log_errors=On'; \
      echo 'date.timezone=Asia/Shanghai'; echo 'upload_max_filesize=20M'; echo 'post_max_size=22M'; \
      echo 'disable_functions=exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,putenv,dl'; \
    } > /usr/local/etc/php/conf.d/zz-hardsys.ini

COPY entrypoint.sh /usr/local/bin/hs-entrypoint
# sed 去 CR：源文件可能从 Windows 开发机推上来带 CRLF，shebang 带 \r 会让 exec 报 No such file or directory
RUN sed -i 's/\r$//' /usr/local/bin/hs-entrypoint; chmod 0755 /usr/local/bin/hs-entrypoint; adduser -D -u 10001 -h /app -s /sbin/nologin hs

USER 10001
WORKDIR /app
EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/hs-entrypoint"]
