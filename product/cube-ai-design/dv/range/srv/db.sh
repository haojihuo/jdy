#!/usr/bin/env bash
# root 跑：只建 / 删 wrap_<靶场>_* 库和只能碰这些库的一个账号
. "$(dirname "$0")/lib.sh"
m() { mysql -N -B -e "$1"; }
like="${DBP//_/\\_}%"
drop() { local d; while read -r d; do [[ "$d" == "$DBP"?* ]] && m "DROP DATABASE \`$d\`"; done < <(m "SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE '$like'"); }
case "${1:-}" in
 init)
  mkdir -p "$RUN"
  if [[ ! -s $RUN/db.env ]]; then
   PW=$(head -c 24 /dev/urandom | base64 | tr -dc A-Za-z0-9)
   m "DROP USER IF EXISTS 'wrap_$R'@'127.0.0.1'; CREATE USER 'wrap_$R'@'127.0.0.1' IDENTIFIED BY '$PW' WITH MAX_USER_CONNECTIONS 40"
   m "GRANT ALL ON \`$like\`.* TO 'wrap_$R'@'127.0.0.1'"
   (umask 077; printf 'DB_USERNAME=wrap_%s\nDB_PASSWORD=%s\n' "$R" "$PW" > "$RUN/db.env")
  fi
  for l in "${SVCS[@]}"; do set -- $l; m "CREATE DATABASE IF NOT EXISTS \`$DBP$4\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"; done
  for x in crontab qrstudio; do m "CREATE DATABASE IF NOT EXISTS \`$DBP$x\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"; done
  echo "库就绪：$(m "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE '$like'") 个" ;;
 drop) drop; echo "已删 $DBP* 库" ;;
 destroy) drop; m "DROP USER IF EXISTS 'wrap_$R'@'127.0.0.1'"; echo "已删 $DBP* 库和账号" ;;
 *) echo "db.sh init|drop|destroy"; exit 2 ;;
esac
