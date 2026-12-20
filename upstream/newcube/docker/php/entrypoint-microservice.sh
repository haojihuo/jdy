#!/bin/sh
set -e
cd /var/www/html

if [ -f artisan ]; then
  php artisan config:cache 2>/dev/null || true
  if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force
  fi
  # local 磁盘 URL 依赖 public/storage → storage/app/public 软链
  php artisan storage:link 2>/dev/null || true
  if [ "${NACOS_REGISTER_ENABLED:-true}" = "true" ]; then
    php artisan nacos:register 2>/dev/null || true
    (
      while true; do
        php artisan nacos:heartbeat 2>/dev/null || true
        sleep 5
      done
    ) &
  fi
fi

exec php-fpm -F
