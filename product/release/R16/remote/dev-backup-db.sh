# 开发服专用：真的 backup.sh，只改三处——不含写死系统（hardsys / hs）的库和密钥、不清旧备份、不外送。然后逐个打开核实。
set -euo pipefail; J=/opt/jdy2; B=${R16_B:-/root/r16-20261216}; S=$J/bin/backup.sh; N=$B/backup-dev.sh; umask 077
python3 - "$S" "$N" <<'P'
import sys
t=open(sys.argv[1]).read()
def r(a,b):
    global t
    if t.count(a)!=1: sys.exit('backup.sh 和预期不同，停：'+a[:50])
    t=t.replace(a,b)
r('source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"','source /opt/jdy2/bin/lib.sh')
r('if valid_db_name "$db"; then DBS+=("$db")','if [[ $db == jdy2_hs* || $db == jdy2_hardsys* ]]; then continue; elif valid_db_name "$db"; then DBS+=("$db")')
r('"$JDY2_ROOT/hardsys/.env.secrets" "$JDY2_ROOT/hardsys/console/.env"','')
r('  for db in $MDBS; do\n','  for db in $MDBS; do [[ $db != jdy2_hs* && $db != jdy2_hardsys* ]] || continue\n') if '  for db in $MDBS; do\n' in t else None
i=t.index('find "$BK_ROOT" -mindepth 1 -maxdepth 1 -type d -mtime'); t=t[:i]+'# 预演：不清旧备份 '+t[i:]
r('T=${JDY2_BACKUP_TARGET:-}','T='); r('R=${JDY2_BACKUP_REMOTE:-}','R=')
open(sys.argv[2],'w').write(t)
P
bash -n $N; bash $N; D=$(ls -d $J/backup-daily/*/ | sort | tail -1); D=${D%/}; [[ $(( $(date +%s) - $(stat -c %Y $D) )) -lt 1800 ]] || { echo 没有新备份; exit 1; }
ls $D | grep -iE 'hardsys|jdy2_hs' && { echo 混进了写死系统; exit 1; }
echo "库名 | 线上表数 | 备份里表数 | 解压大小"; bad=0
for d in $(mysql -N -e "show databases like 'jdy2\\_%'" | grep -vE '^jdy2_(hs|hardsys)'); do f=$D/$d.sql.gz; [[ -s $f ]] || { echo "缺 $d"; bad=1; continue; }
  a=$(mysql -N -e "select count(*) from information_schema.tables where table_schema='$d' and table_type='BASE TABLE'"); b=$(zcat $f | grep -c '^CREATE TABLE' || true); z=$(zcat $f | wc -c); e=$(zcat $f | tail -1 | grep -c 'Dump completed' || true)
  [[ $a == $b && $e == 1 ]] || { echo "不对 $d $a $b 结尾$e"; bad=1; }
  case $d in jdy2_company_*) ;; *) echo "$d | $a | $b | $z";; esac; done
n=$(ls $D/jdy2_company_*.sql.gz | wc -l); echo "企业库 $n 个"; for f in $D/mongo-*.gz; do gzip -t $f; echo "$(basename $f) $(stat -c %s $f)"; done; for f in $D/pg-*.dump; do [[ -e $f ]] || continue; echo "$(basename $f) 表 $(pg_restore -l $f | grep -c ' TABLE DATA ')"; done
tar tzf $D/conf.tar.gz | wc -l; tar tzf $D/conf.tar.gz | grep -ic hardsys || true
[[ $bad == 0 ]] || exit 1; cp -a $D $B/db-$(basename $D); [[ $(ls $D | wc -l) == $(ls $B/db-$(basename $D) | wc -l) ]]; echo "库备份完整：$D（$(du -sh $D | cut -f1)），另存 $B/db-$(basename $D)"
