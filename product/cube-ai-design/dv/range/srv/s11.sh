#!/usr/bin/env bash
# 在 jdy-safe-run DV 里跑 D1 的真 HTTP 走查（默认 walk-s11.php）：ct/ 里的 ai-service 和网关（先跑过 ct ai、ct gw），临时库 wrap_DV_s11，跑完删库
set -uo pipefail; D=/srv/jdy-work/DV; C=$D/ct; DB=wrap_DV_s11; W=${1:-walk-s11.php}
set -a; . $D/run/db.env; set +a; export DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=$DB WALK_PORT=${WALK_PORT:-31390}
my() { MYSQL_PWD=$DB_PASSWORD mysql -h127.0.0.1 -u"$DB_USERNAME" -N -e "$1"; }
my "DROP DATABASE IF EXISTS \`${DB:?}\`; CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" || exit 1
WALK_SCRIPT=$C/ai-service/tests/Support/CubeSim/http/$W bash $C/ai-service/tests/Support/CubeSim/http/run.sh $C/ai-service $C/newcube/backend; rc=$?
my "DROP DATABASE IF EXISTS \`${DB:?}\`"; echo "rc=$rc"; exit $rc
