#!/usr/bin/env bash
. "$(dirname "$0")/lib.sh"; H=$(cd "$(dirname "$0")" && pwd)/seed; export R; cd "$RUN"; touch pause-workers
trap 'rm -f "$RUN/pause-workers"' EXIT; run() { echo "== $1"; php -d memory_limit=512M "$H/$1.php" 2>&1 || { echo "造数据在 $1 这一步断了，后面不做"; exit 1; }; }
if [[ $# -gt 0 ]]; then for x in "$@"; do run "$x"; done; else for x in company users biz1 perm biz2 biz3 fill biz4 final; do [[ -f $H/$x.php ]] && run "$x"; done; php -d memory_limit=1G "$H/../snap.php" snap; fi
rm -f pause-workers
