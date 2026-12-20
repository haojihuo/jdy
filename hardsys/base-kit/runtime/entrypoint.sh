#!/bin/sh
# 写死系统容器入口（ai-locked）。/app 只读（工作区），/app/storage 与 /tmp 是 tmpfs。
# 容器没有网络（--network none，只有 loopback）：php -S 听 127.0.0.1:$HS_PORT，
# socat 把 bind-mount 进来的 unix socket（宿主 nginx 反代的目标）转到它。
set -eu

APP=/app
STORAGE="${HS_STORAGE_PATH:-/app/storage}"
PORT="${HS_PORT:-8080}"
SOCK="${HS_SOCKET:-/run/hs/web/app.sock}"

mkdir -p "$STORAGE/app" "$STORAGE/framework/cache/data" "$STORAGE/framework/sessions" "$STORAGE/framework/views" "$STORAGE/logs"
cd "$APP"

# 等数据库中继就绪（宿主 systemd socket 激活，首次连接会拉起代理）
i=0
until php -r 'new PDO("mysql:unix_socket=".getenv("DB_SOCKET").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]);' 2>/dev/null; do
  i=$((i+1))
  if [ "$i" -ge 20 ]; then echo "[hs] database not reachable via ${DB_SOCKET:-?}" >&2; exit 1; fi
  sleep 1
done

echo "[hs] migrate"
php artisan migrate --force --no-interaction

if [ "${HS_SCHEDULE:-0}" = "1" ]; then
  echo "[hs] schedule:work"
  php artisan schedule:work &
fi

export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}"
echo "[hs] php -S 127.0.0.1:$PORT (workers=$PHP_CLI_SERVER_WORKERS) base=${HS_BASE_PATH:-/}"
php -S "127.0.0.1:$PORT" -t public server.php &
PHP_PID=$!

# 等 php 起来再暴露 socket，避免 nginx 先连到空
i=0
until php -r 'exit(@fsockopen("127.0.0.1", (int) getenv("HS_PORT") ?: 8080, $e, $s, 1) ? 0 : 1);' 2>/dev/null; do
  i=$((i+1)); [ "$i" -ge 30 ] && { echo "[hs] php -S did not start" >&2; exit 1; }
  sleep 0.5
done

mkdir -p "$(dirname "$SOCK")"
rm -f "$SOCK"
echo "[hs] socat $SOCK -> 127.0.0.1:$PORT"
socat -d UNIX-LISTEN:"$SOCK",fork,reuseaddr,mode=666,backlog=128 TCP:127.0.0.1:"$PORT" &
SOCAT_PID=$!

term() { kill "$SOCAT_PID" "$PHP_PID" 2>/dev/null; rm -f "$SOCK"; }
trap term TERM INT

# 任一进程退出就整体退出（podman --restart on-failure 会拉起）
while kill -0 "$PHP_PID" 2>/dev/null && kill -0 "$SOCAT_PID" 2>/dev/null; do
  sleep 2
done
term
exit 1
