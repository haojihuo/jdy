#!/usr/bin/env bash
# Stage B/C checks on the dev server. Writes only under /root/jdy2-mh-b and /tmp/jdy2-mh-b (plus short-lived /run/jdy2-* temp files
# made by the scripts under test). Nothing under /opt/jdy2, /etc is written; running services are not touched.
#   0. is somebody deploying right now?  (if yes: stop)
#   1. bash -n with the server's bash; lib unit tests (stage A + stage B expectations)
#   2. old lib.sh (89939be) vs new lib.sh against the real jdy2.conf: what changed
#   3. 04-fpm-nginx.sh render-only, old vs new, real (single-host) conf: must be byte-identical
#   4. --dry-run of the scripts that have it, old vs new: reports must be identical
#   5. simulated multi-host: render 04 for app A / app B / worker / edge / 3-host app+worker (loopback addresses), nginx -t each;
#      which cron jobs survive cron_filter per role (job names only)
#   6. cluster-secrets.sh / cluster-sync.sh end to end between sandbox "hosts" with synthetic data (no real secret involved)
#   7. sync-src dry-run for page-service / mobile-h5: would the new targets delete anything on this server?
# No secret is printed: values are compared by hash; nginx messages are masked. Safe to run twice (starts from scratch each time).
set -uo pipefail
W=/root/jdy2-mh-b; T=/tmp/jdy2-mh-b; TAR=/tmp/jdy2-mh-b.tar
NEW=$W/server; OLD=$W/server-base
PASS=0; FAIL=0
# ok <name> <condition result 0/1 as $?>-style helper: ok name cmd...  runs cmd, counts, prints failures only.
ok() { local n="$1"; shift; if "$@" >/dev/null 2>&1; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); echo "  FAIL $n"; fi; }
# no <name> cmd...: the command must fail.
no() { local n="$1"; shift; if "$@" >/dev/null 2>&1; then FAIL=$((FAIL+1)); echo "  FAIL $n (should have failed)"; else PASS=$((PASS+1)); fi; }
# eq <name> <want> <got>
eq() { if [[ "$2" == "$3" ]]; then PASS=$((PASS+1)); else FAIL=$((FAIL+1)); printf '  FAIL %s\n    want: %s\n    got:  %s\n' "$1" "$2" "$3"; fi; }
# mask: hide anything that could be a secret in tool output.
mask() { sed -E 's/[A-Za-z0-9+\/=_-]{24,}/<...>/g' | cut -c1-220; }

echo "== 0. anybody deploying? ($(date '+%F %T %Z'))"
busy=$(ps -eo args | grep -E 'sync-src\.sh|/opt/jdy2/(bin|src/server)/[0-9]{2}[a-z]?-[a-z0-9-]+\.sh|apply-overlay\.sh|update\.sh|composer (install|update)|vite build|pnpm (install|build)' | grep -vE 'grep|33-config-status|34-log-digest|jdy-dev-mh' | head -5)
if [[ -n "$busy" ]]; then echo "  a deployment seems to be running, not testing now:"; echo "$busy" | cut -c1-160 | sed 's/^/    /'; exit 3; fi
echo "  no. /opt/jdy2/src release: $(cat /opt/jdy2/src/.jdy2-release 2>/dev/null | head -1 || true) $(git -C /opt/jdy2/src log -1 --format='%h %ci' 2>/dev/null || true); src mtime $(stat -c %y /opt/jdy2/src 2>/dev/null | cut -c1-16)"

[[ -f "$TAR" ]] || { echo "missing $TAR"; exit 1; }
# one run at a time (the remote runner may start the same script twice; two runs would delete each other's scratch dirs)
exec 9> /tmp/jdy2-mh-b.lock
if ! flock -n 9; then echo "  another run of this check is in progress: waiting for it to finish, then running again"; flock -w 900 9 || { echo "  gave up waiting"; exit 4; }; fi
rm -rf "$W" "$T"; mkdir -p "$W" "$T"; chmod 700 "$W" "$T"
tar -xf "$TAR" -C "$W" || { echo "untar failed"; exit 1; }
echo "== unpacked: new $(ls "$NEW"/*.sh | wc -l) scripts, base $(ls "$OLD"/*.sh | wc -l) scripts, bash $(bash --version | head -1 | awk '{print $4}')"

echo "== 1. bash -n, unit tests"
bad=0; for f in "$NEW"/*.sh; do bash -n "$f" 2>/dev/null || { bad=$((bad+1)); echo "  FAIL bash -n $(basename "$f")"; }; done
echo "  bash -n failures: $bad"
echo "  stage A: $(bash "$W/jdy2-mh-libtest.sh" "$NEW" 2>&1 | tail -1)"
echo "  stage B: $(bash "$W/jdy2-mh-libtest-b.sh" "$NEW" 2>&1 | tail -3 | tr '\n' ' ')"

echo "== 2. lib.sh 89939be vs new, real jdy2.conf"
# dump <lib.sh>: source it in a clean subshell and print "kind name hash" for every variable and function it leaves behind.
dump() {
  env -i PATH="$PATH" HOME=/root bash -c '
    source "$1" >/dev/null 2>&1 || { echo "SOURCE-FAILED $?"; exit 0; }
    for v in $(compgen -v | sort); do
      case "$v" in BASH*|EPOCH*|RANDOM|SRANDOM|SECONDS|LINENO|PPID|SHLVL|PWD|OLDPWD|_|PIPESTATUS|FUNCNAME|GROUPS|DIRSTACK|COMP_*|HISTCMD|OPT*|IFS|PS4|TERM|UID|EUID|HOSTNAME|HOSTTYPE|MACHTYPE|OSTYPE|SHELLOPTS|SHELL|HOME|PATH) continue ;; esac
      printf "V %s %s\n" "$v" "$(declare -p "$v" 2>/dev/null | sha256sum | cut -c1-16)"
    done
    for f in $(compgen -A function | sort); do printf "F %s %s\n" "$f" "$(declare -f "$f" | sha256sum | cut -c1-16)"; done
  ' _ "$1"
}
dump "$OLD/lib.sh" > "$T/lib.old"; dump "$NEW/lib.sh" > "$T/lib.new"
grep -h SOURCE-FAILED "$T/lib.old" "$T/lib.new"
echo "  old: $(grep -c '^V' "$T/lib.old") vars, $(grep -c '^F' "$T/lib.old") functions; new: $(grep -c '^V' "$T/lib.new") vars, $(grep -c '^F' "$T/lib.new") functions"
echo "  changed: $(join -j1 <(awk '{print $1":"$2, $3}' "$T/lib.old" | sort) <(awk '{print $1":"$2, $3}' "$T/lib.new" | sort) | awk '$2!=$3{printf "%s ", $1}')"
echo "  removed: $(comm -23 <(awk '{print $1":"$2}' "$T/lib.old" | sort) <(awk '{print $1":"$2}' "$T/lib.new" | sort) | tr '\n' ' ')"
echo "  added:   $(comm -13 <(awk '{print $1":"$2}' "$T/lib.old" | sort) <(awk '{print $1":"$2}' "$T/lib.new" | sort) | tr '\n' ' ')"
env -i PATH="$PATH" HOME=/root bash -c '
  source "$1" >/dev/null 2>&1
  printf "  here: single=%s master=%s code_host=%s satellite=%s cache_shared=%s trusted=[%s] inner_port=%s skip_build=%s\n" "$(is_single_host && echo y || echo n)" "$(is_master && echo y || echo n)" \
    "$(code_host && echo y || echo n)" "$(is_satellite && echo y || echo n)" "$(cache_shared && echo y || echo n)" "$(mh_trusted_proxy)" "$JDY2_INNER_PORT" "$(skip_build_here x >/dev/null && echo y || echo n)"
  tot=0; same=0
  for f in /etc/cron.d/jdy2-*; do tot=$((tot+1)); if cmp -s "$f" <(cron_filter < "$f"); then same=$((same+1)); fi; done
  printf "  cron_filter on the %s real /etc/cron.d/jdy2-* files: %s come out byte-identical\n" "$tot" "$same"
' _ "$NEW/lib.sh"

echo "== 3. 04 render-only, 89939be vs new (single host, real conf)"
for v in old new; do
  d=$OLD; [[ $v == new ]] && d=$NEW
  rm -rf "$T/r"; JDY2_RENDER_ONLY=1 JDY2_NGX_DIR=$T/r/ngx JDY2_FPM_DIR=$T/r/fpm bash "$d/04-fpm-nginx.sh" > "$T/r04.$v.log" 2>&1; echo "  $v: exit $?, $(find "$T/r" -type f 2>/dev/null | wc -l) files"
  rm -rf "$T/r.$v"; mv "$T/r" "$T/r.$v" 2>/dev/null
done
echo "  differing files: $(diff -rq "$T/r.old" "$T/r.new" 2>&1 | wc -l)"
diff -rq "$T/r.old" "$T/r.new" 2>&1 | head -5 | mask | sed 's/^/    /'

echo "== 4. dry-run, 89939be vs new"
# norm: drop what legitimately differs between two runs (time stamps, temp dir names, the scratch path).
norm() { sed -E 's/^\[[0-9: -]+\] ?//; s/^[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9:]{8} ?//; s#jdy2-mkt-dry-([a-z0-9-]+)\.[A-Za-z0-9]{6}#jdy2-mkt-dry-\1.X#g; s#'"$NEW"'#SERVER#g; s#'"$OLD"'#SERVER#g; s#[0-9]+ ?ms#Nms#g'; }
for s in 26-market-service 27-market-installer 30-partner-promo 31-log-service 32-custops-service 34-log-digest 35-jianji 36-ops-service; do
  a=$T/dry.$s.old; b=$T/dry.$s.new
  MKT_DRY_BASE=$T timeout 300 bash "$OLD/$s.sh" --dry-run > "$a.raw" 2>&1; ra=$?
  MKT_DRY_BASE=$T timeout 300 bash "$NEW/$s.sh" --dry-run > "$b.raw" 2>&1; rb=$?
  norm < "$a.raw" > "$a"; norm < "$b.raw" > "$b"
  d=$(diff "$a" "$b" | grep -cE '^[<>]')
  printf '  %-22s exit %s/%s, lines %s/%s, differing lines %s\n' "$s" "$ra" "$rb" "$(wc -l < "$a")" "$(wc -l < "$b")" "$d"
  if [[ "$d" != 0 ]]; then diff "$a" "$b" | grep -E '^[<>]' | head -8 | mask | sed 's/^/      /'; fi
  if [[ $ra != 0 ]]; then tail -3 "$b.raw" | mask | sed 's/^/      new: /'; fi
  [[ -d "$T" ]] || { echo "  !! $T vanished while $s ran"; mkdir -p "$T"; chmod 700 "$T"; }
done
rm -rf "$T"/jdy2-mkt-dry-* 2>/dev/null
timeout 120 bash "$OLD/33-config-status.sh" selftest --out=$T/cs-old.json > "$T/cs.old.raw" 2>&1; ra=$?
timeout 120 bash "$NEW/33-config-status.sh" selftest --out=$T/cs-new.json > "$T/cs.new.raw" 2>&1; rb=$?
norm < "$T/cs.old.raw" | grep -vE 'generated|duration|耗时|registry_version|登记表版本' > "$T/cs.old"
norm < "$T/cs.new.raw" | grep -vE 'generated|duration|耗时|registry_version|登记表版本' > "$T/cs.new"
echo "  33 selftest: exit $ra/$rb, lines $(wc -l < "$T/cs.old")/$(wc -l < "$T/cs.new"), differing:"
diff "$T/cs.old" "$T/cs.new" | grep -E '^[<>]' | head -10 | mask | sed 's/^/      /'
rm -f "$T"/cs-*.json

echo "== 5. simulated multi-host (loopback addresses): 04 render + nginx -t; cron jobs kept per role"
REAL=/opt/jdy2/jdy2.conf
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj "/CN=sim" -keyout "$W/sim-inner.key" -out "$W/sim-inner.crt" >/dev/null 2>&1
TOPO5=$'JDY2_APP_HOSTS=127.0.0.2,127.0.0.3\nJDY2_WORKER_HOST=127.0.0.5\nJDY2_DB_HOST=127.0.0.4\nJDY2_EDGE_HOST=127.0.0.6'
TOPO3=$'JDY2_APP_HOSTS=127.0.0.2\nJDY2_WORKER_HOST=127.0.0.2\nJDY2_DB_HOST=127.0.0.4\nJDY2_EDGE_HOST=127.0.0.6'
# sim <name> <roles> <bind> <topology>: copy the new scripts, point the copy's lib.sh at a private conf (real conf + topology keys),
# render 04 into /tmp, test the result with nginx -t against a private main config, list the cron jobs cron_filter keeps.
sim() {
  local n="$1" roles="$2" bind="$3" topo="$4" d="$W/sim/$1" o="$T/sim-$1" rc
  mkdir -p "$d" "$o"; cp -a "$NEW" "$d/bin"
  ( umask 077; grep -vE '^JDY2_(ROLES|BIND_ADDR|APP_HOSTS|APP_VIP|WORKER_HOST|DB_HOST|EDGE_HOST|TRUSTED_PROXY|SHARED_DIR)=' "$REAL" > "$d/jdy2.conf"
    printf 'JDY2_ROLES=%s\nJDY2_BIND_ADDR=%s\n%s\n' "$roles" "$bind" "$topo" >> "$d/jdy2.conf" )
  sed -i -E "s#^JDY2_CONF=.*#JDY2_CONF=$d/jdy2.conf#; s#^JDY2_SECRETS_MARK=.*#JDY2_SECRETS_MARK=$d/mark#; s#^JDY2_INNER_CERT=.*#JDY2_INNER_CERT=$W/sim-inner.crt#; s#^JDY2_INNER_KEY=.*#JDY2_INNER_KEY=$W/sim-inner.key#" "$d/bin/lib.sh"
  touch "$d/mark"
  JDY2_RENDER_ONLY=1 JDY2_NGX_DIR=$o/ngx JDY2_FPM_DIR=$o/fpm bash "$d/bin/04-fpm-nginx.sh" > "$o/04.log" 2>&1; rc=$?
  printf '  %-8s roles=%-10s 04 exit %s, nginx files %s, pools %s' "$n" "$roles" "$rc" "$(ls "$o/ngx" 2>/dev/null | wc -l)" "$(ls "$o/fpm" 2>/dev/null | wc -l)"
  if [[ $rc != 0 ]]; then echo; tail -4 "$o/04.log" | mask | sed 's/^/      /'; FAIL=$((FAIL+1)); return 0; fi
  # a private nginx prefix: everything of /etc/nginx by symlink (mime.types, fastcgi_params, modules), except the main file and conf.d
  mkdir -p "$o/p"
  for f in /etc/nginx/*; do case "$(basename "$f")" in nginx.conf|conf.d|sites-enabled|sites-available) ;; *) ln -s "$f" "$o/p/$(basename "$f")" ;; esac; done
  sed -E "s#(/etc/nginx/)?conf\.d/\*\.conf#$o/ngx/*.conf#g; s#^[[:space:]]*pid[[:space:]].*#pid $o/nginx.pid;#; s#^[[:space:]]*error_log[[:space:]].*#error_log $o/error.log;#; /sites-enabled/d" /etc/nginx/nginx.conf > "$o/p/nginx.conf"
  grep -q "$o/ngx/\*\.conf" "$o/p/nginx.conf" || { echo ", could not point nginx.conf at the rendered dir"; FAIL=$((FAIL+1)); return 0; }
  if nginx -t -c "$o/p/nginx.conf" > "$o/nginx-t.log" 2>&1; then echo ", nginx -t ok$(grep -c '\[warn\]' "$o/nginx-t.log" | sed 's/^0$//; s/^\([0-9]\+\)$/ (\1 warnings)/')"; PASS=$((PASS+1)); else echo ", nginx -t FAILED"; FAIL=$((FAIL+1)); grep -vE 'test (is successful|failed)' "$o/nginx-t.log" | head -4 | mask | sed 's/^/      /'; fi
  grep '\[warn\]' "$o/nginx-t.log" | sed -E 's/^.*\[warn\] [0-9#]+: //; s# in /tmp/[^ ]+##' | sort | uniq -c | head -3 | mask | sed 's/^/      warn: /'
  echo "      listens: $(grep -hoE '^\s*listen [^;]+' "$o/ngx"/*.conf 2>/dev/null | awk '{print $2}' | sed -E 's/:[0-9]+$//' | sort | uniq -c | awk '{printf "%s×%s ", $2, $1}')"
  if [[ -f "$o/ngx/jdy2-domain.conf" ]]; then echo "      domain site: $(grep -cE '^\s*location ' "$o/ngx/jdy2-domain.conf") locations, proxy_pass to: $(grep -hoE 'proxy_pass https://[^;/]+' "$o/ngx/jdy2-domain.conf" "$o/ngx"/*.inc 2>/dev/null | sort | uniq -c | awk '{printf "%s×%s ", $3, $1}')"; fi
  env -i PATH="$PATH" HOME=/root bash -c '
    source "$1" >/dev/null 2>&1 || { echo "      lib source failed"; exit 0; }
    kept=""; n=0; tot=0
    for f in /etc/cron.d/jdy2-*; do
      while IFS= read -r line; do
        [[ "$line" =~ ^[[:space:]]*[*0-9@] ]] || continue
        tot=$((tot+1)); job="?"
        if [[ "$line" =~ jdy2-cronwrap\.sh[[:space:]]+([a-z0-9._-]+) ]]; then job=${BASH_REMATCH[1]}; elif [[ "$line" =~ /([A-Za-z0-9._-]+)\.sh ]]; then job=${BASH_REMATCH[1]}; fi
        if printf "%s\n" "$line" | cron_filter | grep -qE "^[[:space:]]*[*0-9@]"; then n=$((n+1)); kept="$kept $job"; fi
      done < "$f"
    done
    printf "      cron: %s of %s job lines stay here" "$n" "$tot"
    if (( n < tot && n > 0 )); then printf ":%s" "$(printf "%s\n" $kept | sort -u | tr "\n" " " | sed "s/^/ /")"; fi
    echo
  ' _ "$d/bin/lib.sh"
}
ls /var/log/nginx > "$T/nglogs.before" 2>/dev/null
sim appA app 127.0.0.2 "$TOPO5"
sim appB app 127.0.0.3 "$TOPO5"
sim worker worker 127.0.0.5 "$TOPO5"
sim edge edge 127.0.0.6 "$TOPO5"
sim db db 127.0.0.4 "$TOPO5"
sim t3app app,worker 127.0.0.2 "$TOPO3"
sim appSh app 127.0.0.3 "$TOPO5"$'\nJDY2_SHARED_DIR=/data/jdy2-shared'
rm -rf "$W/sim"   # the private confs are copies of the real one
# nginx -t opens the log files named in the config: remove any empty one it created that was not there before
for f in $(ls /var/log/nginx 2>/dev/null | grep -vxFf "$T/nglogs.before"); do
  if [[ "$f" == jdy2-* && ! -s "/var/log/nginx/$f" ]]; then rm -f "/var/log/nginx/$f"; echo "  removed empty log created by nginx -t: $f"; else echo "  new file in /var/log/nginx left alone: $f"; fi
done

echo "== 6. cluster-secrets / cluster-sync between sandbox hosts (synthetic data)"
SB=$W/sb
# mk <name> <roles> <bind> [extra conf lines]: a sandbox "host": its own root dir, scripts rewritten to use it instead of /opt/jdy2.
mk() {
  local n="$1" r="$SB/$1"
  mkdir -p "$r/bin"; cp "$NEW/lib.sh" "$NEW/cluster-secrets.sh" "$NEW/cluster-sync.sh" "$r/bin/"
  sed -i "s#/opt/jdy2#$r#g" "$r/bin"/*.sh
  ( umask 077; printf 'JDY2_ROLES=%s\nJDY2_BIND_ADDR=%s\n%s\nJDY2_DOMAIN=sim.example.com\nJDY2_PUBLIC_BASE=https://sim.example.com\n%s\n' "$2" "$3" "$TOPO5" "${4:-}" > "$r/jdy2.conf" )
}
rnd() { openssl rand -hex 16; }
# svc <root> <relative dir> [env lines...]: a fake Laravel service dir with artisan and optionally a .env
svc() { local d="$1/$2"; shift 2; mkdir -p "$d/app" "$d/storage/app" "$d/storage/logs" "$d/bootstrap/cache" "$d/vendor/x"; echo '<?php' > "$d/artisan"; echo '<?php // code' > "$d/app/Code.php"; if (( $# )); then printf '%s\n' "$@" > "$d/.env"; fi; }
mk d db 127.0.0.4 "JDY2_DB_ADMIN_PASS=$(rnd)"$'\n'"JDY2_REDIS_PASS=$(rnd)"$'\n'"JDY2_ZHENYIN_DB_PASS=$(rnd)"
mk w worker 127.0.0.5 "JDY2_DB_PASS=$(rnd)"$'\n'"JDY2_AI_INTERNAL_TOKEN=$(rnd)"$'\n'"JDY2_TRUSTED_PROXY=1.2.3.4"$'\n'"JDY2_BACKUP_REMOTE=cos:w-only"$'\n'"JDY2_ZHENYIN_FILE_SECRET=$(rnd)"
mk a app 127.0.0.2 "JDY2_TRUSTED_PROXY=9.9.9.9"
mk b app 127.0.0.3
mk e edge 127.0.0.6
mk s worker 127.0.0.9 "JDY2_SVC_HOST_ZHENYIN=127.0.0.9"
Wr=$SB/w; Ar=$SB/a; Br=$SB/b; Er=$SB/e; Dr=$SB/d; Sr=$SB/s
svc "$Wr" newcube/backend "APP_KEY=base64:$(rnd)" "DB_HOST=127.0.0.4" "CRON_CALLBACK_SECRET=$(rnd)" "MASTER_ONLY=$(rnd)" "EMPTY_ON_MASTER="
svc "$Wr" newcube/services/users-service "APP_KEY=base64:$(rnd)" "DB_HOST=127.0.0.4"
svc "$Wr" newcube/services/oss-service "DB_HOST=127.0.0.4"
svc "$Wr" ai-service "APP_KEY=base64:$(rnd)" "AI_TOKEN=$(rnd)"
mkdir -p "$Wr/jianji"; echo "X=$(rnd)" > "$Wr/jianji/.env"
echo secret > "$Wr/newcube/services/users-service/storage/app/secret.txt"; echo log > "$Wr/newcube/services/users-service/storage/logs/laravel.log"; echo c > "$Wr/newcube/backend/bootstrap/cache/config.php"
git -C "$Wr/newcube" init -q 2>/dev/null; git -C "$Wr/newcube" -c user.name=t -c user.email=t@t commit -q --allow-empty -m sim 2>/dev/null
mkdir -p "$Wr/keys/market" "$Wr/ssl" "$Wr/vueweb/dist/assets" "$Wr/survey-service/h5/dist"
rnd > "$Wr/keys/market/sign.key"; echo pub > "$Wr/keys/market/sign.pub"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj "/CN=sim.example.com" -addext "subjectAltName=DNS:sim.example.com" -keyout "$Wr/ssl/inner.key" -out "$Wr/ssl/inner.crt" >/dev/null 2>&1
echo "<html>$(rnd)</html>" > "$Wr/vueweb/dist/index.html"; echo js > "$Wr/vueweb/dist/assets/a.js"; echo "<html>h5</html>" > "$Wr/survey-service/h5/dist/index.html"
# what sync-src.sh would have put on the app hosts before the secrets arrive
mkdir -p "$Ar/ai-service" "$Br/ai-service"; echo '<?php' > "$Ar/ai-service/artisan"; echo '<?php' > "$Br/ai-service/artisan"
# app B already has an older install: its own .env values, a stale code file, local data that must survive
svc "$Br" newcube/backend "APP_KEY=base64:$(rnd)" "DB_HOST=b-own-value" "ONLY_B=1" "EMPTY_ON_MASTER=b-has-it"
echo stale > "$Br/newcube/backend/app/Stale.php"; echo keep > "$Br/newcube/backend/storage/app/keep.txt"; echo keep > "$Br/newcube/backend/vendor/x/keep.php"
# x <host> <script> args...: run a sandbox host's script
x() { local h="$1" sc="$2"; shift 2; bash "$SB/$h/bin/$sc" "$@"; }
# h <file> <key>: hash of a key's value in a file (never the value)
h() { grep -E "^$2=" "$1" 2>/dev/null | tail -1 | sha256sum | cut -c1-12; }

ok  db-keys-to-master      bash -c "bash $Dr/bin/cluster-secrets.sh export-db 2>/dev/null | bash $Wr/bin/cluster-secrets.sh import 2>$T/i1.log"
eq  db-keys-same           "$(h "$Dr/jdy2.conf" JDY2_REDIS_PASS) $(h "$Dr/jdy2.conf" JDY2_DB_ADMIN_PASS)" "$(h "$Wr/jdy2.conf" JDY2_REDIS_PASS) $(h "$Wr/jdy2.conf" JDY2_DB_ADMIN_PASS)"
no  master-no-mark-from-keys test -e "$Wr/.cluster-secrets-imported"
no  import-before-code     bash -c "bash $Wr/bin/cluster-secrets.sh export 2>/dev/null | bash $Ar/bin/cluster-secrets.sh import 2>$T/i2.log"
no  no-mark-after-failed   test -e "$Ar/.cluster-secrets-imported"
ok  upstream-to-a          bash -c "bash $Wr/bin/cluster-sync.sh pack upstream 2>/dev/null | bash $Ar/bin/cluster-sync.sh unpack upstream 2>$T/u1.log"
ok  a-has-code             test -f "$Ar/newcube/services/users-service/app/Code.php"
no  a-no-env-from-sync     test -e "$Ar/newcube/backend/.env"
no  a-no-vendor            test -e "$Ar/newcube/backend/vendor"
no  a-no-runtime-data      test -e "$Ar/newcube/services/users-service/storage/app/secret.txt"
no  a-no-logs              test -e "$Ar/newcube/services/users-service/storage/logs/laravel.log"
no  a-no-bootstrap-cache   test -e "$Ar/newcube/backend/bootstrap/cache/config.php"
eq  a-skeleton-dirs        "nginx:nginx 2770" "$(stat -c '%U:%G %a' "$Ar/newcube/backend/storage/framework/views" 2>/dev/null)"
ok  secrets-to-a           bash -c "bash $Wr/bin/cluster-secrets.sh export 2>$T/e1.log | bash $Ar/bin/cluster-secrets.sh import 2>$T/i3.log"
ok  a-mark                 test -f "$Ar/.cluster-secrets-imported"
eq  a-env-seeded           "root:nginx 640" "$(stat -c '%U:%G %a' "$Ar/newcube/backend/.env" 2>/dev/null)"
eq  a-app-key-same         "$(h "$Wr/newcube/backend/.env" APP_KEY)" "$(h "$Ar/newcube/backend/.env" APP_KEY)"
no  a-oss-env-not-sent     test -e "$Ar/newcube/services/oss-service/.env"
no  a-jianji-env-not-sent  test -e "$Ar/jianji/.env"
eq  a-db-pass-same         "$(h "$Wr/jdy2.conf" JDY2_DB_PASS)" "$(h "$Ar/jdy2.conf" JDY2_DB_PASS)"
eq  a-local-key-kept       "JDY2_TRUSTED_PROXY=9.9.9.9" "$(grep '^JDY2_TRUSTED_PROXY=' "$Ar/jdy2.conf")"
eq  a-local-key-not-sent   "0" "$(grep -c '^JDY2_BACKUP_REMOTE=' "$Ar/jdy2.conf")"
eq  a-roles-kept           "JDY2_ROLES=app" "$(grep '^JDY2_ROLES=' "$Ar/jdy2.conf")"
eq  a-conf-perm            "root:root 600" "$(stat -c '%U:%G %a' "$Ar/jdy2.conf")"
eq  a-key-perm             "nginx:nginx 600 / root:root 644" "$(stat -c '%U:%G %a' "$Ar/keys/market/sign.key" 2>/dev/null) / $(stat -c '%U:%G %a' "$Ar/keys/market/sign.pub" 2>/dev/null)"
eq  a-inner-key-perm       "root:root 600" "$(stat -c '%U:%G %a' "$Ar/ssl/inner.key" 2>/dev/null)"
x w cluster-secrets.sh verify > "$T/fp.w" 2>/dev/null; x a cluster-secrets.sh verify > "$T/fp.a" 2>/dev/null
eq  verify-a-equals-w      "" "$(diff <(grep -v '^mark:' "$T/fp.w" | sort) <(grep -v '^mark:' "$T/fp.a" | sort) | cut -d' ' -f1-2 | head -5)"
eq  verify-a-mark          "mark:imported yes" "$(grep '^mark:' "$T/fp.a")"
echo "  verify lines on master: $(wc -l < "$T/fp.w") ($(cut -d: -f1 "$T/fp.w" | sort | uniq -c | awk '{printf "%s×%s ", $2, $1}'))"
before=$(sha256sum "$Ar/jdy2.conf" "$Ar/newcube/backend/.env" | sha256sum)
ok  import-again           bash -c "bash $Wr/bin/cluster-secrets.sh export 2>/dev/null | bash $Ar/bin/cluster-secrets.sh import 2>$T/i4.log"
eq  import-again-no-change "$before" "$(sha256sum "$Ar/jdy2.conf" "$Ar/newcube/backend/.env" | sha256sum)"
# app B: existing install
ok  upstream-to-b          bash -c "bash $Wr/bin/cluster-sync.sh pack upstream 2>/dev/null | bash $Br/bin/cluster-sync.sh unpack upstream 2>$T/u2.log"
no  b-stale-code-removed   test -e "$Br/newcube/backend/app/Stale.php"
ok  b-data-kept            test -f "$Br/newcube/backend/storage/app/keep.txt"
ok  b-vendor-kept          test -f "$Br/newcube/backend/vendor/x/keep.php"
ok  b-env-kept             grep -q '^ONLY_B=1' "$Br/newcube/backend/.env"
ok  secrets-to-b           bash -c "bash $Wr/bin/cluster-secrets.sh export 2>/dev/null | bash $Br/bin/cluster-secrets.sh import 2>$T/i5.log"
eq  b-app-key-synced       "$(h "$Wr/newcube/backend/.env" APP_KEY)" "$(h "$Br/newcube/backend/.env" APP_KEY)"
eq  b-own-values-kept      "DB_HOST=b-own-value ONLY_B=1 EMPTY_ON_MASTER=b-has-it" "$(grep -E '^(DB_HOST|ONLY_B|EMPTY_ON_MASTER)=' "$Br/newcube/backend/.env" | tr '\n' ' ' | sed 's/ $//')"
eq  b-missing-key-filled   "$(h "$Wr/newcube/backend/.env" MASTER_ONLY)" "$(h "$Br/newcube/backend/.env" MASTER_ONLY)"
eq  b-cron-secret-synced   "$(h "$Wr/newcube/backend/.env" CRON_CALLBACK_SECRET)" "$(h "$Br/newcube/backend/.env" CRON_CALLBACK_SECRET)"
# master changes a secret later: plain import must bring APP_KEY over; a human-changed existing key needs the replace switch
sed -i "s#^APP_KEY=.*#APP_KEY=base64:$(rnd)#; s#^AI_TOKEN=.*#AI_TOKEN=$(rnd)#" "$Wr/ai-service/.env"
ok  secrets-to-a-3         bash -c "bash $Wr/bin/cluster-secrets.sh export 2>/dev/null | bash $Ar/bin/cluster-secrets.sh import 2>$T/i6.log"
eq  a-rotated-app-key      "$(h "$Wr/ai-service/.env" APP_KEY)" "$(h "$Ar/ai-service/.env" APP_KEY)"
no  a-other-key-not-forced test "$(h "$Wr/ai-service/.env" AI_TOKEN)" = "$(h "$Ar/ai-service/.env" AI_TOKEN)"
ok  secrets-to-a-replace   bash -c "bash $Wr/bin/cluster-secrets.sh export 2>/dev/null | JDY2_SECRETS_ENV_REPLACE=1 bash $Ar/bin/cluster-secrets.sh import 2>$T/i7.log"
eq  a-replaced             "$(h "$Wr/ai-service/.env" AI_TOKEN)" "$(h "$Ar/ai-service/.env" AI_TOKEN)"
# edge: certificate only
ok  cert-to-edge           bash -c "bash $Wr/bin/cluster-secrets.sh export-cert 2>/dev/null | bash $Er/bin/cluster-secrets.sh import 2>$T/i8.log"
ok  e-has-cert             test -f "$Er/ssl/inner.crt"
no  e-no-key               test -e "$Er/ssl/inner.key"
no  e-no-mark              test -e "$Er/.cluster-secrets-imported"
eq  e-cert-fp              "$(grep '^cert:' "$T/fp.w")" "$(x e cluster-secrets.sh verify 2>/dev/null | grep '^cert:')"
eq  e-verify-only-cert     "1" "$(x e cluster-secrets.sh verify 2>/dev/null | wc -l)"
no  full-bundle-to-edge    bash -c "bash $Wr/bin/cluster-secrets.sh export 2>/dev/null | bash $Er/bin/cluster-secrets.sh import 2>$T/i9.log"
no  e-no-db-pass           grep -q '^JDY2_DB_PASS=' "$Er/jdy2.conf"
# db host verify lines match the master's dbkey lines
eq  d-verify-in-master     "" "$(x d cluster-secrets.sh verify 2>/dev/null | grep -vxFf "$T/fp.w" | cut -d' ' -f1 | tr '\n' ' ')"
# satellite: selected keys only
ok  keys-to-satellite      bash -c "bash $Wr/bin/cluster-secrets.sh export-keys JDY2_ZHENYIN_ 2>/dev/null | bash $Sr/bin/cluster-secrets.sh import 2>$T/i10.log"
eq  s-got-keys             "$(h "$Wr/jdy2.conf" JDY2_ZHENYIN_FILE_SECRET) $(h "$Wr/jdy2.conf" JDY2_ZHENYIN_DB_PASS)" "$(h "$Sr/jdy2.conf" JDY2_ZHENYIN_FILE_SECRET) $(h "$Sr/jdy2.conf" JDY2_ZHENYIN_DB_PASS)"
no  s-no-db-pass           grep -q '^JDY2_DB_PASS=' "$Sr/jdy2.conf"
# refusals
no  export-from-app        bash -c "bash $Ar/bin/cluster-secrets.sh export 2>/dev/null | cat >/dev/null; exit \${PIPESTATUS[0]}"
no  import-full-on-master  bash -c "bash $Wr/bin/cluster-secrets.sh export 2>/dev/null | bash $Wr/bin/cluster-secrets.sh import 2>/dev/null"
no  import-garbage         bash -c "echo junk | bash $Ar/bin/cluster-secrets.sh import 2>/dev/null"
no  import-empty           bash -c "true | bash $Ar/bin/cluster-secrets.sh import 2>/dev/null"
mkdir -p "$T/evil/env"; echo full > "$T/evil/kind"; ln -s /etc/passwd "$T/evil/env/link"
no  import-symlink         bash -c "tar -czf - -C $T/evil . | bash $Ar/bin/cluster-secrets.sh import 2>$T/i11.log"
rm -rf "$T/evil"; mkdir -p "$T/evil/other"; echo full > "$T/evil/kind"; echo x > "$T/evil/other/file"
no  import-unknown-path    bash -c "tar -czf - -C $T/evil . | bash $Ar/bin/cluster-secrets.sh import 2>$T/i12.log"
rm -rf "$T/evil"; mkdir -p "$T/evil"; echo x > "$T/evil/conf"
no  import-no-kind         bash -c "tar -czf - -C $T/evil . | bash $Ar/bin/cluster-secrets.sh import 2>$T/i13.log"
no  upstream-to-edge       bash -c "bash $Wr/bin/cluster-sync.sh pack upstream 2>/dev/null | bash $Er/bin/cluster-sync.sh unpack upstream 2>/dev/null"
no  pack-from-app          bash -c "bash $Ar/bin/cluster-sync.sh pack static 2>/dev/null | cat >/dev/null; exit \${PIPESTATUS[0]}"
# static
ok  static-to-a            bash -c "bash $Wr/bin/cluster-sync.sh pack static 2>$T/s1.log | bash $Ar/bin/cluster-sync.sh unpack static 2>$T/s2.log"
ok  static-to-e            bash -c "bash $Wr/bin/cluster-sync.sh pack static 2>/dev/null | bash $Er/bin/cluster-sync.sh unpack static 2>/dev/null"
eq  a-static-same          "$(sha256sum < "$Wr/vueweb/dist/index.html")" "$(sha256sum < "$Ar/vueweb/dist/index.html" 2>/dev/null)"
ok  e-static-h5            test -f "$Er/survey-service/h5/dist/index.html"
eq  e-static-perm          "root:root 644" "$(stat -c '%U:%G %a' "$Er/vueweb/dist/assets/a.js" 2>/dev/null)"
ws=$(x w cluster-sync.sh stamp 2>/dev/null); as=$(x a cluster-sync.sh stamp 2>/dev/null); es=$(x e cluster-sync.sh stamp 2>/dev/null)
eq  stamp-static-a         "$(tr ' ' '\n' <<<"$ws" | grep '/dist=' | sort | tr '\n' ' ')" "$(tr ' ' '\n' <<<"$as" | grep '/dist=' | sort | tr '\n' ' ')"
eq  stamp-static-e         "$(tr ' ' '\n' <<<"$ws" | grep '/dist=' | sort | tr '\n' ' ')" "$(tr ' ' '\n' <<<"$es" | grep '/dist=' | sort | tr '\n' ' ')"
eq  stamp-upstream-a       "$(grep -o 'upstream=[^ ]*' <<<"$ws")" "$(grep -o 'upstream=[^ ]*' <<<"$as")"
echo "  stamp on master: $ws"
echo "<html>$(rnd)</html>" > "$Wr/vueweb/dist/index.html"
ok  static-to-a-again      bash -c "bash $Wr/bin/cluster-sync.sh pack static 2>/dev/null | bash $Ar/bin/cluster-sync.sh unpack static 2>/dev/null"
ok  a-static-prev-kept     test -f "$Ar/vueweb/dist.prev/index.html"
eq  a-static-updated       "$(sha256sum < "$Wr/vueweb/dist/index.html")" "$(sha256sum < "$Ar/vueweb/dist/index.html")"
eq  no-leftover-tmp        "0" "$(ls -d /run/jdy2-secrets.* "$SB"/*/.cluster-sync.* 2>/dev/null | wc -l)"
# nothing secret was written to the logs of the test (values are random hex: look for any of the master's values)
leak=0; while IFS= read -r v; do [[ ${#v} -ge 16 ]] && grep -qF -- "$v" "$T"/*.log 2>/dev/null && leak=$((leak+1)); done < <(cut -d= -f2- "$Wr/jdy2.conf" "$Wr/newcube/backend/.env" "$Wr/ai-service/.env" | sed 's/^base64://')
eq  no-value-in-messages   "0" "$leak"
echo "  messages of one full import (names and counts only):"; sed 's/^/    /' "$T/i3.log" | mask | head -8

echo "== 7. sync-src new targets: what would they change on this server (dry-run, nothing written)"
if [[ -d /opt/jdy2/src/page-service && -d /opt/jdy2/page-service ]]; then
  out=$(rsync -rlc --delete --dry-run --itemize-changes --exclude '/.env' --exclude '/storage' --exclude '/bootstrap/cache' --exclude '/tests' --exclude '/_overlay' --exclude 'vendor' --exclude 'node_modules' --exclude 'dist' --exclude '.npm-cache' --exclude '.phpunit.result.cache' --exclude '.phpunit.cache' /opt/jdy2/src/page-service/ /opt/jdy2/page-service/ 2>&1)
  echo "  page-service: would delete $(grep -c '^\*deleting' <<<"$out"), would add/update $(grep -cE '^[<>c]' <<<"$out")"; grep '^\*deleting' <<<"$out" | head -6 | sed 's/^/    /'
else echo "  page-service: no src or no deployed dir here"; fi
if [[ -d /opt/jdy2/src/mobile-h5 && -d /opt/jdy2/mobile-h5 ]]; then
  out=$(rsync -rlc --delete --dry-run --itemize-changes --exclude 'node_modules' --exclude '/dist' --exclude '/dist.new' --exclude '/dist.old' --exclude '/unpackage' --exclude '.npm-cache' /opt/jdy2/src/mobile-h5/ /opt/jdy2/mobile-h5/ 2>&1)
  echo "  mobile-h5: would delete $(grep -c '^\*deleting' <<<"$out"), would add/update $(grep -cE '^[<>c]' <<<"$out")"; grep '^\*deleting' <<<"$out" | head -6 | sed 's/^/    /'
else echo "  mobile-h5: no src or no deployed dir here"; fi

rm -rf "$T" "$SB" "$W/sim-inner.key" "$W/sim-inner.crt"
echo "== checks: PASS=$PASS FAIL=$FAIL"
echo "== done"
