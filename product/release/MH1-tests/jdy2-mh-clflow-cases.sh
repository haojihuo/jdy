# Scenarios for jdy2-mh-clflow.sh (sourced by it). The edge host is reached by its public address, so it shows up as $E.
E=203.0.113.10
DOM='SKIP_FRONTEND=1 13-domain.sh cloud.example.com'
# show <title>: one summary line for a scenario
show() { echo "---- $1: $(flow | wc -l | tr -d ' ') calls; $(flow | cut -d: -f1 | sort | uniq -c | awk '{printf "%s×%s ", $2, $1}')"; }
# steps_on <host>: the numbered / named scripts run on a host, in order, space separated
steps_on() { flow | grep "^$1:" | cut -d: -f2- | grep -E '^([A-Z_]+=[^ ]+ )*[0-9a-z-]+\.sh' | tr '\n' ',' ; }

# ---- 5 hosts, init ----
r=$(FAKE_LAYOUT=5 cl "$C5" init); eq init5.rc rc=0 "$r"
[[ "$r" == rc=0 ]] || tail -5 "$T/err"
eq init5.unknown 0 "$(flow | grep -c ':?')"
eq init5.conf-order "10.0.0.4 10.0.0.5 10.0.0.2 10.0.0.3 $E " "$(order ':conf$')"
eq init5.archive 'archive[server] archive[] archive[] archive[] archive[server] ' "$(flow | grep '^local:' | cut -d: -f2 | tr '\n' ' ')"
eq init5.no-full-sync-at-push 0 "$(flow | grep -c 'put-src+ALL')"
eq init5.os-order "10.0.0.4 10.0.0.5 10.0.0.2 10.0.0.3 $E " "$(order ':00-os.sh$')"
hasnt init5.no-backup-on-init '10.0.0.4:backup.sh'
eq init5.db '00-os.sh,01-prepare.sh,38-db-host.sh,07-cron.sh,harden.sh,' "$(steps_on 10.0.0.4)"
before init5.db-before-master '10.0.0.4:38-db-host.sh' '10.0.0.4:secrets:export-db'
before init5.dbkeys-before-code '10.0.0.5:secrets:import' '10.0.0.5:sync-code'
before init5.cred-check '10.0.0.5:has-gitee-cred' '10.0.0.5:02-clone.sh'
before init5.master-sync-first '10.0.0.5:sync-code' '10.0.0.5:01-prepare.sh'
before init5.master-before-app "10.0.0.5:$DOM" '10.0.0.2:sync-code'
eq init5.appA "sync-code sync:unpack upstream secrets:import sync:unpack static 01-prepare.sh 03-backend.sh " "$(flow | grep '^10.0.0.2:' | sed -n '/sync-code/,$p' | cut -d: -f2- | head -6 | tr '\n' ' ')"
hasnt init5.app-no-02 '10.0.0.2:02-clone.sh'
has init5.master-02 '10.0.0.5:02-clone.sh'
eq init5.app-same-steps-as-master-but-02 "$(steps_on 10.0.0.5 | sed 's/02-clone.sh,//')" "$(steps_on 10.0.0.2)"
eq init5.appB-same-as-appA "$(steps_on 10.0.0.2)" "$(steps_on 10.0.0.3)"
before init5.appA-before-appB "10.0.0.2:$DOM" '10.0.0.3:sync-code'
before init5.apps-before-edge "10.0.0.3:$DOM" "$E:secrets:import"
eq init5.edge 'secrets:import,sync:unpack static,01-prepare.sh,13-domain.sh cloud.example.com,07-cron.sh,harden.sh,health,' "$(flow | grep "^$E:" | sed -n '/secrets:import/,$p' | cut -d: -f2- | grep -vE 'verify|stamp' | tr '\n' ',')"
has init5.edge-cert-from-master '10.0.0.5:secrets:export-cert'
eq init5.finish-order "10.0.0.4 10.0.0.5 10.0.0.2 10.0.0.3 $E " "$(order ':harden.sh$')"
before init5.edge-before-finish "$E:13-domain.sh cloud.example.com" '10.0.0.4:harden.sh'
eq init5.health-order "10.0.0.4 10.0.0.5 10.0.0.2 10.0.0.3 $E " "$(order ':health$')"
eq init5.edge-direct direct "$(awk -F'\t' -v e="$E" '$1==e{print $2}' "$T/log" | sort -u)"
eq init5.inner-via-edge jump "$(awk -F'\t' '$1 ~ /^10\./{print $2}' "$T/log" | sort -u)"
eq init5.done 1 "$(grep -c 'init 完成' "$T/err")"
show "init, 5 hosts"
[[ -z "${FLOW_DUMP:-}" ]] || flow > "$FLOW_DUMP"

# ---- 5 hosts, release ----
r=$(FAKE_LAYOUT=5 cl "$C5" release); eq rel5.rc rc=0 "$r"
hasnt rel5.no-os '10.0.0.5:00-os.sh'
hasnt rel5.no-02 '10.0.0.5:02-clone.sh'
hasnt rel5.no-cred-check '10.0.0.5:has-gitee-cred'
before rel5.backup-db-first '10.0.0.4:backup.sh' '10.0.0.4:01-prepare.sh'
before rel5.backup-master '10.0.0.5:backup.sh' '10.0.0.5:sync-code'
before rel5.app-code-after-master-done "10.0.0.5:$DOM" '10.0.0.2:sync-code'
before rel5.db-then-master '10.0.0.4:38-db-host.sh' '10.0.0.5:03-backend.sh'
before rel5.apps-then-edge "10.0.0.3:$DOM" "$E:13-domain.sh cloud.example.com"
show "release, 5 hosts"
r=$(FAKE_LAYOUT=5 cl "$C5" release --upstream); eq rel5up.rc rc=0 "$r"
has rel5up.02 '10.0.0.5:02-clone.sh'; hasnt rel5up.app-no-02 '10.0.0.2:02-clone.sh'
r=$(FAKE_LAYOUT=5 cl "$C5" release --no-backup); eq rel5nb.rc rc=0 "$r"
hasnt rel5nb.no-backup '10.0.0.4:backup.sh'
r=$(FAKE_LAYOUT=5 cl "$C5" release --only edge); eq rel5only.rc rc=0 "$r"
eq rel5only.hosts "10.0.0.5 $E " "$(order '.')"
eq rel5only.steps 'secrets:import,sync:unpack static,01-prepare.sh,13-domain.sh cloud.example.com,' "$(flow | grep "^$E:" | cut -d: -f2- | tr '\n' ',')"
r=$(FAKE_LAYOUT=5 cl "$C5" release --from apps); eq rel5from.rc rc=0 "$r"
hasnt rel5from.no-master-steps '10.0.0.5:03-backend.sh'
hasnt rel5from.no-push '10.0.0.2:put-src+bin'
has rel5from.app '10.0.0.2:03-backend.sh'; has rel5from.health '10.0.0.4:health'

# ---- 5 hosts, rollback ----
r=$(FAKE_LAYOUT=5 cl "$C5" rollback); eq rb5.rc rc=0 "$r"
eq rb5.no-archive 0 "$(flow | grep -c '^local:')"
eq rb5.swap-order "10.0.0.4 10.0.0.5 10.0.0.2 10.0.0.3 $E " "$(order ':rollback-src\+bin$')"
before rb5.backup '10.0.0.4:backup.sh' '10.0.0.5:sync-code'
hasnt rb5.no-02 '10.0.0.5:02-clone.sh'
before rb5.master-first "10.0.0.5:$DOM" '10.0.0.2:sync-code'
show "rollback, 5 hosts"

# ---- 3 hosts ----
r=$(FAKE_LAYOUT=3 cl "$C3" init); eq init3.rc rc=0 "$r"
[[ "$r" == rc=0 ]] || tail -5 "$T/err"
eq init3.conf-order "10.0.0.3 10.0.0.2 $E " "$(order ':conf$')"
eq init3.archive 'archive[server] archive[] archive[server] ' "$(flow | grep '^local:' | cut -d: -f2 | tr '\n' ' ')"
# the only import on the app+worker host is the db keys; nobody sends it a full bundle
eq init3.imports-on-master 'secrets:import ' "$(flow | grep '^10.0.0.2:secrets:import' | cut -d: -f2- | tr '\n' ' ')"
eq init3.no-full-export 0 "$(flow | grep -c ':secrets:export$')"
eq init3.no-upstream-copy 0 "$(flow | grep -c 'sync:unpack upstream')"
eq init3.static-only-to-edge "$E " "$(order ':sync:unpack static$')"
has init3.master-02 '10.0.0.2:02-clone.sh'
show "init, 3 hosts"
r=$(FAKE_LAYOUT=3 cl "$C3" release); eq rel3.rc rc=0 "$r"
before rel3.order '10.0.0.3:backup.sh' '10.0.0.2:backup.sh'

# ---- satellite ----
r=$(FAKE_LAYOUT=5 cl "$CS" init); eq sat.rc rc=0 "$r"
[[ "$r" == rc=0 ]] || tail -5 "$T/err"
eq sat.archive 'archive[server] archive[] archive[] archive[] archive[server] archive[server jianji] ' "$(flow | grep '^local:' | cut -d: -f2 | tr '\n' ' ')"
before sat.after-apps "10.0.0.3:$DOM" '10.0.0.9:secrets:import'
has sat.keys '10.0.0.5:secrets:export-keys JDY2_ZHENYIN_ JDY2_PROMO_ZHENYIN_'
eq sat.steps '00-os.sh,01-prepare.sh,35-jianji.sh,07-cron.sh,harden.sh,' "$(steps_on 10.0.0.9)"
hasnt sat.no-full-sync '10.0.0.9:sync-code'
before sat.before-edge '10.0.0.9:35-jianji.sh' "$E:13-domain.sh cloud.example.com"
show "init, 5 hosts + satellite"

# ---- failures ----
# master's 03 fails once on init: the company schema seed is run, then 03 again, and the install goes on
r=$(FAKE_LAYOUT=5 FAKE_FAIL='10\.0\.0\.5 .*03-backend\.sh' FAKE_FAIL_TIMES=1 cl "$C5" init); eq fail03.rc rc=0 "$r"
eq fail03.seq '03-backend.sh,03b-company-bootstrap.sh,03-backend.sh,04-fpm-nginx.sh,' "$(flow | grep '^10.0.0.5:' | cut -d: -f2- | sed -n '/^03-backend/,/^04-/p' | tr '\n' ',')"
# the same failure on a release is not retried
r=$(FAKE_LAYOUT=5 FAKE_FAIL='10\.0\.0\.5 .*03-backend\.sh' FAKE_FAIL_TIMES=1 cl "$C5" release); eq fail03rel.rc rc=1 "$r"
hasnt fail03rel.no-seed '10.0.0.5:03b-company-bootstrap.sh'
hasnt fail03rel.stopped '10.0.0.5:04-fpm-nginx.sh'
eq fail03rel.hint 1 "$(grep -c 'cluster.sh release --from master' "$T/err")"
# a step fails on app B: stop there, the edge is not touched, the hint names the phase
r=$(FAKE_LAYOUT=5 FAKE_FAIL='10\.0\.0\.3 .*08-ai-service\.sh' cl "$C5" release); eq failapp.rc rc=1 "$r"
hasnt failapp.stopped '10.0.0.3:09-weboffice-service.sh'
hasnt failapp.edge-untouched "$E:13-domain.sh cloud.example.com"
eq failapp.hint 1 "$(grep -c 'cluster.sh release --from apps' "$T/err")"
# backup fails: nothing is deployed
r=$(FAKE_LAYOUT=5 FAKE_FAIL='10\.0\.0\.4 .*backup\.sh' cl "$C5" release); eq failbak.rc rc=1 "$r"
hasnt failbak.nothing '10.0.0.4:38-db-host.sh'; hasnt failbak.nothing2 '10.0.0.5:sync-code'
# secrets pipe fails (import on app A): stop before its scripts
r=$(FAKE_LAYOUT=5 FAKE_FAIL='10\.0\.0\.2 .*cluster-secrets\.sh import' cl "$C5" release); eq failsec.rc rc=1 "$r"
hasnt failsec.stopped '10.0.0.2:01-prepare.sh'
# no gitee credentials on the master at init
r=$(FAKE_LAYOUT=5 FAKE_FAIL='gitee-credentials' cl "$C5" init); eq failcred.rc rc=1 "$r"
hasnt failcred.stopped '10.0.0.5:sync-code'
# health: a host reports failure / the public address does not answer 200 / fingerprints differ
r=$(FAKE_LAYOUT=5 FAKE_FAIL='10\.0\.0\.3 .*health\.sh' cl "$C5" health); eq health-bad.rc rc=1 "$r"
r=$(FAKE_LAYOUT=5 FAKE_CURL=502 cl "$C5" health); eq health-curl.rc rc=1 "$r"
r=$(FAKE_LAYOUT=5 cl "$C5" health); eq health-ok.rc rc=0 "$r"
r=$(FAKE_LAYOUT=5 FAKE_VERIFY_BAD=1 cl "$C5" verify); eq verify-bad.rc rc=1 "$r"
eq verify-bad.names-only 1 "$(grep -c 'conf:JDY2_EXTRA' "$T/err")"
eq verify-bad.no-fp 0 "$(grep -c 'zzz' "$T/err")"
r=$(FAKE_LAYOUT=5 cl "$C5" verify); eq verify-ok.rc rc=0 "$r"

# ---- secrets / static / run ----
r=$(FAKE_LAYOUT=5 cl "$C5" secrets); eq sec.rc rc=0 "$r"
eq sec.flow "10.0.0.4:secrets:export-db,10.0.0.5:secrets:import,10.0.0.5:secrets:export,10.0.0.2:secrets:import,10.0.0.5:secrets:export,10.0.0.3:secrets:import,10.0.0.5:secrets:export-cert,$E:secrets:import," "$(flow | tr '\n' ',')"
r=$(FAKE_LAYOUT=5 cl "$C5" secrets --replace); eq secr.rc rc=0 "$r"
eq secr.replace-on-apps '10.0.0.2 10.0.0.3 ' "$(order 'replace')"
eq secr.hint 1 "$(grep -c 'release --from apps' "$T/err")"
r=$(FAKE_LAYOUT=5 cl "$C5" static); eq static.rc rc=0 "$r"
eq static.to "10.0.0.2 10.0.0.3 $E " "$(order 'sync:unpack static')"
r=$(FAKE_LAYOUT=5 cl "$C5" run all uptime); eq run.rc rc=0 "$r"
eq run.hosts "10.0.0.4 10.0.0.5 10.0.0.2 10.0.0.3 $E " "$(order '.')"
r=$(FAKE_LAYOUT=5 cl "$C5" run 10.9.9.9 uptime); eq run.unknown rc=1 "$r"
