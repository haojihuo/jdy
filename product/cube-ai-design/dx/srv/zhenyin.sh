#!/usr/bin/env bash
# 帧印（Node + 自己的 PostgreSQL，只听 127.0.0.1；只起 api，不起渲染 worker）。两个租户的钥匙写 run/zhenyin-keys.json（600）
set -euo pipefail
D=/srv/jdy-work/${R:?}; PB=/usr/lib/postgresql/16/bin; P=$D/run/pg; umask 077
read -r PORT PG FRONT < <(python3 -I -c "import json;c=json.load(open('$D/run/range.json'));print(c['zhenyin'],c['pg'],c['front'])")
[[ -s $D/run/zy.sec ]] || head -c 32 /dev/urandom | xxd -p -c 64 > "$D/run/zy.sec"; S=$(cat "$D/run/zy.sec")
if [[ ! -s $P/PG_VERSION ]]; then rm -rf "${P:?}"; "$PB/initdb" -D "$P" -U zhenyin -A scram-sha-256 --pwfile="$D/run/zy.sec" -E UTF8 --locale=C > "$D/run/logs/pg-init.log" 2>&1; fi
"$PB/postgres" -D "$P" -p "$PG" -c listen_addresses=127.0.0.1 -c unix_socket_directories= -c shared_buffers=32MB -c max_connections=20 > "$D/run/logs/pg.log" 2>&1 & pid=$!
trap 'kill $pid ${n:-} 2>/dev/null || true; wait' EXIT TERM INT
export PGPASSWORD=$S; for i in $(seq 40); do "$PB/psql" -h 127.0.0.1 -p "$PG" -U zhenyin -d postgres -qAtc 'select 1' >/dev/null 2>&1 && break; sleep .5; done
"$PB/psql" -h 127.0.0.1 -p "$PG" -U zhenyin -d postgres -qAtc "select 1 from pg_database where datname='wrap_${R}_zhenyin'" | grep -q 1 || "$PB/psql" -h 127.0.0.1 -p "$PG" -U zhenyin -d postgres -qc "create database \"wrap_${R}_zhenyin\""
export NODE_ENV=production ROLE=api HOST=127.0.0.1 PORT=$PORT DATABASE_URL="postgres://zhenyin:$S@127.0.0.1:$PG/wrap_${R}_zhenyin" DATA_DIR=$D/run/zy-data PUBLIC_BASE_URL=http://127.0.0.1:$FRONT/zhenyin API_BASE_URL=http://127.0.0.1:$PORT FILE_SIGNING_SECRET=$S TRUST_PROXY=127.0.0.1
mkdir -p "$DATA_DIR"; cd "$D/app/jianji"; node apps/server/dist/main.cjs & n=$!
if [[ ! -s $D/run/zhenyin-keys.json ]]; then for i in $(seq 40); do curl -sf --noproxy '*' "http://127.0.0.1:$PORT/health" >/dev/null && break; sleep .5; done
  a=$(node apps/server/dist/main.cjs cli init-platform --name range-a --concurrency 1 --queue 10 --rate 100000 | tail -1); b=$(node apps/server/dist/main.cjs cli init-platform --name range-b --concurrency 1 --queue 10 --rate 100000 | tail -1); printf '{"a":%s,"b":%s}\n' "$a" "$b" > "$D/run/zhenyin-keys.json"; fi
wait $n
