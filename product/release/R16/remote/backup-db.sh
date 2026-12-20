# 数据库机：跑现成的全量备份，再打开备份逐库核对内容，另存一份。VERIFY_ONLY=1 只核对最近一份，不备份、不写任何东西
set -euo pipefail; export LC_ALL=C; J=/opt/jdy2; ro() { mysql -N --batch --init-command='SET SESSION TRANSACTION READ ONLY' "$@" </dev/null; }
[[ -n "${VERIFY_ONLY:-}" ]] || bash $J/bin/backup.sh 2>&1 | tail -8
D=$(ls -d $J/backup-daily/*/ | sort | tail -1); D=${D%/}; [[ -n "${VERIFY_ONLY:-}" || $(( $(date +%s) - $(stat -c %Y "$D") )) -lt 900 ]] || { echo "没有新备份"; exit 1; }
bad=0; n=0; nt=0; nr=0; echo "库 | 线上表数 | 备份表数 | 有数据的表 线上/备份 | 解压字节"
for d in $(ro -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'jdy2\\_%'" | grep -vE '^jdy2_(hs|hardsys)'); do f=$D/$d.sql.gz; n=$((n+1))
  [[ -s $f ]] && gzip -t "$f" || { echo "  缺或损坏：$d"; bad=1; continue; }
  ro -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$d' AND table_type='BASE TABLE'" | sort > /tmp/r16.live; s=$(zcat "$f" | awk '{n+=length($0)+1; l=$0} /^CREATE TABLE `/{split($0,a,"`"); print a[2] > "/tmp/r16.d"} /^INSERT INTO `/{split($0,a,"`"); if (!(a[2] in s)) {s[a[2]]; print a[2] > "/tmp/r16.i"}} END{print l > "/tmp/r16.end"; printf "%d", n}')
  touch /tmp/r16.d /tmp/r16.i; sort /tmp/r16.d > /tmp/r16.dump; sort /tmp/r16.i > /tmp/r16.ins; rm -f /tmp/r16.d /tmp/r16.i
  grep -q 'Dump completed' /tmp/r16.end || { echo "  没写完：$d"; bad=1; }
  x=$(comm -23 /tmp/r16.live /tmp/r16.dump | tr '\n' ' '); [[ -z $x ]] || { echo "  $d 备份里少表：$x"; bad=1; }
  q=; while read -r t; do q+="SELECT '$t' FROM DUAL WHERE EXISTS(SELECT 1 FROM \`$d\`.\`$t\`);"; done < /tmp/r16.live; : > /tmp/r16.has; [[ -z $q ]] || ro -e "$q" | sort > /tmp/r16.has
  x=$(comm -23 /tmp/r16.has /tmp/r16.ins | grep -vE 'cache|jobs|sessions|lock|idempot|personal_access_tokens|outbox|_codes$' | tr '\n' ' ' || true)   # 随时增减的临时表不算
  [[ -z $x ]] || { echo "  $d 这些表线上有数据、备份里没有：$x"; bad=1; }
  a=$(wc -l < /tmp/r16.live); b=$(wc -l < /tmp/r16.dump); h=$(wc -l < /tmp/r16.has); i=$(wc -l < /tmp/r16.ins); nt=$((nt+b)); nr=$((nr+i))
  case $d in jdy2_company_[0-9]*) ;; *) echo "$d | $a | $b | $h/$i | $s";; esac; done
echo "MySQL $n 个库（企业库 $(ls $D/jdy2_company_*.sql.gz | wc -l) 个，也都核对了），备份里共 $nt 张表，其中 $nr 张有数据"
m=0; for f in $D/mongo-*.gz; do [[ -s $f ]] && gzip -t "$f" || { echo "  Mongo 损坏 $f"; bad=1; }; m=$((m+1)); done; echo "Mongo $m 个库，解压正常，共 $(du -ch $D/mongo-*.gz | tail -1 | cut -f1)"
for f in $D/pg-*.dump; do t=$(pg_restore -l "$f" | grep -c ' TABLE DATA ' || true); [[ $t -gt 0 ]] || bad=1; echo "$(basename $f) 含数据的表 $t 张"; done
c=$(ls $D/conf.tar.gz* | head -1); [[ -s $c ]] || bad=1; [[ $c == *.gpg ]] || echo "配置包 $(tar tzf $c | wc -l) 项"
find /tmp -maxdepth 1 -name 'r16.*' -type f -delete; [[ $bad == 0 ]] || { echo "库备份核实没过"; exit 1; }
[[ -z "${VERIFY_ONLY:-}" ]] || { echo "只核对：$D 通过"; exit 0; }
mkdir -p -m 700 /root/r16-20261216; E=/root/r16-20261216/db-$(basename "$D"); cp -an "$D" /root/r16-20261216/db-$(basename "$D").tmp; mv "$E.tmp" "$E"; diff -rq "$D" "$E"; echo "库备份完整：$D（$(du -sh "$D" | cut -f1)），另存 $E，不受 7 天清理影响"
